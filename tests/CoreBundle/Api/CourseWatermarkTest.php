<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\CourseWatermarkHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use GdImage;
use PDF;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Each course has its own PDF watermark. The files go through the asset storage, which may be
 * remote, and the PDF exports must use the one of their course.
 */
final class CourseWatermarkTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const array RED = [255, 0, 0];
    private const array GREEN = [0, 255, 0];
    private const array BLUE = [0, 0, 255];

    /**
     * @var int[]
     */
    private array $courseIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('document.pdf_export_watermark_enable', 'true');
        $settings->updateSetting('document.pdf_export_watermark_by_course', 'true');
    }

    protected function tearDown(): void
    {
        // The storage is not part of the transaction that is rolled back after each test.
        foreach ($this->courseIds as $courseId) {
            $this->watermarks()->delete($courseId);
        }

        parent::tearDown();
    }

    public function testEachCourseHasItsOwnWatermark(): void
    {
        $first = $this->newCourse('Watermark first');
        $second = $this->newCourse('Watermark second');
        $client = $this->adminClient();

        $this->upload($client, $first, self::RED);
        $this->assertNull($this->watermarkUrl($client, $second), 'A course must not show the watermark of another one.');

        $this->upload($client, $second, self::GREEN);
        $this->assertSame(self::RED, $this->colorAt($client, $this->watermarkUrl($client, $first)));
        $this->assertSame(self::GREEN, $this->colorAt($client, $this->watermarkUrl($client, $second)));

        $client->request('DELETE', '/api/course-settings/watermark?cid='.$first->getId());
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->watermarkUrl($client, $first));
        $this->assertNotNull($this->watermarkUrl($client, $second));
    }

    public function testReplacedWatermarkIsNotServedFromTheCache(): void
    {
        $course = $this->newCourse('Watermark replaced');
        $client = $this->adminClient();

        $this->upload($client, $course, self::RED);
        $this->assertSame(self::RED, $this->colorAt($client, $this->watermarkUrl($client, $course)));

        // The storages keep the date of a file to the second.
        sleep(1);
        $this->upload($client, $course, self::BLUE);
        $this->assertSame(self::BLUE, $this->colorAt($client, $this->watermarkUrl($client, $course)));
    }

    public function testTransparencyIsKept(): void
    {
        $course = $this->newCourse('Watermark transparent');
        $image = imagecreatetruecolor(4, 4);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));

        $this->watermarks()->save((int) $course->getId(), $this->png($image));

        $saved = imagecreatefromstring((string) $this->watermarks()->getContent((int) $course->getId()));
        $this->assertSame(127, imagecolorsforindex($saved, imagecolorat($saved, 0, 0))['alpha']);
    }

    public function testPdfExportUsesTheWatermarkOfItsCourse(): void
    {
        $with = $this->newCourse('Watermark in PDF');
        $without = $this->newCourse('No watermark in PDF');
        $this->bootLegacy();
        $this->watermarks()->save((int) $with->getId(), $this->plainImage(self::RED));

        // mPDF identifies an image given as data by the hash of its content.
        $image = md5((string) $this->watermarks()->getContent((int) $with->getId()));

        $this->assertArrayHasKey($image, $this->exportedImages($with));
        $this->assertArrayNotHasKey($image, $this->exportedImages($without));
    }

    public function testLegacyFunctionsUseTheSameWatermark(): void
    {
        $course = $this->newCourse('Watermark legacy');
        $this->bootLegacy();
        $file = tempnam(sys_get_temp_dir(), 'watermark');
        file_put_contents($file, $this->plainImage(self::GREEN));

        try {
            $url = PDF::upload_watermark('logo.png', $file, $course->getCode());
        } finally {
            unlink($file);
        }

        $this->assertSame($url, $this->watermarks()->getUrl((int) $course->getId()));
        $this->assertSame($url, PDF::get_watermark($course->getCode()));
        $this->assertTrue(PDF::delete_watermark($course->getCode()));
        $this->assertFalse(PDF::get_watermark($course->getCode()));
        $this->assertFalse(PDF::delete_watermark($course->getCode()));
    }

    private function newCourse(string $title): Course
    {
        $course = $this->createCourse($title);
        $this->courseIds[] = (int) $course->getId();

        return $course;
    }

    private function watermarks(): CourseWatermarkHelper
    {
        return self::getContainer()->get(CourseWatermarkHelper::class);
    }

    private function adminClient(): Client
    {
        return $this->createClientWithCredentials($this->getUserToken());
    }

    /**
     * @param int[] $color
     */
    private function upload(Client $client, Course $course, array $color): void
    {
        $path = tempnam(sys_get_temp_dir(), 'watermark');
        file_put_contents($path, $this->plainImage($color));
        $client->request('POST', '/api/course-settings/watermark?cid='.$course->getId(), [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['files' => ['file' => new UploadedFile($path, 'logo.png', 'image/png', null, true)]],
        ]);
        $this->assertResponseIsSuccessful();
    }

    private function watermarkUrl(Client $client, Course $course): ?string
    {
        $media = $client->request('GET', '/api/course-settings?cid='.$course->getId(), [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray()['media'];
        $this->assertSame($media['watermarkExists'], '' !== $media['watermarkUrl']);

        return $media['watermarkExists'] ? $media['watermarkUrl'] : null;
    }

    /**
     * @return int[] the red, green and blue of the image, as the browser receives it
     */
    private function colorAt(Client $client, ?string $url): array
    {
        $this->assertNotNull($url);
        $client->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $image = imagecreatefromstring($client->getKernelBrowser()->getInternalResponse()->getContent());
        $this->assertNotFalse($image);
        $color = imagecolorsforindex($image, imagecolorat($image, 1, 1));

        // Glide sends a JPEG, which is not exact.
        return array_map(static fn (int $value): int => $value > 127 ? 255 : 0, [$color['red'], $color['green'], $color['blue']]);
    }

    /**
     * @param int[] $color
     */
    private function plainImage(array $color): string
    {
        $image = imagecreatetruecolor(20, 20);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, ...$color));

        return $this->png($image);
    }

    private function png(GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function bootLegacy(): void
    {
        $session = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);
        Container::setSession($session);
        Container::setRequest($request);
        Container::$twig = self::getContainer()->get('twig');
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    /**
     * @return array<string, mixed> the images written in the PDF export of a course
     */
    private function exportedImages(Course $course): array
    {
        $info = api_get_course_info($course->getCode());
        $pdf = new PDF('A4', 'P', ['course_info' => $info, 'course_code' => $course->getCode()]);
        $pdf->format_pdf($info);
        $pdf->pdf->WriteHTML('<p>Text</p>');

        $pdf->pdf->Output('', 'S');

        return $pdf->pdf->images;
    }
}
