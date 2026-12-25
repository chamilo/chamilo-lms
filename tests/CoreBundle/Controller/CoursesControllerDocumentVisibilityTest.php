<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /courses/{code}/document/{path} must answer a document the visitor may not view
 * exactly like a missing one (403, no Location header): the 302 would otherwise reveal
 * that a hidden file exists and hand out its UUID.
 */
class CoursesControllerDocumentVisibilityTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testAnonymousIsRedirectedToPublishedDocument(): void
    {
        $client = static::createClient();
        [$course, $document] = $this->createDocument('pubanon', ResourceLink::VISIBILITY_PUBLISHED);

        $client->request('GET', $this->url($course, 'pubanon'));

        $this->assertResponseRedirects($this->viewUrl($document));
    }

    public function testAnonymousGetsNoLocationForDraftDocument(): void
    {
        $client = static::createClient();
        [$course, $document] = $this->createDocument('draftanon', ResourceLink::VISIBILITY_DRAFT);

        $client->request('GET', $this->url($course, 'draftanon'));

        $this->assertDenied($client, $document);
    }

    public function testDraftDocumentAnswersLikeAMissingOne(): void
    {
        $client = static::createClient();
        [$course] = $this->createDocument('draftmissing', ResourceLink::VISIBILITY_DRAFT);

        $client->request('GET', $this->url($course, 'draftmissing'));
        $draft = $client->getResponse();
        $draftAnswer = [$draft->getStatusCode(), $draft->headers->get('Location')];
        $client->request('GET', $this->url($course, 'does-not-exist'));
        $missing = $client->getResponse();

        $this->assertSame([$missing->getStatusCode(), $missing->headers->get('Location')], $draftAnswer);
    }

    public function testAnonymousGetsNoLocationForPendingDocument(): void
    {
        $client = static::createClient();
        [$course, $document] = $this->createDocument('pendinganon', ResourceLink::VISIBILITY_PENDING);

        $client->request('GET', $this->url($course, 'pendinganon'));

        $this->assertDenied($client, $document);
    }

    public function testStudentIsRedirectedToPublishedDocument(): void
    {
        $client = static::createClient();
        [$course, $document] = $this->createDocument('pubstudent', ResourceLink::VISIBILITY_PUBLISHED);
        $client->loginUser($this->subscribeStudent($course, 'doc_vis_student_a'));

        $client->request('GET', $this->url($course, 'pubstudent'));

        $this->assertResponseRedirects($this->viewUrl($document));
    }

    public function testStudentGetsNoLocationForDraftDocument(): void
    {
        $client = static::createClient();
        [$course, $document] = $this->createDocument('draftstudent', ResourceLink::VISIBILITY_DRAFT);
        $client->loginUser($this->subscribeStudent($course, 'doc_vis_student_b'));

        $client->request('GET', $this->url($course, 'draftstudent'));

        $this->assertDenied($client, $document);
    }

    public function testTeacherIsRedirectedToDraftDocument(): void
    {
        $client = static::createClient();
        [$course, $document] = $this->createDocument('draftteacher', ResourceLink::VISIBILITY_DRAFT);
        $teacher = $this->createUser('doc_vis_teacher');
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $client->loginUser($teacher);

        $client->request('GET', $this->url($course, 'draftteacher'));

        $this->assertResponseRedirects($this->viewUrl($document));
    }

    public function testAdminIsRedirectedToDraftDocument(): void
    {
        $client = static::createClient();
        [$course, $document] = $this->createDocument('draftadmin', ResourceLink::VISIBILITY_DRAFT);
        $client->loginUser($this->getUser('admin'));

        $client->request('GET', $this->url($course, 'draftadmin'));

        $this->assertResponseRedirects($this->viewUrl($document));
    }

    public function testSoftDeletedDocumentIsDenied(): void
    {
        $client = static::createClient();
        [$course, $document] = $this->createDocument('softdeleted', ResourceLink::VISIBILITY_PUBLISHED);
        $em = $this->getEntityManager();
        foreach ($document->getResourceNode()->getResourceLinks() as $link) {
            $link->setDeletedAt(new DateTime('-1 day'));
        }
        $em->flush();
        $em->clear();

        $client->request('GET', $this->url($course, 'softdeleted'));

        $this->assertDenied($client, $document);
    }

    public function testSessionOnlyDocumentIsDenied(): void
    {
        $client = static::createClient();
        $session = $this->createSession('doc vis session');
        [$course, $document] = $this->createDocument('sessiononly', ResourceLink::VISIBILITY_PUBLISHED, $session);

        $client->request('GET', $this->url($course, 'sessiononly'));

        $this->assertDenied($client, $document);
    }

    public function testFollowingTheRedirectOfADraftDocumentIsDeniedForVisitors(): void
    {
        $client = static::createClient();
        [$course, $document] = $this->createDocument('draftfollow', ResourceLink::VISIBILITY_DRAFT);

        $client->request('GET', $this->viewUrl($document));

        $this->assertContains($client->getResponse()->getStatusCode(), [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN]);

        $client->loginUser($this->subscribeStudent($course, 'doc_vis_student_c'));
        $client->request('GET', $this->viewUrl($document));

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * Denied means what a missing document gets: a 403 for a logged-in user, the login
     * redirect for a visitor (the security entry point), and never a redirect to the file.
     */
    private function assertDenied(KernelBrowser $client, CDocument $document): void
    {
        $response = $client->getResponse();
        $location = (string) $response->headers->get('Location');
        $this->assertStringNotContainsString('/r/document/', $location, 'The file route must not be disclosed.');
        // The debug error page of the tests lists the logged queries. MySQL/MariaDB store the UUID in binary; the other
        // database platforms store it as text, so there it shows in the query that created the document.
        $isMySql = $this->getEntityManager()->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $this->assertStringNotContainsString(
            $document->getResourceNode()->getUuid()->toRfc4122(),
            $isMySql ? $location.$response->getContent() : $location
        );
        $this->assertTrue(
            Response::HTTP_FORBIDDEN === $response->getStatusCode() || '/login' === $location,
            'Expected 403 or the login redirect, got '.$response->getStatusCode().' '.$location
        );
    }

    /**
     * The creator is the admin, so neither the creator shortcut nor a role is what lets the other users in.
     *
     * @return array{0: Course, 1: CDocument}
     */
    private function createDocument(string $title, int $visibility, ?Session $session = null): array
    {
        $course = $this->createCourse('DocVis '.$title);
        $course->setVisibility(Course::OPEN_WORLD);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $documentRepo = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle($title)
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course, $session, null, $visibility)
        ;
        $documentRepo->create($document);
        $documentRepo->addFileFromPath($document, 'logo.png', $this->getUploadedFile()->getRealPath(), true);

        /** @var CDocument $document */
        $document = $documentRepo->find($document->getIid());

        return [$course, $document];
    }

    private function subscribeStudent(Course $course, string $username): User
    {
        $student = $this->createUser($username);
        $course->addUserAsStudent($student);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return $student;
    }

    private function url(Course $course, string $path): string
    {
        return '/courses/'.$course->getCode().'/document/'.$path;
    }

    private function viewUrl(CDocument $document): string
    {
        return '/r/document/file/'.$document->getResourceNode()->getUuid()->toRfc4122().'/view';
    }
}
