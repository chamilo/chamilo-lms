<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\SessionLoginTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use ZipArchive;

/**
 * Regression tests for the corrections package upload advisory.
 *
 * The ZIP is extracted to disk before it is read: the extraction directory must not outlive the
 * request, or every upload would leave its content behind.
 */
final class StudentPublicationCorrectionsPackageTest extends AbstractApiTest
{
    use SessionLoginTrait;
    use ChamiloTestTrait;

    /**
     * @return array{teacher: User, assignment: CStudentPublication}
     */
    private function bootstrapAssignment(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Corrections Zip Course '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('corrections_zip_teacher_'.$suffix);
        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        $assignment = (new CStudentPublication())
            ->setTitle('Corrections Zip Assignment '.$suffix)
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(100)
            ->setCreator($teacher)
            ->setActive(1)
            ->addCourseLink($course)
        ;
        $em = $this->getEntityManager();
        $em->persist($assignment);
        $em->flush();

        return ['teacher' => $teacher, 'assignment' => $assignment];
    }

    private function buildZip(int $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'corrections_test_');
        $zip = new ZipArchive();
        $this->assertTrue(true === $zip->open($path, ZipArchive::OVERWRITE));
        for ($index = 0; $index < $entries; $index++) {
            $zip->addFromString('unmatched_'.$index.'.txt', 'x');
        }
        $zip->close();

        return $path;
    }

    private function upload(User $teacher, CStudentPublication $assignment, string $zipPath): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request(
            'POST',
            '/assignments/'.$assignment->getIid().'/upload-corrections-package',
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => ['files' => ['file' => new UploadedFile($zipPath, 'corrections.zip', 'application/zip', null, true)]],
            ]
        );
    }

    /**
     * @return array<int, string>
     */
    private function extractionDirectories(): array
    {
        return glob(self::getContainer()->getParameter('kernel.cache_dir').'/corrections_*') ?: [];
    }

    public function testExtractionDirectoryIsRemovedAfterTheUpload(): void
    {
        $ctx = $this->bootstrapAssignment('cleanup');
        $zipPath = $this->buildZip(2);
        $before = $this->extractionDirectories();

        $this->upload($ctx['teacher'], $ctx['assignment'], $zipPath);
        @unlink($zipPath);

        $this->assertResponseIsSuccessful();
        $this->assertSame($before, $this->extractionDirectories());
    }

    /**
     * The extraction relies on ZipArchive to keep every entry inside its destination.
     */
    public function testEntryNamesCannotLeaveTheExtractionDirectory(): void
    {
        $ctx = $this->bootstrapAssignment('traversal');
        $marker = 'corrections_marker_'.bin2hex(random_bytes(4)).'.txt';
        $zipPath = tempnam(sys_get_temp_dir(), 'corrections_test_');
        $zip = new ZipArchive();
        $this->assertTrue(true === $zip->open($zipPath, ZipArchive::OVERWRITE));
        $zip->addFromString('../'.$marker, 'x');
        $zip->addFromString('folder/../../../'.$marker, 'x');
        $zip->close();

        $this->upload($ctx['teacher'], $ctx['assignment'], $zipPath);
        @unlink($zipPath);

        $this->assertResponseIsSuccessful();
        $cacheDir = self::getContainer()->getParameter('kernel.cache_dir');
        foreach ([$cacheDir, \dirname($cacheDir), \dirname($cacheDir, 2)] as $directory) {
            $this->assertFileDoesNotExist($directory.'/'.$marker);
        }
    }

    public function testOnlyWhoMayEditTheAssignmentUploadsCorrectionsOrDownloadsThePackage(): void
    {
        $ctx = $this->bootstrapAssignment('access');
        $stranger = $this->createUser('corrections_zip_stranger_access');
        $zipPath = $this->buildZip(1);

        $this->upload($stranger, $ctx['assignment'], $zipPath);
        @unlink($zipPath);
        $this->assertResponseStatusCodeSame(403);

        $this->createClientWithCredentials($this->getUserTokenFromUser($stranger))->request(
            'GET',
            '/assignments/'.$ctx['assignment']->getIid().'/download-package'
        );
        $this->assertResponseStatusCodeSame(403);
    }
}
