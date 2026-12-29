<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session as CourseSession;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class WorkGroupAccessTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__.'/../../../public/main/work/work.lib.php';
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/work/work.php');
        $request->setSession($session);
        Container::setRequest($request);
        // The user of a previous test must not decide this one.
        $container->get('security.token_storage')->setToken(null);
    }

    /**
     * The gid of a request is chosen by the user, so the group of an assignment comes from its own link.
     */
    public function testTheAssignmentOfAPrivateGroupIsOpenToItsMembersAndTutorsOnly(): void
    {
        $em = Container::getEntityManager();
        $course = $this->createCourse('wa_group_course');
        $member = $this->createUser('wa_member');
        $tutor = $this->createUser('wa_tutor');
        $outsider = $this->createUser('wa_outsider');
        $courseId = (int) $course->getId();
        $group = (new CGroup())
            ->setTitle('wa_group')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->setMaxStudent(10)
            ->setWorkState(CGroup::TOOL_PRIVATE)
            ->addCourseLink($course)
        ;
        $em->persist($group);
        $em->persist((new CGroupRelUser())->setStatus(1)->setUser($member)->setGroup($group)->setRole('')->setCId($courseId));
        $em->persist((new CGroupRelTutor())->setUser($tutor)->setGroup($group)->setCId($courseId));

        $workIds = [];
        foreach ([$group, null] as $linkGroup) {
            $work = (new CStudentPublication())
                ->setTitle('wa_group_work')
                ->setFiletype('folder')
                ->setUser($this->getUser('admin'))
                ->setParent($course)
                ->setCreator($this->getUser('admin'))
                ->addCourseLink($course, null, $linkGroup)
            ;
            $em->persist($work);
            $em->flush();
            $workIds[] = (int) $work->getIid();
        }
        [$ofGroup, $ofCourse] = $workIds;
        ChamiloSession::write('_real_cid', $courseId);

        $this->assertTrue(workGroupIsOpenToUser($ofGroup, $courseId, 0, (int) $member->getId()));
        $this->assertTrue(workGroupIsOpenToUser($ofGroup, $courseId, 0, (int) $tutor->getId()));
        $this->assertFalse(workGroupIsOpenToUser($ofGroup, $courseId, 0, (int) $outsider->getId()));
        $this->assertTrue(workGroupIsOpenToUser($ofCourse, $courseId, 0, (int) $outsider->getId()));

        $coach = $this->createUser('wa_coach', '', '', 'ROLE_TEACHER');
        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        $courseSession = $this->createSession('wa_group_session')->addCourse($course);
        $sessionRepo->update($courseSession);
        $sessionRepo->addUserInCourse(CourseSession::COURSE_COACH, $coach, $course, $courseSession);
        $sessionRepo->update($courseSession);
        $this->assertTrue(workGroupIsOpenToUser($ofGroup, $courseId, (int) $courseSession->getId(), (int) $coach->getId()));
        $this->assertFalse(workGroupIsOpenToUser($ofGroup, $courseId, 0, (int) $coach->getId()));

        $group->setWorkState(CGroup::TOOL_PUBLIC);
        $em->flush();
        $this->assertTrue(workGroupIsOpenToUser($ofGroup, $courseId, 0, (int) $outsider->getId()));
    }

    public function testAnAssignmentIsNotOpenThroughAnotherCourse(): void
    {
        $em = Container::getEntityManager();
        $course = $this->createCourse('wa_own_course');
        $otherCourse = $this->createCourse('wa_other_course');
        $learner = $this->createUser('wa_learner');
        $work = (new CStudentPublication())
            ->setTitle('wa_course_work')
            ->setFiletype('folder')
            ->setUser($this->getUser('admin'))
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course)
        ;
        $em->persist($work);
        $em->flush();

        $this->assertTrue(workGroupIsOpenToUser((int) $work->getIid(), (int) $course->getId(), 0, (int) $learner->getId()));
        $this->assertFalse(workGroupIsOpenToUser((int) $work->getIid(), (int) $otherCourse->getId(), 0, (int) $learner->getId()));
    }

    /**
     * A HR manager reads the assignments of the courses they follow, whatever group they belong to.
     */
    public function testTheAssignmentOfAPrivateGroupIsOpenToTheHrManagerOfTheCourseOnly(): void
    {
        $em = Container::getEntityManager();
        [$course, $workId] = $this->createPrivateGroupWork('wa_drh_course');
        $courseId = (int) $course->getId();
        $follower = $this->createUser('wa_drh', '', '', 'ROLE_HR');
        $stranger = $this->createUser('wa_other_drh', '', '', 'ROLE_HR');
        $em->persist(
            (new CourseRelUser())
                ->setCourse($course)
                ->setUser($follower)
                ->setStatus(CourseRelUser::STUDENT)
                ->setRelationType(COURSE_RELATION_TYPE_RRHH)
        );
        $em->flush();

        $this->logInAs($follower);
        $this->assertTrue(workGroupIsOpenToUser($workId, $courseId, 0, (int) $follower->getId()));

        $this->logInAs($stranger);
        $this->assertFalse(workGroupIsOpenToUser($workId, $courseId, 0, (int) $stranger->getId()));
    }

    /**
     * Whoever left the group keeps reading their own submission, but not the assignment.
     */
    public function testAFormerMemberKeepsOnlyTheirOwnSubmission(): void
    {
        [$course, $workId] = $this->createPrivateGroupWork('wa_former_course');
        $courseId = (int) $course->getId();
        $former = $this->createUser('wa_former', '', '', 'ROLE_STUDENT');
        $this->logInAs($former);

        $this->assertFalse(workGroupIsOpenToUser($workId, $courseId, 0, (int) $former->getId()));
        $this->assertTrue(protectWork(api_get_course_info_by_id($courseId), $workId, true));
    }

    /**
     * The folder can be shared by several sessions, but a submission is only of the session where it was sent.
     */
    public function testASubmissionIsOnlyOfTheSessionWhereItWasSent(): void
    {
        $em = Container::getEntityManager();
        $course = $this->createCourse('wa_session_course');
        $courseId = (int) $course->getId();
        $session = $this->createSession('wa_session_a');
        $otherSession = $this->createSession('wa_session_b');
        $inSession = $this->createWork($course, null, $session);
        $inBaseCourse = $this->createWork($course);
        $em->flush();

        $this->assertTrue(workIsInCourseSession((int) $inSession->getIid(), $courseId, (int) $session->getId()));
        $this->assertFalse(workIsInCourseSession((int) $inSession->getIid(), $courseId, (int) $otherSession->getId()));
        $this->assertFalse(workIsInCourseSession((int) $inSession->getIid(), $courseId, 0));
        $this->assertTrue(workIsInCourseSession((int) $inBaseCourse->getIid(), $courseId, 0));
        $this->assertFalse(workIsInCourseSession((int) $inBaseCourse->getIid(), $courseId, (int) $session->getId()));
    }

    /**
     * @return array{Course, int, CGroup}
     */
    private function createPrivateGroupWork(string $courseTitle): array
    {
        $em = Container::getEntityManager();
        $course = $this->createCourse($courseTitle);
        $group = (new CGroup())
            ->setTitle($courseTitle.'_group')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->setMaxStudent(10)
            ->setWorkState(CGroup::TOOL_PRIVATE)
            ->addCourseLink($course)
        ;
        $em->persist($group);
        $work = $this->createWork($course, $group);
        $em->flush();
        ChamiloSession::write('_real_cid', (int) $course->getId());

        return [$course, (int) $work->getIid(), $group];
    }

    private function createWork(Course $course, ?CGroup $group = null, ?SessionEntity $session = null): CStudentPublication
    {
        $work = (new CStudentPublication())
            ->setTitle('wa_group_work')
            ->setFiletype('folder')
            ->setUser($this->getUser('admin'))
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course, $session, $group)
        ;
        Container::getEntityManager()->persist($work);

        return $work;
    }

    private function logInAs(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
        ChamiloSession::write('_uid', (int) $user->getId());
        ChamiloSession::write('_user', api_get_user_info((int) $user->getId()));
    }
}
