<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * Integrations that assign coaches through the API (POST /api/session_rel_users, then
 * POST /api/session_rel_course_rel_users) must also be able to take them off again, without leaving a
 * course coaching behind that no session relation goes with. Learners, HR managers and session
 * administrators are not removed this way: their relation carries more than one row.
 */
final class SessionRelUserDeleteApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAdminRemovesAGeneralCoachFromASession(): void
    {
        $coach = $this->createUser('srud_general', '', '', 'ROLE_TEACHER');
        $session = $this->createSession('SRUD general session');
        $session->addGeneralCoach($coach);
        $this->sessionRepository()->update($session);

        $this->deleteAsAdmin($this->findRelation($session, $coach, Session::GENERAL_COACH));

        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->findRelation($session, $coach, Session::GENERAL_COACH));
    }

    /**
     * The course coaching of this session goes with the session relation; the same user's coaching in
     * another session is left alone.
     */
    public function testRemovingACourseCoachAlsoRemovesTheCoursesTheyCoachInThatSession(): void
    {
        $coach = $this->createUser('srud_course', '', '', 'ROLE_TEACHER');
        $course = $this->createCourse('SRUD course');
        $session = $this->createSessionWithCourseCoach('SRUD course session', $course, $coach);
        $otherSession = $this->createSessionWithCourseCoach('SRUD other session', $course, $coach);

        $this->deleteAsAdmin($this->findRelation($session, $coach, Session::COURSE_COACH));

        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->findRelation($session, $coach, Session::COURSE_COACH));
        $this->assertSame(0, $this->countCourseCoaching($session, $coach));
        $this->assertNotNull($this->findRelation($otherSession, $coach, Session::COURSE_COACH));
        $this->assertSame(1, $this->countCourseCoaching($otherSession, $coach));
    }

    public function testALearnerSubscriptionIsNotRemovedThisWay(): void
    {
        $learner = $this->createUser('srud_learner');
        $session = $this->createSession('SRUD learner session');
        $session->addUserInSession(Session::STUDENT, $learner);
        $this->sessionRepository()->update($session);

        $this->deleteAsAdmin($this->findRelation($session, $learner, Session::STUDENT));

        $this->assertResponseStatusCodeSame(422);
        $this->assertNotNull($this->findRelation($session, $learner, Session::STUDENT));
    }

    public function testACoachCannotRemoveThemselves(): void
    {
        $coach = $this->createUser('srud_self', '', '', 'ROLE_TEACHER');
        $session = $this->createSession('SRUD self session');
        $session->addGeneralCoach($coach);
        $this->sessionRepository()->update($session);
        $relation = $this->findRelation($session, $coach, Session::GENERAL_COACH);

        $this->createClientWithCredentials($this->getUserTokenFromUser($coach))
            ->request('DELETE', '/api/session_rel_users/'.$relation->getId())
        ;

        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->findRelation($session, $coach, Session::GENERAL_COACH));
    }

    /**
     * In a multi-URL installation an administrator of one portal does not take the coaches off the
     * sessions of another.
     */
    public function testASessionOfAnotherAccessUrlIsNotFound(): void
    {
        $otherUrl = (new AccessUrl())
            ->setUrl('https://srud-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($otherUrl);

        $coach = $this->createUser('srud_elsewhere', '', '', 'ROLE_TEACHER');
        $session = (new Session())
            ->setTitle('SRUD session elsewhere')
            ->addAccessUrl($otherUrl)
            ->addGeneralCoach($coach)
        ;
        $this->sessionRepository()->update($session);

        $this->deleteAsAdmin($this->findRelation($session, $coach, Session::GENERAL_COACH));

        $this->assertResponseStatusCodeSame(404);
        $this->assertNotNull($this->findRelation($session, $coach, Session::GENERAL_COACH));
    }

    private function createSessionWithCourseCoach(string $title, Course $course, User $coach): Session
    {
        $session = $this->createSession($title);
        $session->addCourse($course);
        $this->sessionRepository()->update($session);
        $this->sessionRepository()->addUserInCourse(Session::COURSE_COACH, $coach, $course, $session);
        $this->sessionRepository()->update($session);

        return $session;
    }

    private function deleteAsAdmin(SessionRelUser $relation): void
    {
        $admin = $this->createUser('srud_admin', '', '', 'ROLE_ADMIN');

        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))
            ->request('DELETE', '/api/session_rel_users/'.$relation->getId())
        ;
    }

    private function findRelation(Session $session, User $user, int $relationType): ?SessionRelUser
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(SessionRelUser::class)->findOneBy([
            'session' => $session->getId(),
            'user' => $user->getId(),
            'relationType' => $relationType,
        ]);
    }

    private function countCourseCoaching(Session $session, User $user): int
    {
        return \count($this->getEntityManager()->getRepository(SessionRelCourseRelUser::class)->findBy([
            'session' => $session->getId(),
            'user' => $user->getId(),
            'status' => Session::COURSE_COACH,
        ]));
    }

    private function sessionRepository(): SessionRepository
    {
        return self::getContainer()->get(SessionRepository::class);
    }
}
