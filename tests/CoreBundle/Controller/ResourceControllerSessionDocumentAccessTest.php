<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use ZipArchive;

/**
 * A document created inside a session belongs to that session only. Being a learner of the base
 * course, or of another session of the same course, must not give access to it.
 */
class ResourceControllerSessionDocumentAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string BASE_FILE = 'base-course-notes.txt';
    private const string SESSION_FILE = 'session-only-notes.txt';

    public function testBaseCourseLearnerCannotDownloadASessionDocument(): void
    {
        $client = static::createClient();
        $ctx = $this->createCourseWithSessionDocument();

        $client->loginUser($ctx['baseStudent']);
        $client->request('GET', $this->fileUrl($ctx['sessionDocument'], $ctx['course'], 0));

        $this->assertResponseStatusCodeSame(403, 'A session document must not be downloaded from the base course.');
    }

    public function testLearnerOfAnotherSessionCannotDownloadASessionDocument(): void
    {
        $client = static::createClient();
        $ctx = $this->createCourseWithSessionDocument();

        $client->loginUser($ctx['otherSessionStudent']);
        $client->request('GET', $this->fileUrl($ctx['sessionDocument'], $ctx['course'], (int) $ctx['otherSession']->getId()));

        $this->assertResponseStatusCodeSame(403, 'A session document must not be downloaded from another session.');
    }

    public function testSessionLearnerDownloadsTheSessionDocument(): void
    {
        $client = static::createClient();
        $ctx = $this->createCourseWithSessionDocument();

        $client->loginUser($ctx['sessionStudent']);
        $client->request('GET', $this->fileUrl($ctx['sessionDocument'], $ctx['course'], (int) $ctx['session']->getId()));
        $this->assertResponseIsSuccessful();

        // File URLs are generated without a course context: the file's own link gives it.
        $client->request('GET', $this->fileUrl($ctx['sessionDocument']));
        $this->assertResponseIsSuccessful();
    }

    public function testBaseCourseZipLeavesOutTheSessionDocument(): void
    {
        $client = static::createClient();
        $ctx = $this->createCourseWithSessionDocument();

        $client->loginUser($ctx['baseStudent']);
        $client->request(
            'GET',
            '/r/document/files/'.$ctx['course']->getResourceNode()->getUuid()->toRfc4122()
                .'/download?cid='.$ctx['course']->getId().'&sid=0'
        );

        $this->assertResponseIsSuccessful();
        $names = $this->zipEntryNames($client);
        $this->assertContains(self::BASE_FILE, $names);
        $this->assertNotContains(self::SESSION_FILE, $names, 'The base course ZIP must not include a session document.');
    }

    /**
     * @return array{course: Course, session: Session, otherSession: Session, sessionDocument: CDocument, baseStudent: User, sessionStudent: User, otherSessionStudent: User}
     */
    private function createCourseWithSessionDocument(): array
    {
        $admin = $this->getUser('admin');
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $sessionRepo = self::getContainer()->get(SessionRepository::class);

        $course = $this->createCourse('Session document access');
        $course->setVisibility(Course::REGISTERED);
        $baseStudent = $this->createUser('session_doc_base_student');
        $course->addUserAsStudent($baseStudent);
        $courseRepo->update($course);
        $this->getEntityManager()->refresh($baseStudent);

        $session = $this->createSession('Session document access S1');
        $session->addCourse($course);
        $sessionRepo->update($session);
        $sessionStudent = $this->createUser('session_doc_s1_student');
        $sessionRepo->addUserInCourse(Session::STUDENT, $sessionStudent, $course, $session);
        $sessionRepo->update($session);

        $otherSession = $this->createSession('Session document access S2');
        $otherSession->addCourse($course);
        $sessionRepo->update($otherSession);
        $otherSessionStudent = $this->createUser('session_doc_s2_student');
        $sessionRepo->addUserInCourse(Session::STUDENT, $otherSessionStudent, $course, $otherSession);
        $sessionRepo->update($otherSession);

        $this->createDocument($course, null, $admin, self::BASE_FILE);
        $sessionDocument = $this->createDocument($course, $session, $admin, self::SESSION_FILE);

        return [
            'course' => $course,
            'session' => $session,
            'otherSession' => $otherSession,
            'sessionDocument' => $sessionDocument,
            'baseStudent' => $baseStudent,
            'sessionStudent' => $sessionStudent,
            'otherSessionStudent' => $otherSessionStudent,
        ];
    }

    private function createDocument(Course $course, ?Session $session, User $creator, string $fileName): CDocument
    {
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle($fileName)
            ->setParent($course)
            ->setCreator($creator)
            ->addCourseLink($course, $session, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $documentRepo->create($document);
        $documentRepo->addFileFromString($document, $fileName, 'text/plain', 'content of '.$fileName, true);

        return $document;
    }

    private function fileUrl(CDocument $document, ?Course $course = null, int $sessionId = 0): string
    {
        $url = '/r/document/files/'.$document->getResourceNode()->getUuid()->toRfc4122().'/download';

        return null === $course ? $url : $url.'?cid='.$course->getId().'&sid='.$sessionId;
    }

    /**
     * @return string[]
     */
    private function zipEntryNames(KernelBrowser $client): array
    {
        $path = tempnam(sys_get_temp_dir(), 'session_zip_');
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
