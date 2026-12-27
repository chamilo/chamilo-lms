<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CourseBundle\Component\CourseCopy\CommonCartridge\Import\Imscc13Import;
use Chamilo\CourseBundle\Component\CourseCopy\CourseArchiver;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CAnnouncementAttachment;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CAnnouncementAttachmentRepository;
use Chamilo\CourseBundle\Repository\CAnnouncementRepository;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use FilesystemIterator;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

/**
 * Copies and exports of a course read its files in var/upload/resource instead of the configured storage: with a remote
 * storage they were left out, and the operation was still reported as finished. The test storage is not in
 * var/upload/resource either, so these tests fail in the same way with local files.
 */
final class CourseMaintenanceStorageTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const DOCUMENT = 'content of the document';
    private const ATTACHMENT = 'content of the attachment';

    private KernelBrowser $client;
    private string $directory;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        Container::setContainer(self::getContainer());
        $this->client->loginUser($this->getAdmin());
        $this->directory = sys_get_temp_dir().'/course_storage_'.bin2hex(random_bytes(8));
        mkdir($this->directory);
        // A copy would take its documents from a backup left there by another test
        CourseArchiver::cleanBackupDir();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    public function testACopyContainsTheDocuments(): void
    {
        $source = $this->courseWithFiles();
        $target = $this->createCourse('Storage copy target');

        $message = $this->copy($source, $target);

        $this->assertSame('Copy finished', $message);
        $this->assertSame([self::DOCUMENT], $this->documents($target));
        $this->assertSame([self::DOCUMENT], $this->documents($source), 'The source course must keep its file.');
    }

    public function testACopyTellsWhichFilesAreMissing(): void
    {
        $source = $this->courseWithFiles();
        $target = $this->createCourse('Storage copy incomplete');
        $nodes = self::getContainer()->get(ResourceNodeRepository::class);
        $document = $this->courseDocuments($source)[0];
        $nodes->getFileSystem()->delete($nodes->getFilename($document->getResourceNode()->getFirstResourceFile()));

        $message = $this->copy($source, $target);

        $this->assertStringContainsString('notes.txt', $message);
    }

    public function testAMoodleExportContainsTheFiles(): void
    {
        $course = $this->courseWithFiles();
        $image = $this->addIllustration($course);

        $this->request($course, '/moodle/export/execute', ['moodleVersion' => '4', 'scope' => 'full']);

        $this->assertResponseIsSuccessful();
        $export = (string) $this->client->getInternalResponse()->getContent();
        $archive = $this->directory.(str_starts_with($export, 'PK') ? '/export.zip' : '/export.tar.gz');
        file_put_contents($archive, $export);
        $contents = $this->contents($archive);
        $this->assertContains(self::DOCUMENT, $contents);
        $this->assertContains(self::ATTACHMENT, $contents, 'The file attached to an announcement is missing.');
        $this->assertContains($image, $contents, 'The image of the course is missing.');
    }

    public function testACommonCartridgeExportContainsTheDocuments(): void
    {
        $course = $this->courseWithFiles();

        $this->request($course, '/cc13/export/execute', ['scope' => 'full']);

        $this->assertResponseIsSuccessful();
        $result = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Export finished.', $result['message']);
        $export = sys_get_temp_dir().'/'.$result['file'];

        try {
            copy($export, $this->directory.'/export.zip');
        } finally {
            unlink($export);
        }
        $this->assertContains(self::DOCUMENT, $this->contents($this->directory.'/export.zip'));
    }

    public function testTheStorageCheckOfACommonCartridgeImportLeavesNothingBehind(): void
    {
        $storage = self::getContainer()->get(ResourceNodeRepository::class)->getFileSystem();

        (new ReflectionMethod(Imscc13Import::class, 'assertResourceFsWritable'))->invoke(null);

        foreach ($storage->listContents('') as $item) {
            $this->assertStringNotContainsString('write-test', $item->path());
        }
    }

    private function copy(Course $source, Course $target): string
    {
        $this->request($target, '/copy/execute', ['sourceCourseId' => $source->getCode(), 'copyOption' => 'full_copy']);
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['message'];
    }

    private function request(Course $course, string $path, array $payload): void
    {
        $this->client->request(
            'POST',
            '/course_maintenance/'.$course->getResourceNode()->getId().$path.'?cid='.$course->getId().'&sid=0&gid=0',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }

    private function courseWithFiles(): Course
    {
        $course = $this->createCourse('Storage source');
        $admin = $this->getAdmin();

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('notes.txt')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $documents = self::getContainer()->get(CDocumentRepository::class);
        $documents->create($document);
        $documents->addFileFromString($document, 'notes.txt', 'text/plain', self::DOCUMENT);

        $announcement = (new CAnnouncement())
            ->setTitle('News')
            ->setContent('<p>News</p>')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CAnnouncementRepository::class)->create($announcement);
        $attachment = (new CAnnouncementAttachment())
            ->setFilename('attachment.txt')
            ->setPath(uniqid('announce_', true))
            ->setComment('')
            ->setSize(\strlen(self::ATTACHMENT))
            ->setAnnouncement($announcement)
            ->setParent($announcement)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $attachments = self::getContainer()->get(CAnnouncementAttachmentRepository::class);
        $attachments->create($attachment);
        $attachments->addFileFromString($attachment, 'attachment.txt', 'text/plain', self::ATTACHMENT);

        $this->getEntityManager()->clear();

        return $this->getEntityManager()->find(Course::class, $course->getId());
    }

    private function addIllustration(Course $course): string
    {
        $path = $this->directory.'/cover.png';
        $image = imagecreatetruecolor(4, 4);
        imagepng($image, $path);
        $content = (string) file_get_contents($path);

        self::getContainer()->get(IllustrationRepository::class)->addIllustration(
            $course,
            $this->getAdmin(),
            new UploadedFile($path, 'cover.png', 'image/png', null, true)
        );

        return $content;
    }

    /**
     * @return CDocument[]
     */
    private function courseDocuments(Course $course): array
    {
        return $this->getEntityManager()->createQuery(
            'SELECT d FROM '.CDocument::class." d JOIN d.resourceNode n JOIN n.resourceLinks l
            WHERE l.course = :course AND d.filetype = 'file'"
        )->setParameter('course', $course->getId())->getResult();
    }

    /**
     * @return string[]
     */
    private function documents(Course $course): array
    {
        $this->getEntityManager()->clear();
        $repo = self::getContainer()->get(CDocumentRepository::class);

        return array_map(
            static fn (CDocument $document): string => $repo->getResourceFileContent($document),
            $this->courseDocuments($course)
        );
    }

    /**
     * @return string[] contents of the files of an archive
     */
    private function contents(string $archive): array
    {
        $target = $this->directory.'/extracted';
        (new PharData($archive))->extractTo($target);

        $contents = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $content = file_get_contents($file->getPathname());
            self::assertIsString($content);
            $contents[] = $content;
        }

        return $contents;
    }
}
