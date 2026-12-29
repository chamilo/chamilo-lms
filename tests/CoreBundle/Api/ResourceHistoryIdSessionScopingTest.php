<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * ResourceHistoryController used to read the session only from the "sid" query parameter,
 * while CidReqListener (and so the ROLE_CURRENT_COURSE_SESSION_TEACHER role the controller
 * checks) also accepts the legacy "id_session" parameter. A request carrying id_session but
 * no sid was authorized for the session context, yet the controller queried with session=0,
 * handing a session coach (not a base-course teacher) the BASE course's resource history --
 * list, view and restore -- instead of their own session's.
 */
final class ResourceHistoryIdSessionScopingTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testIdSessionCannotReachTheBaseCourseHistoryList(): void
    {
        $ctx = $this->bootstrapScenario('list');

        $viaSid = $this->request($ctx['coach'], 'GET', '/api/resource-history?cid='.$ctx['course']->getId().'&sid='.$ctx['session']->getId());
        self::assertSame(200, $viaSid->getStatusCode());
        self::assertSame(0, $viaSid->toArray()['totalItems']);

        $viaIdSession = $this->request($ctx['coach'], 'GET', '/api/resource-history?cid='.$ctx['course']->getId().'&id_session='.$ctx['session']->getId());
        self::assertSame(200, $viaIdSession->getStatusCode());
        self::assertSame(0, $viaIdSession->toArray()['totalItems'], 'id_session must not leak the base course history.');
    }

    public function testIdSessionCannotReachTheBaseCourseVersionList(): void
    {
        $ctx = $this->bootstrapScenario('versions');

        $this->request($ctx['coach'], 'GET', '/api/resource-history/resource/'.$ctx['nodeId'].'?cid='.$ctx['course']->getId().'&id_session='.$ctx['session']->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testIdSessionCannotViewOrRestoreTheBaseCourseVersion(): void
    {
        $ctx = $this->bootstrapScenario('restore');
        $suffix = '&id_session='.$ctx['session']->getId();

        $this->request($ctx['coach'], 'GET', '/api/resource-history/'.$ctx['versionId'].'?cid='.$ctx['course']->getId().$suffix);
        self::assertResponseStatusCodeSame(404);

        $this->request(
            $ctx['coach'],
            'POST',
            '/api/resource-history/'.$ctx['versionId'].'/restore?cid='.$ctx['course']->getId().$suffix,
            ['json' => ['currentSha256' => str_repeat('0', 64)]],
        );
        self::assertResponseStatusCodeSame(404);
    }

    public function testIdSessionStillWorksForTheCoachsOwnSessionResource(): void
    {
        $ctx = $this->bootstrapScenario('ownsession', withSessionDocument: true);

        $context = '?cid='.$ctx['course']->getId().'&sid='.$ctx['session']->getId();
        $this->request($ctx['coach'], 'PUT', '/api/documents/'.$ctx['sessionDocument']->getIid().$context, ['json' => ['contentFile' => '<p>Session second</p>']]);
        self::assertResponseIsSuccessful();

        $viaIdSession = $this->request(
            $ctx['coach'],
            'GET',
            '/api/resource-history?cid='.$ctx['course']->getId().'&id_session='.$ctx['session']->getId()
        )->toArray();
        self::assertSame(1, $viaIdSession['totalItems']);
        self::assertSame($ctx['sessionDocument']->getResourceNode()->getId(), $viaIdSession['items'][0]['id']);
    }

    /**
     * @return array{course: Course, session: Session, teacher: User, coach: User, baseDocument: CDocument, sessionDocument: ?CDocument, nodeId: int, versionId: int, suffix: string}
     */
    private function bootstrapScenario(string $suffix, bool $withSessionDocument = false): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        /** @var SessionRepository $sessionRepo */
        $sessionRepo = self::getContainer()->get(SessionRepository::class);

        /** @var CDocumentRepository $documentRepo */
        $documentRepo = self::getContainer()->get(CDocumentRepository::class);

        $course = $this->createCourse('RHS course '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('rhs_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $coach = $this->createUser('rhs_coach_'.$suffix, '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        $session = $this->createSession('RHS session '.$suffix)->addCourse($course);
        $sessionRepo->update($session);
        $sessionRepo->addUserInCourse(Session::COURSE_COACH, $coach, $course, $session);

        $baseDocument = (new CDocument())
            ->setFiletype('file')
            ->setTitle('rhs-base-'.$suffix)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $documentRepo->create($baseDocument);
        $documentRepo->addFileFromString($baseDocument, $suffix.'.html', 'text/html', '<p>First</p>', true);

        $sessionDocument = null;
        if ($withSessionDocument) {
            $sessionDocument = (new CDocument())
                ->setFiletype('file')
                ->setTitle('rhs-session-'.$suffix)
                ->setTemplate(false)
                ->setReadonly(false)
                ->setParent($course)
                ->setCreator($coach)
                ->addCourseLink($course, $session, null, ResourceLink::VISIBILITY_PUBLISHED)
            ;
            $documentRepo->create($sessionDocument);
            $documentRepo->addFileFromString($sessionDocument, $suffix.'-session.html', 'text/html', '<p>Session first</p>', true);
        }

        // All repository-level creation is done: every HTTP call from here on can safely
        // follow another, but nothing below may create a new entity directly through a
        // repository again (a stale, already-request-rebooted container/EntityManager
        // would then treat the course/session/users above as unmanaged new entities).
        $context = '?cid='.$course->getId().'&sid=0';
        $this->request($teacher, 'PUT', '/api/documents/'.$baseDocument->getIid().$context, ['json' => ['contentFile' => '<p>Second</p>']]);
        self::assertResponseIsSuccessful();

        $nodeId = $baseDocument->getResourceNode()->getId();
        $versions = $this->request($teacher, 'GET', '/api/resource-history/resource/'.$nodeId.$context)->toArray();
        $versionId = $versions['items'][\count($versions['items']) - 1]['id'];

        return [
            'course' => $course,
            'session' => $session,
            'teacher' => $teacher,
            'coach' => $coach,
            'baseDocument' => $baseDocument,
            'sessionDocument' => $sessionDocument,
            'nodeId' => $nodeId,
            'versionId' => (int) $versionId,
            'suffix' => $suffix,
        ];
    }

    private function request(User $as, string $method, string $url, array $options = [])
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($as))->request($method, $url, $options);
    }
}
