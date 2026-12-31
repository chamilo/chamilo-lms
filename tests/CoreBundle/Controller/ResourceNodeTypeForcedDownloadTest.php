<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CAnnouncementAttachment;
use Chamilo\CourseBundle\Entity\CBlog;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CDropboxFile;
use Chamilo\CourseBundle\Repository\CAnnouncementAttachmentRepository;
use Chamilo\CourseBundle\Repository\CAnnouncementRepository;
use Chamilo\CourseBundle\Repository\CBlogRepository;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CDropboxFileRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A file named "*.html" is rendered inline as text/html regardless of its sniffed MIME type
 * (ResourceController::processFile normalizes the MIME from the extension). For Dropbox and
 * Blog attachments this must never happen: both tools accept uploads from course members with
 * no extension restriction, so an HTML-named upload must always be forced to a neutral download.
 *
 * The Dropbox gap: the node type was not in the forced-download list at all.
 * The Blog/social gap: the forced-download decision was keyed on the client-chosen `{type}` URL
 * segment instead of the resource node's own type, so requesting the same node UUID through a
 * different route dropped the protection.
 */
final class ResourceNodeTypeForcedDownloadTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testDropboxFileNamedHtmlIsForcedToDownload(): void
    {
        $client = self::createClient();
        $teacher = $this->createUser('dropbox_node_teacher');
        $student = $this->createUser('dropbox_node_student');
        $course = $this->createCourse('Dropbox Node Type');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);

        /** @var CDropboxFileRepository $fileRepo */
        $fileRepo = self::getContainer()->get(CDropboxFileRepository::class);
        $file = (new CDropboxFile())
            ->setTitle('marker.html')
            ->setFilename('marker.html')
            ->setFilesize(0)
            ->setUploaderId((int) $teacher->getId())
            ->setLastUploadDate(new DateTime())
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
            ->setCId((int) $course->getId())
        ;
        $fileRepo->create($file);
        // The stored MIME is plain text, as a sniffer would read it: the override that matters
        // comes from the ".html" filename alone, matching the live-verified reproduction.
        $fileRepo->addFileFromString($file, 'marker.html', 'text/plain', 'not actually markup', true);

        /** @var CDropboxFile $file */
        $file = $fileRepo->find($file->getIid());
        $uuid = $file->getResourceNode()->getUuid()->toRfc4122();

        $client->loginUser($student);
        $client->request('GET', '/r/dropbox/files/'.$uuid.'/view?cid='.$course->getId());

        $this->assertResponseIsSuccessful();
        $response = $client->getResponse();
        $this->assertStringStartsWith('application/octet-stream', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testBlogAttachmentIsForcedToDownloadEvenThroughAnotherUrlSegment(): void
    {
        $client = self::createClient();
        $teacher = $this->createUser('blog_node_teacher');
        $student = $this->createUser('blog_node_student');
        $course = $this->createCourse('Blog Node Type');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);

        /** @var CBlogRepository $blogRepo */
        $blogRepo = self::getContainer()->get(CBlogRepository::class);
        $blog = (new CBlog())
            ->setTitle('Blog')
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $blogRepo->create($blog);
        $blogRepo->addFileFromString($blog, 'evil.html', 'text/plain', 'not actually markup', true);

        /** @var CBlog $blog */
        $blog = $blogRepo->find($blog->getIid());
        $uuid = $blog->getResourceNode()->getUuid()->toRfc4122();

        $client->loginUser($student);
        // Deliberately request through a `{type}` segment ("files", as a document download would
        // use) other than the one the real blog attachment route uses: the fix keys the decision
        // on the node's own resource type, so the URL segment must not matter.
        $client->request('GET', '/r/document/files/'.$uuid.'/view?cid='.$course->getId());

        $this->assertResponseIsSuccessful();
        $response = $client->getResponse();
        $this->assertStringStartsWith('application/octet-stream', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
    }

    public function testAnnouncementAttachmentIsForcedToDownload(): void
    {
        $client = self::createClient();
        $teacher = $this->createUser('announcement_node_teacher');
        $student = $this->createUser('announcement_node_student');
        $course = $this->createCourse('Announcement Node Type');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);

        /** @var CAnnouncementRepository $announcementRepo */
        $announcementRepo = self::getContainer()->get(CAnnouncementRepository::class);
        $announcement = (new CAnnouncement())
            ->setTitle('Announcement')
            ->setContent('body')
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $announcementRepo->create($announcement);

        /** @var CAnnouncementAttachmentRepository $attachmentRepo */
        $attachmentRepo = self::getContainer()->get(CAnnouncementAttachmentRepository::class);
        $attachment = (new CAnnouncementAttachment())
            ->setPath('marker.html')
            ->setFilename('marker.html')
            ->setSize(0)
            ->setAnnouncement($announcement)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $attachmentRepo->create($attachment);
        $attachmentRepo->addFileFromString($attachment, 'marker.html', 'text/plain', 'not actually markup', true);

        /** @var CAnnouncementAttachment $attachment */
        $attachment = $attachmentRepo->find($attachment->getIid());
        $uuid = $attachment->getResourceNode()->getUuid()->toRfc4122();

        $client->loginUser($student);
        $client->request('GET', '/r/announcement/files/'.$uuid.'/view?cid='.$course->getId());

        $this->assertResponseIsSuccessful();
        $response = $client->getResponse();
        $this->assertStringStartsWith('application/octet-stream', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testOrdinaryHtmlDocumentIsStillRenderedInline(): void
    {
        $client = self::createClient();
        $teacher = $this->createUser('document_node_teacher');
        $course = $this->createCourse('Document Node Type');
        $course->addUserAsTeacher($teacher);

        /** @var CDocumentRepository $documentRepo */
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('legit.html')
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $documentRepo->create($document);
        $documentRepo->addFileFromString($document, 'legit.html', 'text/html', '<html><body>legit</body></html>', true);

        /** @var CDocument $document */
        $document = $documentRepo->find($document->getIid());
        $uuid = $document->getResourceNode()->getUuid()->toRfc4122();

        $client->loginUser($teacher);
        $client->request('GET', '/r/document/files/'.$uuid.'/view?cid='.$course->getId());

        $this->assertResponseIsSuccessful();
        $response = $client->getResponse();
        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertNull($response->headers->get('Content-Security-Policy'));
    }

    public function testHtmlDocumentOfALearnerIsSandboxed(): void
    {
        $client = self::createClient();
        $teacher = $this->createUser('learner_document_teacher');
        $student = $this->createUser('learner_document_student');
        $course = $this->createCourse('Learner Document');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);

        /** @var CDocumentRepository $documentRepo */
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        $uuids = [];
        foreach (['page.html' => 'text/html', 'page.xml' => 'text/xml'] as $name => $mimeType) {
            $document = (new CDocument())
                ->setFiletype('file')
                ->setTitle($name)
                ->setParent($course)
                ->setCreator($student)
                ->addCourseLink($course)
            ;
            $documentRepo->create($document);
            $documentRepo->addFileFromString($document, $name, $mimeType, '<html><body>page</body></html>', true);

            /** @var CDocument $document */
            $document = $documentRepo->find($document->getIid());
            $uuids[] = $document->getResourceNode()->getUuid()->toRfc4122();
        }

        $client->loginUser($teacher);
        foreach ($uuids as $uuid) {
            $client->request('GET', '/r/document/files/'.$uuid.'/view?cid='.$course->getId());

            $this->assertResponseIsSuccessful();
            // No allow-scripts: the markup of a learner never runs in the platform origin. allow-same-origin
            // keeps the session cookie on its images, which a bare sandbox loses.
            $this->assertSame('sandbox allow-same-origin', $client->getResponse()->headers->get('Content-Security-Policy'));
        }
    }
}
