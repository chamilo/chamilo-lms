<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTimeImmutable;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const DATE_ATOM;

class ResourceControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testDiskSpaceAction(): void
    {
        $client = static::createClient();
        $admin = $this->getUser('admin');
        $client->loginUser($admin);
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $diskQuota = 2042;
        $course = $this->createCourse('Test');
        $course->setDiskQuota($diskQuota);
        $courseRepo->update($course);

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('title 123')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;

        $documentRepo->create($document);
        $documentRepo->addFileFromString($document, 'test', 'text/html', 'my file', true);

        /** @var CDocument $document */
        $document = $documentRepo->find($document->getIid());
        $resourceFile = $document->getResourceNode()->getResourceFiles()->first();
        $this->assertNotNull($resourceFile);

        $nodeId = $course->getResourceNode()->getId();

        // Test course disk_space.
        $url = '/r/document/files/'.$nodeId.'/disk_space?cid='.$course->getId();
        $client->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        $fileSize = $resourceFile->getSize();

        // $this->assertStringContainsString((string) $diskQuota, $content);
        $this->assertStringContainsString((string) $fileSize, $content);
        $this->assertStringContainsString((string) ($diskQuota - $fileSize), $content);
    }

    public function testDownloadAction(): void
    {
        $client = static::createClient();
        $admin = $this->getUser('admin');
        $client->loginUser($admin);
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $course = $this->createCourse('Test');

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('title 123')
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;

        $documentRepo->create($document);
        $documentRepo->addFileFromString($document, 'test', 'text/html', 'my file', true);

        /** @var CDocument $document */
        $document = $documentRepo->find($document->getIid());
        $node = $document->getResourceNode();
        $this->assertTrue($node->hasResourceFile());

        $id = $node->getUuid()->toRfc4122();

        // Download document.
        $urlDownload = '/r/document/files/'.$id.'/download';
        $client->request('GET', $urlDownload);
        $this->assertResponseIsSuccessful();

        // Download all documents.
        $id = $course->getResourceNode()->getUuid()->toRfc4122();
        $urlDownload = '/r/document/files/'.$id.'/download';
        $client->request('GET', $urlDownload);
        $this->assertResponseIsSuccessful();
    }

    public function testViewAction(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();
        $admin = $this->getUser('admin');
        $client->loginUser($admin);
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $course = $this->createCourse('Test');

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('title 123')
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;

        $documentRepo->create($document);
        $content = '<html><p>HTML TEXT<p></html>';
        $documentRepo->addFileFromString($document, 'test', 'text/html', $content, true);

        /** @var CDocument $document */
        $document = $documentRepo->find($document->getIid());
        $node = $document->getResourceNode();
        $this->assertTrue($node->hasResourceFile());
        $id = $document->getResourceNode()->getUuid()->toRfc4122();
        $this->assertSame('text/html', $node->getResourceFiles()->first()->getMimeType());

        // View HTML document.
        $url = '/r/document/files/'.$id.'/view';
        $client->request('GET', $url);
        $this->assertResponseIsSuccessful();

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('title')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $documentRepo->create($document);
        $resourceFile = $documentRepo->addFile($document, $this->getUploadedFile());
        $resourceFile->setCrop('100,100,100,100');
        // Simulate a restored image whose persisted MIME metadata was too generic.
        $resourceFile->setMimeType('text/plain');
        $em->persist($resourceFile);
        $em->flush();

        $node = $document->getResourceNode();
        $this->assertTrue($node->hasResourceFile());
        $id = $document->getResourceNode()->getUuid()->toRfc4122();

        // View image.
        $url = '/r/document/files/'.$id.'/view';
        $client->request('GET', $url);
        $this->assertResponseIsSuccessful();
        self::assertStringStartsWith(
            'image/',
            (string) $client->getResponse()->headers->get('content-type')
        );

        // View image with params.
        $url = '/r/document/files/'.$id.'/view';
        $client->request('GET', $url, ['filter' => 'resource_show_preview']);
        $this->assertResponseIsSuccessful();
    }

    /**
     * Without the offset, the page cannot know that the date is in UTC and cannot show it in the user's time zone.
     */
    public function testTheDateOfAVariationHasItsOffset(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();
        $admin = $this->getUser('admin');
        $client->loginUser($admin);
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $course = $this->createCourse('File variation');

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('logo.png')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $documentRepo->create($document);
        $variation = $documentRepo->addFile($document, $this->getUploadedFile());
        $variation->setAccessUrl($this->getAccessUrl());
        $em->flush();

        $client->request('GET', '/r/resource_files/'.$document->getResourceNode()->getId().'/variants');

        $this->assertResponseIsSuccessful();
        $variations = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertCount(1, $variations);
        $date = DateTimeImmutable::createFromFormat(DATE_ATOM, $variations[0]['updatedAt']);
        self::assertInstanceOf(DateTimeImmutable::class, $date, $variations[0]['updatedAt']);
        self::assertSame($variation->getUpdatedAt()->getTimestamp(), $date->getTimestamp());
    }

    public function testViewHtmlPropagatesLearningPathContextToEmbeddedDocumentFiles(): void
    {
        $client = static::createClient();
        $admin = $this->getUser('admin');
        $client->loginUser($admin);
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $course = $this->createCourse('LP embedded file context');

        $embedded = (new CDocument())
            ->setFiletype('file')
            ->setTitle('embedded-image.jpg')
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $documentRepo->create($embedded);
        $documentRepo->addFile($embedded, $this->getUploadedFile());
        $embeddedUuid = $embedded->getResourceNode()->getUuid()->toRfc4122();

        $htmlDocument = (new CDocument())
            ->setFiletype('file')
            ->setTitle('lp-page.html')
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $documentRepo->create($htmlDocument);
        $documentRepo->addFileFromString(
            $htmlDocument,
            'lp-page.html',
            'text/html',
            '<html><body><img src="/r/document/files/'.$embeddedUuid.'/view" alt="embedded"></body></html>',
            true
        );

        $htmlUuid = $htmlDocument->getResourceNode()->getUuid()->toRfc4122();
        $client->request(
            'GET',
            '/r/document/files/'.$htmlUuid.'/view?cid='.$course->getId().'&lp_id=42&item_id=84'
        );

        $this->assertResponseIsSuccessful();

        // The view action answers with a StreamedResponse, whose body the browser
        // already drained into the internal response; getResponse()->getContent()
        // would be empty.
        $content = (string) $client->getInternalResponse()->getContent();

        self::assertStringContainsString(
            '/r/document/files/'.$embeddedUuid.'/view?origin=learnpath&amp;cid='.$course->getId().'&amp;lp_id=42&amp;lp_item_id=84',
            $content
        );
    }

    /**
     * A viewed image (a custom tool icon, a picture in a course page) is kept by the browser of this
     * user for a short time, and an unchanged one is then answered with a 304 instead of being
     * processed and sent again. An HTML page keeps the session default and is never cached.
     */
    public function testViewImageIsCachedPrivatelyByTheBrowserAndRevalidated(): void
    {
        $client = static::createClient();
        $admin = $this->getUser('admin');
        $client->loginUser($admin);
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $course = $this->createCourse('Image browser cache');

        $image = (new CDocument())
            ->setFiletype('file')
            ->setTitle('cached-logo.png')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $documentRepo->create($image);
        $documentRepo->addFile($image, $this->getUploadedFile());
        $url = '/r/document/files/'.$image->getResourceNode()->getUuid()->toRfc4122().'/view?cid='.$course->getId();

        $page = (new CDocument())
            ->setFiletype('file')
            ->setTitle('not-cached.html')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $documentRepo->create($page);
        $documentRepo->addFileFromString($page, 'not-cached.html', 'text/html', '<html><body>x</body></html>', true);
        $pageUrl = '/r/document/files/'.$page->getResourceNode()->getUuid()->toRfc4122().'/view?cid='.$course->getId();

        $client->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $headers = $client->getResponse()->headers;
        self::assertTrue($headers->hasCacheControlDirective('private'));
        self::assertFalse($headers->hasCacheControlDirective('public'));
        self::assertSame('300', $headers->getCacheControlDirective('max-age'));
        $etag = (string) $headers->get('ETag');
        self::assertNotSame('', $etag);

        $client->request('GET', $url, server: ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(304);

        // Another size is another image: its ETag differs, so the browser cannot reuse the first one.
        $client->request('GET', $url.'&w=20', server: ['HTTP_IF_NONE_MATCH' => $etag]);
        $this->assertResponseIsSuccessful();

        $client->request('GET', $pageUrl);
        $this->assertResponseIsSuccessful();
        self::assertNull($client->getResponse()->headers->get('ETag'));
        self::assertNotSame('300', $client->getResponse()->headers->getCacheControlDirective('max-age'));
    }

    /**
     * The certificate tags are computed only when the file is HTML (so that an image does not pay for
     * reading the gradebook), and an HTML file viewed in a course must still get them replaced.
     */
    public function testViewHtmlReplacesTheCertificateTagsInACourse(): void
    {
        $client = static::createClient();
        $admin = $this->getUser('admin');
        $client->loginUser($admin);
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $course = $this->createCourse('Certificate tags in a viewed page');

        $htmlDocument = (new CDocument())
            ->setFiletype('file')
            ->setTitle('tags.html')
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $documentRepo->create($htmlDocument);
        $documentRepo->addFileFromString(
            $htmlDocument,
            'tags.html',
            'text/html',
            '<html><body><p>Hello ((user_username))</p></body></html>',
            true
        );

        $client->request(
            'GET',
            '/r/document/files/'.$htmlDocument->getResourceNode()->getUuid()->toRfc4122().'/view?cid='.$course->getId()
        );

        $this->assertResponseIsSuccessful();
        $content = (string) $client->getInternalResponse()->getContent();
        self::assertStringContainsString('Hello '.$admin->getUsername(), $content);
        self::assertStringNotContainsString('((user_username))', $content);
    }

    public function testViewActionWithJwtAuthentication(): void
    {
        $client = static::createClient();
        $admin = $this->getUser('admin');
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $course = $this->createCourse('JWT view');

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('jwt view document')
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;

        $documentRepo->create($document);
        $documentRepo->addFileFromString($document, 'JWT view content', 'text/plain', 'jwt-view.txt', true);

        /** @var CDocument $document */
        $document = $documentRepo->find($document->getIid());
        $uuid = $document->getResourceNode()->getUuid()->toRfc4122();

        $jwtManager = self::getContainer()->get(JWTTokenManagerInterface::class);
        $jwt = $jwtManager->create($admin);

        $client->request(
            'GET',
            '/r/document/files/'.$uuid.'/view?cid='.$course->getId(),
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.$jwt]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'text/plain; charset=UTF-8');
    }

    public function testDownloadActionWithJwtAuthentication(): void
    {
        $client = static::createClient();
        $admin = $this->getUser('admin');
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $course = $this->createCourse('JWT download');

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('jwt download document')
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;

        $documentRepo->create($document);
        $documentRepo->addFileFromString(
            $document,
            'JWT download content',
            'text/plain',
            'jwt-download.txt',
            true
        );

        /** @var CDocument $document */
        $document = $documentRepo->find($document->getIid());
        $uuid = $document->getResourceNode()->getUuid()->toRfc4122();

        $jwtManager = self::getContainer()->get(JWTTokenManagerInterface::class);
        $jwt = $jwtManager->create($admin);

        $client->request(
            'GET',
            '/r/document/files/'.$uuid.'/download?cid='.$course->getId(),
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.$jwt]
        );

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'text/plain; charset=UTF-8');
        self::assertStringContainsString(
            'attachment;',
            (string) $client->getResponse()->headers->get('content-disposition')
        );
    }

    public function testLinkAction(): void
    {
        $client = static::createClient();
        $admin = $this->getUser('admin');
        $client->loginUser($admin);

        $course = $this->createCourse('Test');

        $lpRepo = self::getContainer()->get(CLpRepository::class);

        $lp = (new CLp())
            ->setTitle('lp')
            ->setParent($course)
            ->setCreator($admin)
            ->setLpType(CLp::LP_TYPE)
        ;
        $lpRepo->createLp($lp);

        $url = '/r/learnpath/lps/'.$lp->getResourceNode()->getId().'/link?cid='.$course->getId();
        $client->request('GET', $url);

        // The learning path runtime lives on a resource route now, and it signals
        // the student view in the URL because a lesson embeds other tools.
        $redirects = \sprintf(
            '/resources/lp/%d/%d/runtime?cid=%d&sid=0&origin=learnpath&isStudentView=true',
            $course->getResourceNode()->getId(),
            $lp->getIid(),
            $course->getId()
        );
        $this->assertResponseRedirects($redirects);

        $url = '/r/document/files/'.$lp->getResourceNode()->getId().'/link';
        $client->request('GET', $url);
        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * Files embedded in HTML content (course introduction, documents...) are requested without
     * cid/sid. A base-course file is shared with every session of the course, so a student
     * enrolled in the course only through a session must still be able to load it — while a
     * user with no enrolment in the course must not, the course being closed to visitors.
     */
    public function testViewBaseCourseFileWithoutContextForSessionOnlyStudent(): void
    {
        $client = static::createClient();
        $admin = $this->getUser('admin');
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $sessionRepo = self::getContainer()->get(SessionRepository::class);

        $course = $this->createCourse('Base course file in session');
        $course->setVisibility(Course::REGISTERED);
        $this->getEntityManager()->flush();

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle('embedded image')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $documentRepo->create($document);
        $documentRepo->addFile($document, $this->getUploadedFile());
        $url = '/r/document/files/'.$document->getResourceNode()->getUuid()->toRfc4122().'/view';

        $sessionStudent = $this->createUser('session_only_student');
        $session = $this->createSession('Session sharing the base course');
        $session->addCourse($course);
        $sessionRepo->update($session);
        $sessionRepo->addUserInCourse(Session::STUDENT, $sessionStudent, $course, $session);
        $sessionRepo->update($session);
        // The inverse collection of the user is not kept in sync in memory; the web request reads it from the database.
        $this->getEntityManager()->refresh($sessionStudent);

        $client->loginUser($sessionStudent);
        $client->request('GET', $url);
        $this->assertResponseIsSuccessful();

        $client->loginUser($this->createUser('not_enrolled_user'));
        $client->request('GET', $url);
        $this->assertResponseStatusCodeSame(403);
    }
}
