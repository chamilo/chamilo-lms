<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use ZipArchive;

/**
 * Downloading a node without a file of its own (a folder, or the course itself) builds a ZIP of
 * its descendants. Being allowed to see the folder must not hand out the files inside it that the
 * user could not download one by one, such as the documents a teacher keeps hidden.
 */
class ResourceControllerFolderDownloadAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string VISIBLE_FILE = 'published-notes.txt';
    private const string HIDDEN_FILE = 'hidden-exam-answers.txt';
    private const string FILE_IN_HIDDEN_FOLDER = 'published-in-hidden-folder.txt';

    public function testLearnerZipOfTheCourseLeavesOutHiddenDocuments(): void
    {
        $client = static::createClient();
        [$course, $student] = $this->createCourseWithDocuments();

        $client->loginUser($student);
        $client->request('GET', $this->courseZipUrl($course));

        $this->assertResponseIsSuccessful();
        $names = $this->zipEntryNames($client);
        $this->assertContains(self::VISIBLE_FILE, $names);
        $this->assertNotContains(self::HIDDEN_FILE, $names, 'A hidden document must not reach a learner through the course ZIP.');
    }

    public function testLearnerZipOfTheCourseLeavesOutTheFilesOfAHiddenFolder(): void
    {
        $client = static::createClient();
        [$course, $student] = $this->createCourseWithDocuments();

        // Hiding a folder does not change the visibility of the files it holds.
        $folder = $this->createDocument($course, $this->getUser('admin'), 'exam', ResourceLink::VISIBILITY_DRAFT, 'folder');
        $this->createDocument($course, $this->getUser('admin'), self::FILE_IN_HIDDEN_FOLDER, ResourceLink::VISIBILITY_PUBLISHED, 'file', $folder);

        $client->loginUser($student);
        $client->request('GET', $this->courseZipUrl($course));

        $this->assertResponseIsSuccessful();
        $names = $this->zipEntryNames($client);
        $this->assertContains(self::VISIBLE_FILE, $names);
        $this->assertNotContains(self::FILE_IN_HIDDEN_FOLDER, $names, 'A learner must not get the files of a hidden folder through the course ZIP.');

        $client->loginUser($this->getUser('admin'));
        $client->request('GET', $this->courseZipUrl($course));

        $this->assertResponseIsSuccessful();
        $this->assertContains(self::FILE_IN_HIDDEN_FOLDER, $this->zipEntryNames($client));
    }

    public function testLearnerCannotDownloadTheHiddenDocumentDirectly(): void
    {
        $client = static::createClient();
        [$course, $student, $hidden] = $this->createCourseWithDocuments();

        $client->loginUser($student);
        $client->request(
            'GET',
            '/r/document/files/'.$hidden->getResourceNode()->getUuid()->toRfc4122().'/download?cid='.$course->getId().'&sid=0'
        );

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminZipOfTheCourseKeepsEveryDocument(): void
    {
        $client = static::createClient();
        [$course] = $this->createCourseWithDocuments();

        $client->loginUser($this->getUser('admin'));
        $client->request('GET', $this->courseZipUrl($course));

        $this->assertResponseIsSuccessful();
        $names = $this->zipEntryNames($client);
        $this->assertContains(self::VISIBLE_FILE, $names);
        $this->assertContains(self::HIDDEN_FILE, $names);
    }

    public function testFolderDownloadWithoutAnyAllowedFileIsNotFound(): void
    {
        $client = static::createClient();
        [$course, $student] = $this->createCourseWithDocuments();

        $client->loginUser($student);
        $client->request(
            'GET',
            '/r/dropbox/dropbox/'.$course->getResourceNode()->getUuid()->toRfc4122().'/download?cid='.$course->getId().'&sid=0'
        );

        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * @return array{Course, User, CDocument}
     */
    private function createCourseWithDocuments(): array
    {
        $admin = $this->getUser('admin');
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Folder ZIP access');
        $course->setVisibility(Course::REGISTERED);
        $student = $this->createUser('folder_zip_student');
        $course->addUserAsStudent($student);
        $courseRepo->update($course);
        $this->getEntityManager()->refresh($student);

        $this->createDocument($course, $admin, self::VISIBLE_FILE, ResourceLink::VISIBILITY_PUBLISHED);
        $hidden = $this->createDocument($course, $admin, self::HIDDEN_FILE, ResourceLink::VISIBILITY_DRAFT);

        return [$course, $student, $hidden];
    }

    private function createDocument(
        Course $course,
        User $creator,
        string $fileName,
        int $visibility,
        string $filetype = 'file',
        ?CDocument $parent = null,
    ): CDocument {
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        $document = (new CDocument())
            ->setFiletype($filetype)
            ->setTitle($fileName)
            ->setParent($parent ?? $course)
            ->setCreator($creator)
            ->addCourseLink($course, null, null, $visibility)
        ;
        $documentRepo->create($document);

        if ('file' === $filetype) {
            $documentRepo->addFileFromString($document, $fileName, 'text/plain', 'content of '.$fileName, true);
        }

        return $document;
    }

    private function courseZipUrl(Course $course): string
    {
        return '/r/document/files/'.$course->getResourceNode()->getUuid()->toRfc4122()
            .'/download?cid='.$course->getId().'&sid=0';
    }

    /**
     * @return string[]
     */
    private function zipEntryNames(KernelBrowser $client): array
    {
        $path = tempnam(sys_get_temp_dir(), 'folder_zip_');
        file_put_contents($path, $client->getInternalResponse()->getContent());

        $zip = new ZipArchive();
        $this->assertTrue(true === $zip->open($path), 'The response must be a ZIP archive.');

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        unlink($path);

        return $names;
    }
}
