<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session as CourseSession;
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
}
