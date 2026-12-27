<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use UserManager;

/**
 * legacy-admin-03: myStudents.php used to grant ANY student boss, HRM user or session admin access to ANY
 * student's tracking page ($hasWideTrackingScope included api_is_student_boss()/api_is_drh()/api_is_session_admin()
 * unconditionally, with no check that the requested ?student=N id was actually one of their followed/managed
 * learners), and the one ownership check that did exist (the HRM "followed user" check) ran AFTER the whole
 * action switch -- so export_to_pdf and the GET-only add_work_time/remove_work_time actions executed before any
 * ownership check at all.
 *
 * The fix: the page-access gate now requires, for every non-global-admin role, an actual relationship to the
 * requested student -- UserManager::isTeacherOfStudent()/Tracking::is_allowed_to_coach_student() (unchanged),
 * a boss relation via UserManager::getStudentBossList() (student boss), a follow relation via
 * UserManager::is_user_followed_by_drh() (HRM), or a managed-session/student-session overlap via
 * SessionManager::getSessionsForAdmin() intersected with session_rel_user/session_rel_course_rel_user (session
 * admin) -- and runs before the action switch. add_work_time/remove_work_time also now require a
 * Security::check_token('get') matching the token the page's own "Add/Remove time" links carry.
 *
 * This test exercises the exact functions/expressions the page's gate composes, with real relationship data,
 * rather than executing the whole procedural page (impractical: it renders a full HTML report). A separate
 * source-pinning test below confirms the gate is actually wired before the switch and that the CSRF check was
 * added to both actions.
 */
final class MyStudentsTrackingAccessTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
        ChamiloSession::erase('_user');
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        self::getContainer()->get('security.token_storage')->setToken(null);
        parent::tearDown();
    }

    private function loginAs(User $user): User
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        self::getContainer()->get('security.token_storage')->setToken($token);
        ChamiloSession::write('_user', ['id' => $user->getId()]);

        return $user;
    }

    /**
     * A student boss with zero assigned learners must not be treated as managing an arbitrary student: this is
     * what $hasWideTrackingScope's unconditional api_is_student_boss() used to allow.
     */
    public function testStudentBossWithNoAssignedLearnersIsDenied(): void
    {
        $boss = $this->createUser('ms03_boss_none', '', '', 'ROLE_STUDENT_BOSS');
        $student = $this->createUser('ms03_student_a');

        $bossIds = array_column(UserManager::getStudentBossList($student->getId()), 'boss_id');

        self::assertNotContains($boss->getId(), $bossIds);
    }

    /**
     * Positive path: a student boss who actually manages the learner must still be allowed.
     */
    public function testStudentBossWhoManagesTheLearnerIsAllowed(): void
    {
        $boss = $this->createUser('ms03_boss_owns');
        $student = $this->createUser('ms03_student_b');
        $em = $this->getEntityManager();
        $em->persist(
            (new UserRelUser())
                ->setUser($student)
                ->setFriend($boss)
                ->setRelationType(UserRelUser::USER_RELATION_TYPE_BOSS)
        );
        $em->flush();

        $bossIds = array_column(UserManager::getStudentBossList($student->getId()), 'boss_id');

        self::assertContains($boss->getId(), $bossIds);
    }

    /**
     * An HRM user who does not follow the target student must be denied -- this closes the ordering bug where
     * the only HRM ownership check in the page ran after the action switch.
     */
    public function testHrmNotFollowingTheTargetIsDenied(): void
    {
        $hrm = $this->createUser('ms03_hrm_none', '', '', 'ROLE_HR');
        $student = $this->createUser('ms03_student_c');

        self::assertFalse(UserManager::is_user_followed_by_drh((int) $student->getId(), (int) $hrm->getId()));
    }

    public function testHrmFollowingTheTargetIsAllowed(): void
    {
        $hrm = $this->createUser('ms03_hrm_follows', '', '', 'ROLE_HR');
        $student = $this->createUser('ms03_student_d');
        $em = $this->getEntityManager();
        $em->persist(
            (new UserRelUser())
                ->setUser($student)
                ->setFriend($hrm)
                ->setRelationType(UserRelUser::USER_RELATION_TYPE_RRHH)
        );
        $em->flush();

        self::assertTrue(UserManager::is_user_followed_by_drh((int) $student->getId(), (int) $hrm->getId()));
    }

    /**
     * A session admin managing session A must not reach a student only enrolled in an unrelated session B --
     * same intersection myStudents.php now computes between the admin's managed sessions and the student's own.
     */
    public function testSessionAdminWithNoManagedSessionOverlapIsDenied(): void
    {
        $sessionAdmin = $this->createUser('ms03_sa_none', '', '', 'ROLE_SESSION_MANAGER');
        $managedSession = $this->createSession('ms03 managed session a');
        $managedSession->addSessionAdmin($sessionAdmin);
        $this->getEntityManager()->persist($managedSession);

        $otherSession = $this->createSession('ms03 other session b');
        $course = $this->createCourse('ms03 course b');
        $otherSession->addCourse($course);
        $otherSession->addUserInSession(SessionEntity::STUDENT, $student = $this->createUser('ms03_student_e'));
        $otherSession->addUserInCourse(SessionEntity::STUDENT, $student, $course);
        $this->getEntityManager()->persist($otherSession);
        $this->getEntityManager()->flush();

        $this->loginAs($sessionAdmin);
        $managedSessionIds = array_column(SessionManager::getSessionsForAdmin($sessionAdmin->getId()), 'id');
        $studentSessionIds = $this->getStudentSessionIds((int) $student->getId());

        self::assertSame([], array_intersect($managedSessionIds, $studentSessionIds));
    }

    public function testSessionAdminManagingTheStudentsSessionIsAllowed(): void
    {
        $sessionAdmin = $this->createUser('ms03_sa_owns', '', '', 'ROLE_SESSION_MANAGER');
        $session = $this->createSession('ms03 managed session c');
        $session->addSessionAdmin($sessionAdmin);
        $course = $this->createCourse('ms03 course c');
        $session->addCourse($course);
        $session->addUserInSession(SessionEntity::STUDENT, $student = $this->createUser('ms03_student_f'));
        $session->addUserInCourse(SessionEntity::STUDENT, $student, $course);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();

        $this->loginAs($sessionAdmin);
        $managedSessionIds = array_column(SessionManager::getSessionsForAdmin($sessionAdmin->getId()), 'id');
        $studentSessionIds = $this->getStudentSessionIds((int) $student->getId());

        self::assertNotEmpty(array_intersect($managedSessionIds, $studentSessionIds));
    }

    /**
     * Pins, by source, that the per-student ownership gate runs before the action switch (closing the ordering
     * bug) and that add_work_time/remove_work_time now require the page's own CSRF token.
     */
    public function testAccessGateRunsBeforeTheActionSwitchAndWorkingTimeActionsCheckTheToken(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/my_space/myStudents.php');
        self::assertNotSame('', $source, 'myStudents.php is missing');

        self::assertStringContainsString(
            'UserManager::getStudentBossList($studentId)',
            $source,
            'a student boss must be checked against their actual followed learners'
        );
        self::assertStringContainsString(
            'UserManager::is_user_followed_by_drh($studentId, $actorId)',
            $source,
            'an HRM must be checked against their actual followed learners'
        );
        self::assertStringContainsString(
            'array_intersect($managedSessionIds, $studentSessionIds)',
            $source,
            'a session admin must be checked against a real managed-session/student-session overlap'
        );
        self::assertStringContainsString(
            'if (empty($studentId) || (!$isGlobalAdmin && !$tracksThisStudent)) {',
            $source
        );
        self::assertStringContainsString("if (!\$canEditWorkingTime || !Security::check_token('get')) {", $source);

        $gatePos = strpos($source, 'if (empty($studentId) || (!$isGlobalAdmin && !$tracksThisStudent)) {');
        $switchPos = strpos($source, 'switch ($action) {');
        $addWorkTimePos = strpos($source, "case 'add_work_time':");
        $tokenCheckCount = substr_count($source, "if (!\$canEditWorkingTime || !Security::check_token('get')) {");

        self::assertIsInt($gatePos);
        self::assertIsInt($switchPos);
        self::assertIsInt($addWorkTimePos);
        self::assertGreaterThan($gatePos, $switchPos, 'the ownership gate must run before the action switch');
        self::assertGreaterThan($switchPos, $addWorkTimePos);
        self::assertSame(2, $tokenCheckCount, 'both add_work_time and remove_work_time must check the token');
    }

    /**
     * Same query as myStudents.php.
     */
    private function getStudentSessionIds(int $studentId): array
    {
        return array_column(
            $this->getEntityManager()->getConnection()->fetchAllAssociative(
                'SELECT session_id FROM session_rel_user WHERE user_id = :id
                 UNION SELECT session_id FROM session_rel_course_rel_user WHERE user_id = :id',
                ['id' => $studentId]
            ),
            'session_id'
        );
    }

}
