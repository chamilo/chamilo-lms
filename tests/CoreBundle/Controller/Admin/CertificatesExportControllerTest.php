<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\GradeBookCategoryRepository;
use Chamilo\CoreBundle\Repository\GradebookCertificateRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const UPLOAD_ERR_OK;

/**
 * The certificates of a course for the official codes of a CSV file, in one PDF.
 */
final class CertificatesExportControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string URL = '/admin/certificates-export-data';

    private KernelBrowser $client;
    private Course $course;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->suffix = substr(uniqid(), -6);
        $this->course = $this->createCourse('Certificates '.$this->suffix);
        // The certificates need a creator.
        $this->client->loginUser($this->getAdmin());
        $this->client->request('GET', self::URL);
        $category = self::getContainer()->get(GradeBookCategoryRepository::class)->createDefaultCategory((int) $this->course->getId());
        foreach (['a', 'b', 'c'] as $letter) {
            $learner = $this->createUser($letter.$this->suffix);
            $learner->setOfficialCode(strtoupper($letter).$this->suffix);
            $this->getEntityManager()->flush();
            if ('c' !== $letter) {
                self::getContainer()->get(GradebookCertificateRepository::class)->upsertCertificateResource(
                    (int) $category->getId(),
                    (int) $learner->getId(),
                    90.0,
                    '<html><body><h1>Certificate '.$letter.'</h1></body></html>'
                );
            }
        }
    }

    public function testListsTheCourses(): void
    {
        $this->client->request('GET', self::URL);

        $this->assertResponseIsSuccessful();
        $courses = json_decode((string) $this->client->getResponse()->getContent(), true)['courses'];
        $this->assertContains(['value' => $this->course->getId(), 'label' => $this->course->getTitle()], $courses);
    }

    public function testExportsOneCertificateForEachCodeThatHasIt(): void
    {
        $this->export("official_code\nA{$this->suffix}\nB{$this->suffix}\nC{$this->suffix}\nunknown\n");
        $this->assertPdfPages(2);

        $this->export("name;official_code\nAna;A{$this->suffix}\n");
        $this->assertPdfPages(1);
    }

    public function testDoesNotExportEverythingWhenNoCodeMatches(): void
    {
        $this->export("official_code\nunknown\n");
        $this->assertResponseStatusCodeSame(422);

        $this->export("other\nA{$this->suffix}\n");
        $this->assertResponseStatusCodeSame(422);

        $this->export("official_code\nA{$this->suffix}\n", 0);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testIsOnlyForTheAdministrators(): void
    {
        $this->client->loginUser($this->createUser('teacher'.$this->suffix, role: 'ROLE_TEACHER'));
        $this->client->request('GET', self::URL);
        $this->assertResponseStatusCodeSame(403);

        $this->export("official_code\nA{$this->suffix}\n");
        $this->assertResponseStatusCodeSame(403);
    }

    private function export(string $content, ?int $courseId = null): void
    {
        $path = tempnam(sys_get_temp_dir(), 'codes');
        file_put_contents($path, $content);

        try {
            $this->client->request(
                'POST',
                self::URL,
                ['course' => $courseId ?? $this->course->getId()],
                ['file' => new UploadedFile($path, 'codes.csv', 'text/csv', UPLOAD_ERR_OK, true)],
                ['HTTP_SEC_FETCH_SITE' => 'same-origin']
            );
        } finally {
            @unlink($path);
        }
    }

    private function assertPdfPages(int $pages): void
    {
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/pdf');
        $this->assertStringContainsString('/Count '.$pages."\n", (string) $this->client->getResponse()->getContent());
    }
}
