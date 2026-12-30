<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The human resources manager role is global: it must open a course (or a course in a session) only to the manager
 * assigned to it, never to every holder of the role.
 */
final class ApiHrmCourseScopeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setSession($httpSession);
        Container::setRequest($request);
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
        ChamiloSession::erase('_user');
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        self::getContainer()->get('security.token_storage')->setToken(null);
        parent::tearDown();
    }

    public function testTheRoleAloneGivesNoRightOnACourse(): void
    {
        $course = $this->createCourse('hrm_scope_none');
        $this->loginAsHrm($this->createUser('hrm_scope_outsider', '', '', 'ROLE_HR'));

        $this->assertFalse(api_is_hrm_of_course($course->getId(), 0));
    }

    public function testAnAssignedManagerKeepsTheCourse(): void
    {
        $course = $this->createCourse('hrm_scope_course');
        $other = $this->createCourse('hrm_scope_other');
        $hrm = $this->createUser('hrm_scope_assigned', '', '', 'ROLE_HR');
        $this->assignToCourse($hrm, $course);
        $this->loginAsHrm($hrm);

        $this->assertTrue(api_is_hrm_of_course($course->getId(), 0));
        $this->assertFalse(api_is_hrm_of_course($other->getId(), 0));
        $this->assertTrue(api_protect_course_script(false, false, '', $course->getId()));
    }

    public function testInASessionOnlyTheManagerOfTheSessionPasses(): void
    {
        $course = $this->createCourse('hrm_scope_session_course');
        $other = $this->createCourse('hrm_scope_session_other');
        $session = $this->createSession('hrm_scope_session');
        $session->addCourse($course);
        $sessionHrm = $this->createUser('hrm_scope_of_session', '', '', 'ROLE_HR');
        $courseHrm = $this->createUser('hrm_scope_of_course', '', '', 'ROLE_HR');
        $session->addUserInSession(Session::DRH, $sessionHrm);
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();
        $this->assignToCourse($courseHrm, $course);

        $this->loginAsHrm($sessionHrm);
        $this->assertTrue(api_is_hrm_of_course($course->getId(), $session->getId()));
        $this->assertFalse(api_is_hrm_of_course($other->getId(), $session->getId()));

        $this->loginAsHrm($courseHrm);
        $this->assertFalse(api_is_hrm_of_course($course->getId(), $session->getId()));
    }

    public function testAStudentIsNotAManager(): void
    {
        $course = $this->createCourse('hrm_scope_student');
        $student = $this->createUser('hrm_scope_learner');
        $this->assignToCourse($student, $course);
        $this->loginAsHrm($student);

        $this->assertFalse(api_is_hrm_of_course($course->getId(), 0));
    }

    private function assignToCourse(User $user, Course $course): void
    {
        $em = $this->getEntityManager();
        $em->persist(
            (new CourseRelUser())
                ->setUser($user)
                ->setCourse($course)
                ->setStatus(CourseRelUser::STUDENT)
                ->setRelationType(COURSE_RELATION_TYPE_RRHH)
        );
        $em->flush();
    }

    private function loginAsHrm(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        ChamiloSession::write('_user', ['id' => $user->getId(), 'user_id' => $user->getId()]);
    }
}
