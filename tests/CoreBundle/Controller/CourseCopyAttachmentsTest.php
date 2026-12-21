<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Component\CourseCopy\Course as LegacyCourse;
use Chamilo\CourseBundle\Component\CourseCopy\CourseArchiver;
use Chamilo\CourseBundle\Component\CourseCopy\CourseBuilder;
use Chamilo\CourseBundle\Component\CourseCopy\CourseRestorer;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CAnnouncementAttachment;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CCalendarEventAttachment;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CAnnouncementAttachmentRepository;
use Chamilo\CourseBundle\Repository\CAnnouncementRepository;
use Chamilo\CourseBundle\Repository\CCalendarEventAttachmentRepository;
use Chamilo\CourseBundle\Repository\CCalendarEventRepository;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use const JSON_THROW_ON_ERROR;

/**
 * Copying a course lost all the files attached to announcements and calendar events, while the copy was reported as
 * finished.
 */
final class CourseCopyAttachmentsTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        Container::setContainer(self::getContainer());
    }

    public function testCopyingACourseCopiesTheAttachedFiles(): void
    {
        $source = $this->sourceCourse();
        $target = $this->createCourse('Attachment copy target');

        $this->copyCourse($source, $target);

        $expected = [
            'event-1.txt' => 'first event file',
            'event-2.txt' => 'second event file',
            'news-1.txt' => 'first news file',
            'news-2.txt' => 'second news file',
        ];
        $this->assertSame($expected, $this->attachedFiles($target));
        $this->assertSame($expected, $this->attachedFiles($source), 'The source course must keep its files.');
    }

    /**
     * Opening a backup to import it extracts it on the server, where it stays if the import is not finished.
     */
    public function testACopyDoesNotTakeTheDocumentsOfAnUnfinishedImport(): void
    {
        $source = $this->sourceCourse();
        $target = $this->createCourse('Attachment copy unfinished import');
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('notes.txt')
            ->setParent($source)
            ->setCreator($this->getAdmin())
            ->addCourseLink($source)
        ;
        $documents = self::getContainer()->get(CDocumentRepository::class);
        $documents->create($document);
        $documents->addFileFromString($document, 'notes.txt', 'text/plain', 'document of the course');

        $builder = $this->builder($source, ['documents']);
        $content = $builder->build(0, $source->getCode());
        $path = current($content->resources[RESOURCE_DOCUMENT])->path;
        $import = CourseArchiver::getBackupDir().'/CourseArchiver_unfinished';
        $filesystem = new Filesystem();

        try {
            $filesystem->dumpFile($import.'/'.$path, 'document of another course');
            $filesystem->dumpFile($import.'/course_info.dat', '');
            $this->copyCourse($source, $target);
        } finally {
            $filesystem->remove($import);
        }

        $copies = $this->getEntityManager()->createQuery(
            'SELECT d FROM '.CDocument::class." d JOIN d.resourceNode n JOIN n.resourceLinks l
            WHERE l.course = :course AND d.filetype = 'file'"
        )->setParameter('course', $target->getId())->getResult();
        $contents = array_map(static fn (CDocument $copy): string => $documents->getResourceFileContent($copy), $copies);
        $this->assertNotContains('document of another course', $contents);
    }

    public function testCopyingToASessionLinksTheAttachmentsToTheSession(): void
    {
        $source = $this->sourceCourse();
        $session = $this->createSession('Attachment copy session');
        $session->addCourse($source);
        self::getContainer()->get(SessionRepository::class)->update($session);

        $this->restore($this->build($source), $source, (int) $session->getId(), true);

        $this->assertCount(4, $this->attachedFiles($source, $session));
    }

    public function testAMissingFileDoesNotStopTheCopy(): void
    {
        $source = $this->sourceCourse();
        $target = $this->createCourse('Attachment copy missing file');
        $em = $this->getEntityManager();
        $attachment = $em->getRepository(CAnnouncementAttachment::class)->findOneBy(['filename' => 'news-1.txt']);
        $nodes = Container::getResourceNodeRepository();
        $nodes->getFileSystem()->delete($nodes->getFilename($attachment->getResourceNode()->getFirstResourceFile()));

        $this->restore($this->build($source), $target, 0, true);

        $this->assertSame(['event-1.txt', 'event-2.txt', 'news-2.txt'], array_keys($this->attachedFiles($target)));
    }

    /**
     * The ids of a backup file are not trusted: they could be those of any other course.
     */
    public function testABackupCannotTakeTheAttachmentsOfACourse(): void
    {
        $source = $this->sourceCourse();
        $target = $this->createCourse('Attachment copy import');

        $this->restore($this->build($source), $target, 0, false);

        $this->assertSame([], $this->attachedFiles($target));
    }

    public function testAttachmentsOfABackupAreRestored(): void
    {
        $source = $this->sourceCourse();
        $target = $this->createCourse('Attachment copy backup');
        $backup = $this->build($source);
        $root = sys_get_temp_dir().'/attachments_'.uniqid('', true);

        try {
            mkdir($root.'/upload/announcements', 0o777, true);
            mkdir($root.'/upload/calendar', 0o777, true);
            $backup->backup_path = $root;
            foreach ($backup->resources[RESOURCE_ANNOUNCEMENT] as $announcement) {
                foreach ($announcement->attachments as $attachment) {
                    file_put_contents($root.'/upload/announcements/'.$attachment['path'], 'backup '.$attachment['filename']);
                }
            }
            foreach ($backup->resources[RESOURCE_EVENT] as $event) {
                $event->attachment_path = 'stored';
                $event->attachment_filename = 'event-1.txt';
            }
            file_put_contents($root.'/upload/calendar/stored', 'backup event-1.txt');

            $this->restore($backup, $target, 0, false);

            $this->assertSame([
                'event-1.txt' => 'backup event-1.txt',
                'news-1.txt' => 'backup news-1.txt',
                'news-2.txt' => 'backup news-2.txt',
            ], $this->attachedFiles($target));
        } finally {
            foreach (glob($root.'/upload/*/*') as $file) {
                unlink($file);
            }
            rmdir($root.'/upload/announcements');
            rmdir($root.'/upload/calendar');
            rmdir($root.'/upload');
            rmdir($root);
        }
    }

    private function sourceCourse(): Course
    {
        $course = $this->createCourse('Attachment copy source');
        $admin = $this->getAdmin();

        $announcement = (new CAnnouncement())
            ->setTitle('News')
            ->setContent('<p>News</p>')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CAnnouncementRepository::class)->create($announcement);
        $repo = self::getContainer()->get(CAnnouncementAttachmentRepository::class);
        foreach (['news-1.txt' => 'first news file', 'news-2.txt' => 'second news file'] as $name => $content) {
            $attachment = (new CAnnouncementAttachment())
                ->setFilename($name)
                ->setPath(uniqid('announce_', true))
                ->setComment('')
                ->setSize(\strlen($content))
                ->setAnnouncement($announcement)
                ->setParent($announcement)
                ->setCreator($admin)
                ->addCourseLink($course)
            ;
            $repo->create($attachment);
            $repo->addFileFromString($attachment, $name, 'text/plain', $content);
        }

        $event = (new CCalendarEvent())
            ->setTitle('Meeting')
            ->setContent('Meeting')
            ->setStartDate(new DateTime('2026-01-01 10:00'))
            ->setEndDate(new DateTime('2026-01-01 11:00'))
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CCalendarEventRepository::class)->create($event);
        $repo = self::getContainer()->get(CCalendarEventAttachmentRepository::class);
        foreach (['event-1.txt' => 'first event file', 'event-2.txt' => 'second event file'] as $name => $content) {
            $attachment = (new CCalendarEventAttachment())
                ->setFilename($name)
                ->setComment('')
                ->setEvent($event)
                ->setParent($event)
                ->setCreator($admin)
                ->addCourseLink($course)
            ;
            $repo->create($attachment);
            $repo->addFileFromString($attachment, $name, 'text/plain', $content);
        }

        $this->getEntityManager()->clear();

        return $this->getEntityManager()->find(Course::class, $course->getId());
    }

    private function build(Course $source): LegacyCourse
    {
        $content = $this->builder($source, ['announcements', 'events'])->build(0, $source->getCode());
        // The builder adds this when files are in the default directory, which the tests do not use
        $content->resources[RESOURCE_ASSET] = ['upload/announcements/file' => ['abs' => __FILE__, 'size' => 1]];

        return $content;
    }

    /**
     * @param string[] $tools
     */
    private function builder(Course $source, array $tools): CourseBuilder
    {
        Database::setManager($this->getEntityManager());
        $request = Request::create('/');
        $request->setSession(new HttpSession(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        $admin = $this->getAdmin();
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );

        $builder = new CourseBuilder('partial', api_get_course_info($source->getCode()));
        $builder->set_tools_to_build($tools);

        return $builder;
    }

    private function copyCourse(Course $source, Course $target): void
    {
        $this->client->loginUser($this->getAdmin());
        $this->client->request(
            'POST',
            '/course_maintenance/'.$target->getResourceNode()->getId().'/copy/execute?cid='.$target->getId().'&sid=0&gid=0',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            json_encode(['sourceCourseId' => $source->getCode(), 'copyOption' => 'full_copy'], JSON_THROW_ON_ERROR)
        );
        $this->assertResponseIsSuccessful();
    }

    private function restore(LegacyCourse $content, Course $target, int $sessionId, bool $directCopy): void
    {
        $restorer = new CourseRestorer($content);
        $restorer->set_file_option(FILE_RENAME);
        $restorer->setDirectCopy($directCopy);
        $restorer->restore($target->getCode(), $sessionId);

        $this->assertSame([], $restorer->getFailedTools());
    }

    /**
     * @return array<string, string> content by file name
     */
    private function attachedFiles(Course $course, ?Session $session = null): array
    {
        $em = $this->getEntityManager();
        $em->clear();

        $files = [];
        foreach ([CAnnouncementAttachment::class, CCalendarEventAttachment::class] as $class) {
            $query = $em->createQuery(
                "SELECT a FROM $class a JOIN a.resourceNode n JOIN n.resourceLinks l WHERE l.course = :course AND "
                .(null === $session ? 'l.session IS NULL' : 'l.session = :session')
            )->setParameter('course', $course->getId());
            if (null !== $session) {
                $query->setParameter('session', $session->getId());
            }

            /** @var AbstractResource $attachment */
            foreach ($query->getResult() as $attachment) {
                $files[$attachment->getResourceName()] = $em->getRepository($class)->getResourceFileContent($attachment);
            }
        }
        ksort($files);

        return $files;
    }
}
