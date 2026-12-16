<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Mcp;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Helpers\CreateUploadedFileHelper;
use Chamilo\CoreBundle\Mcp\CourseDocumentCreator;
use Chamilo\CoreBundle\Mcp\CreateCourseLearningPathTool;
use Chamilo\CoreBundle\Mcp\Dto\CourseDocumentInput;
use Chamilo\CoreBundle\Mcp\ManageCourseLearningPathTool;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTimeImmutable;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class LearningPathIllustrationToolTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testAWideImageBecomesACentredSquareJpegOfAtMost600Pixels(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI crop '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $lpId = $this->createLearningPath($courseId);
        // 1200x800: blue bands on the sides, a red 800x800 square in the middle.
        $document = $this->createImageDocument($course, 1200, 800, 'image/png');

        $result = $this->tool()->setLearningPathIllustration($courseId, $lpId, (int) $document->getIid());

        self::assertTrue($result['illustration']['has_illustration']);
        self::assertNotEmpty($result['illustration']['url']);
        $image = imagecreatefromstring($this->storedPicture($lpId));
        self::assertSame(600, imagesx($image));
        self::assertSame(600, imagesy($image), 'The cover must be square: the list shows it in a square box.');
        foreach ([[0, 0], [599, 0], [0, 599], [599, 599], [300, 300]] as [$x, $y]) {
            $rgb = imagecolorat($image, $x, $y);
            self::assertGreaterThan(200, ($rgb >> 16) & 0xFF, 'The side bands must be cropped away, leaving only the centre.');
            self::assertLessThan(60, $rgb & 0xFF);
        }
        self::assertSame('image/jpeg', $this->storedMimeType($lpId));
    }

    public function testASmallImageIsNotEnlarged(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI small '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $lpId = $this->createLearningPath($courseId);
        $document = $this->createImageDocument($course, 300, 200, 'image/png');

        $this->tool()->setLearningPathIllustration($courseId, $lpId, (int) $document->getIid());

        $image = imagecreatefromstring($this->storedPicture($lpId));
        self::assertSame(200, imagesx($image));
        self::assertSame(200, imagesy($image));
    }

    public function testSettingAPictureAgainReplacesTheFirstOneAndRemoveClearsIt(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI replace '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $lpId = $this->createLearningPath($courseId);
        $document = $this->createImageDocument($course, 800, 800, 'image/png');

        $this->tool()->setLearningPathIllustration($courseId, $lpId, (int) $document->getIid());
        $this->tool()->setLearningPathIllustration($courseId, $lpId, (int) $document->getIid());

        $lp = $this->lpRepository()->find($lpId);
        self::assertCount(1, $lp->getResourceNode()->getResourceFiles(), 'A second picture must replace the first, not pile up.');

        $result = $this->tool()->removeLearningPathIllustration($courseId, $lpId);

        self::assertFalse($result['illustration']['has_illustration']);
        self::assertNull($result['illustration']['url']);
        self::assertNotNull($this->entityDocument((int) $document->getIid()), 'Removing the picture must keep the course document.');
    }

    public function testADocumentThatIsNotAnImageIsRefusedAndTheCurrentPictureKept(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI notimage '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $lpId = $this->createLearningPath($courseId);
        $image = $this->createImageDocument($course, 400, 400, 'image/png');
        $this->tool()->setLearningPathIllustration($courseId, $lpId, (int) $image->getIid());
        $text = $this->createTextDocument($course);

        try {
            $this->tool()->setLearningPathIllustration($courseId, $lpId, (int) $text->getIid());
            self::fail('A text document must not become the picture of a learning path.');
        } catch (ToolCallException) {
            // Expected.
        }

        self::assertNotSame('', $this->storedPicture($lpId), 'A refused call must not remove the existing picture.');
    }

    public function testAnImageDeclaringHugeDimensionsIsRefusedBeforeItIsDecoded(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI huge '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $lpId = $this->createLearningPath($courseId);
        $small = $this->createImageDocument($course, 8, 8, 'image/png');
        $binary = $this->documentBinary($small);
        // Patch the IHDR width and height (bytes 16-23) to 20000x20000 pixels: a tiny file that would need ~1.6 GB.
        $huge = substr($binary, 0, 16).pack('NN', 20_000, 20_000).substr($binary, 24);
        $document = $this->createDocument($course, 'lpi-huge-'.uniqid().'.png', 'image/png', $huge);

        try {
            $this->tool()->setLearningPathIllustration($courseId, $lpId, (int) $document->getIid());
            self::fail('An image with that many pixels must be refused.');
        } catch (ToolCallException $exception) {
            self::assertStringContainsString('too many pixels', $exception->getMessage());
        }
    }

    public function testCreatingALearningPathWithAnImageGivesItAPictureInOneCall(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI create '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $document = $this->createImageDocument($course, 900, 600, 'image/png');

        $result = $this->tool()->createEmptyLearningPath($courseId, 'LPI with picture '.uniqid(), illustrationDocumentId: (int) $document->getIid());

        self::assertTrue($result['illustration']['has_illustration']);
        self::assertSame('document', $result['illustration']['source']['type']);
        $image = imagecreatefromstring($this->storedPicture((int) $result['learning_path']['learning_path_id']));
        self::assertSame(600, imagesx($image));
        self::assertSame(600, imagesy($image));
    }

    public function testABadImageCreatesNoLearningPathAtAll(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI atomic '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $text = $this->createTextDocument($course);
        $before = $this->getEntityManager()->getRepository(CLp::class)->count([]);

        try {
            $this->tool()->createEmptyLearningPath($courseId, 'LPI never created', illustrationDocumentId: (int) $text->getIid());
            self::fail('A text document must not be accepted as the picture.');
        } catch (ToolCallException) {
            // Expected.
        }

        self::assertSame($before, $this->getEntityManager()->getRepository(CLp::class)->count([]), 'The picture is prepared first, so a bad one must leave no learning path behind.');
    }

    public function testABadImageStopsAMultiPageLearningPathBeforeAnythingIsCreated(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI pages '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $text = $this->createTextDocument($course);
        $before = $this->getEntityManager()->getRepository(CLp::class)->count([]);

        /** @var CreateCourseLearningPathTool $creator */
        $creator = self::getContainer()->get(CreateCourseLearningPathTool::class);

        try {
            $creator->createCourseLearningPath(
                $courseId,
                'LPI pages never created',
                [['title' => 'Page one', 'content' => '<p>Hello</p>']],
                illustrationDocumentId: (int) $text->getIid(),
            );
            self::fail('A text document must not be accepted as the picture.');
        } catch (ToolCallException $exception) {
            self::assertStringContainsString('not an image', $exception->getMessage());
        }

        self::assertSame($before, $this->getEntityManager()->getRepository(CLp::class)->count([]));
    }

    public function testAskingForAnAiImageWhileAiIsOffRefusesAndKeepsTheCurrentPicture(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI ai off '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $lpId = $this->createLearningPath($courseId);
        $document = $this->createImageDocument($course, 400, 400, 'image/png');
        $this->tool()->setLearningPathIllustration($courseId, $lpId, (int) $document->getIid());

        try {
            $this->tool()->setLearningPathIllustration($courseId, $lpId, topic: 'A lighthouse at dawn');
            self::fail('Generating an image must be refused while the AI image feature is not available.');
        } catch (ToolCallException) {
            // Expected.
        }

        self::assertNotSame('', $this->storedPicture($lpId));
    }

    public function testGivingBothADocumentAndATopicOrNeitherIsRefused(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI both '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $lpId = $this->createLearningPath($courseId);
        $document = $this->createImageDocument($course, 400, 400, 'image/png');

        foreach ([[(int) $document->getIid(), 'A topic'], [null, null]] as [$documentId, $topic]) {
            try {
                $this->tool()->setLearningPathIllustration($courseId, $lpId, $documentId, topic: $topic);
                self::fail('Exactly one image source must be required.');
            } catch (ToolCallException $exception) {
                self::assertStringContainsString('Provide either', $exception->getMessage());
            }
        }
    }

    public function testSettingsArePersistedAndReadBack(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI settings '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $lpId = $this->createLearningPath($courseId);
        $otherLpId = $this->createLearningPath($courseId);

        $result = $this->tool()->updateLearningPath(
            $courseId,
            $lpId,
            author: '<p>Jane <script>alert(1)</script>Doe</p>',
            defaultViewMode: 'embedded',
            hideTocFrame: true,
            accumulateScormTime: true,
            publishedOn: '2027-01-10T08:00:00+00:00',
            expiredOn: '2027-02-10',
            prerequisiteLearningPathId: $otherLpId,
        );

        $settings = $result['learning_path']['settings'];
        self::assertStringNotContainsString('<', $settings['author'], 'The author is stored as plain text: no markup may be kept.');
        self::assertStringContainsString('Jane', $settings['author']);
        self::assertSame('embedded', $settings['default_view_mode']);
        self::assertTrue($settings['hide_toc_frame']);
        self::assertTrue($settings['accumulate_scorm_time']);
        self::assertSame('2027-01-10T08:00:00+00:00', $settings['published_on']);
        self::assertSame((new DateTimeImmutable('2027-02-10'))->getTimestamp(), (new DateTimeImmutable((string) $settings['expired_on']))->getTimestamp(), 'A date without a time zone is a day of the server time zone.');
        self::assertSame($otherLpId, $settings['prerequisite_learning_path_id']);

        $this->getEntityManager()->clear();
        $lp = $this->lpRepository()->find($lpId);
        self::assertTrue($lp->getHideTocFrame(), 'The values must be stored, not only returned.');
        self::assertSame($otherLpId, $lp->getPrerequisite());
    }

    public function testAnEmptyStringClearsADateAndZeroClearsThePrerequisite(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI clear '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $lpId = $this->createLearningPath($courseId);
        $otherLpId = $this->createLearningPath($courseId);
        $this->tool()->updateLearningPath($courseId, $lpId, expiredOn: '2027-02-10', prerequisiteLearningPathId: $otherLpId);

        $settings = $this->tool()->updateLearningPath($courseId, $lpId, expiredOn: '', prerequisiteLearningPathId: 0)['learning_path']['settings'];

        self::assertNull($settings['expired_on']);
        self::assertSame(0, $settings['prerequisite_learning_path_id']);
    }

    public function testARefusedSettingChangesNothing(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI refused '.uniqid());
        $otherCourse = $this->createCourse('LPI refused other '.uniqid());
        $this->authenticateAsTeacherOf($otherCourse);
        $foreign = $this->createLearningPath((int) $otherCourse->getId());
        $this->authenticateAsTeacherOf($course);
        $courseId = (int) $course->getId();
        $lpId = $this->createLearningPath($courseId);
        $this->tool()->updateLearningPath($courseId, $lpId, author: 'Original', publishedOn: '2027-01-10');

        $invalid = [
            'view mode' => ['defaultViewMode' => 'popup'],
            'expiry before publication' => ['expiredOn' => '2026-01-01'],
            'unreadable date' => ['publishedOn' => 'next tuesday-ish'],
            'self prerequisite' => ['prerequisiteLearningPathId' => $lpId],
            'negative prerequisite' => ['prerequisiteLearningPathId' => -3],
            'missing prerequisite' => ['prerequisiteLearningPathId' => 2_000_000_000],
            'no value at all' => [],
        ];
        foreach ($invalid as $label => $arguments) {
            try {
                // The valid author is sent along: it must not be kept when another value of the call is refused.
                $this->tool()->updateLearningPath($courseId, $lpId, ...('no value at all' === $label ? [] : $arguments + ['author' => 'Changed']));
                self::fail('A refused '.$label.' must raise an error.');
            } catch (ToolCallException) {
                // Expected.
            }
        }

        $this->getEntityManager()->clear();
        self::assertSame('Original', $this->lpRepository()->find($lpId)->getAuthor(), 'A refused call must not keep its other values.');

        // A learning path of another course is not a valid prerequisite either.
        try {
            $this->tool()->updateLearningPath($courseId, $lpId, prerequisiteLearningPathId: $foreign);
            self::fail('A prerequisite from another course must be refused.');
        } catch (ToolCallException) {
            // Expected.
        }
    }

    public function testATeacherOfAnotherCourseIsDenied(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI owner '.uniqid());
        $otherCourse = $this->createCourse('LPI other '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $lpId = $this->createLearningPath((int) $course->getId());
        $document = $this->createImageDocument($course, 400, 400, 'image/png');
        $this->authenticateAsTeacherOf($otherCourse);

        $this->expectException(ToolCallException::class);
        $this->tool()->setLearningPathIllustration((int) $course->getId(), $lpId, (int) $document->getIid());
    }

    public function testATeacherOfAnotherCourseCannotRemoveThePicture(): void
    {
        self::bootKernel();
        $course = $this->createCourse('LPI owner rm '.uniqid());
        $otherCourse = $this->createCourse('LPI other rm '.uniqid());
        $this->authenticateAsTeacherOf($course);
        $lpId = $this->createLearningPath((int) $course->getId());
        $document = $this->createImageDocument($course, 400, 400, 'image/png');
        $this->tool()->setLearningPathIllustration((int) $course->getId(), $lpId, (int) $document->getIid());
        $this->authenticateAsTeacherOf($otherCourse);

        try {
            $this->tool()->removeLearningPathIllustration((int) $course->getId(), $lpId);
            self::fail('Only a teacher of the course may remove the picture.');
        } catch (ToolCallException) {
            // Expected.
        }

        self::assertNotSame('', $this->storedPicture($lpId));
    }

    private function createLearningPath(int $courseId): int
    {
        $created = $this->tool()->createEmptyLearningPath($courseId, 'LPI '.uniqid());

        return (int) $created['learning_path']['learning_path_id'];
    }

    private function createImageDocument(Course $course, int $width, int $height, string $mimeType): CDocument
    {
        $image = imagecreatetruecolor($width, $height);
        $blue = (int) imagecolorallocate($image, 0, 0, 255);
        $red = (int) imagecolorallocate($image, 255, 0, 0);
        imagefill($image, 0, 0, $blue);
        $side = min($width, $height);
        $left = intdiv($width - $side, 2);
        imagefilledrectangle($image, $left, 0, $left + $side - 1, $side - 1, $red);
        ob_start();
        imagepng($image);
        $binary = (string) ob_get_clean();

        return $this->createDocument($course, 'lpi-'.uniqid().'.png', $mimeType, $binary);
    }

    private function createTextDocument(Course $course): CDocument
    {
        return $this->createDocument($course, 'lpi-'.uniqid().'.txt', 'text/plain', 'not an image');
    }

    private function createDocument(Course $course, string $fileName, string $mimeType, string $content): CDocument
    {
        /** @var CourseDocumentCreator $creator */
        $creator = self::getContainer()->get(CourseDocumentCreator::class);

        return $creator->create(
            new CourseDocumentInput(
                parentResourceNodeId: (int) $course->getResourceNode()->getId(),
                uploadFile: CreateUploadedFileHelper::fromString($fileName, $mimeType, $content),
            ),
            $course,
        );
    }

    private function documentBinary(CDocument $document): string
    {
        /** @var CDocumentRepository $repository */
        $repository = self::getContainer()->get(CDocumentRepository::class);

        return $repository->getResourceFileContent($document);
    }

    private function entityDocument(int $documentId): ?CDocument
    {
        return $this->getEntityManager()->find(CDocument::class, $documentId);
    }

    private function lpRepository(): CLpRepository
    {
        return self::getContainer()->get(CLpRepository::class);
    }

    private function storedPicture(int $lpId): string
    {
        $lp = $this->lpRepository()->find($lpId);
        $this->getEntityManager()->refresh($lp->getResourceNode());

        return $lp->getResourceNode()->hasResourceFile() ? $this->lpRepository()->getResourceFileContent($lp) : '';
    }

    private function storedMimeType(int $lpId): string
    {
        return (string) $this->lpRepository()->find($lpId)->getResourceNode()->getFirstResourceFile()?->getMimeType();
    }

    private function tool(): ManageCourseLearningPathTool
    {
        return self::getContainer()->get(ManageCourseLearningPathTool::class);
    }

    private function authenticateAsTeacherOf(Course $course): void
    {
        $teacher = $this->createUser('lpi_teacher_'.uniqid('', true), '', '', 'ROLE_TEACHER');

        $em = $this->getEntityManager();
        $em->persist(
            (new CourseRelUser())
                ->setCourse($course)
                ->setUser($teacher)
                ->setStatus(CourseRelUser::TEACHER)
                ->setRelationType(0)
        );
        $em->flush();
        // A real request loads the course and its teachers fresh from the database.
        $em->refresh($course);

        self::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($teacher, 'api', $teacher->getRoles())
        );
    }
}
