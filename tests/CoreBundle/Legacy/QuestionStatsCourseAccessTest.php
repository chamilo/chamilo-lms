<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\ORM\EntityManagerInterface;
use MySpace;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The question statistics take the course ids from the request, so being a teacher somewhere on the
 * platform is not enough: the user must work in the course that they ask for.
 */
final class QuestionStatsCourseAccessTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        $this->em = self::getContainer()->get('doctrine')->getManager();
        Database::setManager($this->em);
        if (!class_exists(MySpace::class)) {
            require_once __DIR__.'/../../../public/main/inc/lib/myspace.lib.php';
        }
    }

    public function testOnlyTheTeachersAndTutorsOfTheCourseManageIt(): void
    {
        $course = $this->createCourse('QS '.uniqid());
        $otherCourse = $this->createCourse('QS other '.uniqid());
        $teacher = $this->createTeacher('teacher');
        $otherTeacher = $this->createTeacher('other');
        $learner = $this->createTeacher('learner');
        $tutor = $this->createTeacher('tutor');

        $course->addUserAsTeacher($teacher);
        $otherCourse->addUserAsTeacher($otherTeacher);
        $course->addUserAsStudent($learner);
        $course->addUserAsStudent($tutor);
        $course->getUsers()
            ->filter(static fn (CourseRelUser $rel): bool => $rel->getUser() === $tutor)
            ->first()
            ->setTutor(true)
        ;
        $this->em->flush();

        self::assertTrue($this->isManaged($course, $teacher));
        self::assertTrue($this->isManaged($course, $tutor));
        self::assertFalse($this->isManaged($course, $otherTeacher));
        self::assertFalse($this->isManaged($course, $learner), 'A teacher who only follows the course as a learner.');
    }

    public function testAFollowUpOfTheCourseDoesNotHideTheTeacherSubscription(): void
    {
        $course = $this->createCourse('QS follow-up '.uniqid());
        $user = $this->createTeacher('followup');
        foreach ([[1, 4], [0, CourseRelUser::TEACHER]] as [$relationType, $status]) {
            $this->em->persist(
                (new CourseRelUser())->setCourse($course)->setUser($user)->setRelationType($relationType)->setStatus($status)
            );
            $this->em->flush();
        }

        self::assertTrue($this->isManaged($course, $user));
    }

    public function testTheCoachesOfASessionManageOnlyTheCoursesTheyCoach(): void
    {
        $course = $this->createCourse('QS session '.uniqid());
        $otherCourse = $this->createCourse('QS other '.uniqid());
        $courseCoach = $this->createTeacher('coursecoach');
        $generalCoach = $this->createTeacher('generalcoach');
        $sessionLearner = $this->createTeacher('sessionlearner');

        $session = $this->createSession('Question stats '.uniqid());
        $session->addCourse($course);
        $session->addUserInSession(Session::GENERAL_COACH, $generalCoach);
        $this->em->persist($session);
        foreach ([[$courseCoach, Session::COURSE_COACH], [$sessionLearner, Session::STUDENT]] as [$user, $status]) {
            $this->em->persist(
                (new SessionRelCourseRelUser())
                    ->setSession($session)
                    ->setCourse($course)
                    ->setUser($user)
                    ->setStatus($status)
            );
        }
        $this->em->flush();

        self::assertTrue($this->isManaged($course, $courseCoach));
        self::assertTrue($this->isManaged($course, $generalCoach));
        self::assertFalse($this->isManaged($course, $sessionLearner));
        self::assertFalse($this->isManaged($otherCourse, $courseCoach));
        self::assertFalse($this->isManaged($otherCourse, $generalCoach));
    }

    /**
     * The reporting pages also open for these two roles, which follow only what is assigned to them.
     */
    public function testHrManagersAndSessionAdministratorsReachOnlyTheirAssignedCourses(): void
    {
        $assignedCourse = $this->createCourse('QS assigned '.uniqid());
        $sessionCourse = $this->createCourse('QS session '.uniqid());
        $otherCourse = $this->createCourse('QS other '.uniqid());
        $hrManager = $this->createUser('qstats_hr_'.uniqid(), '', '', 'ROLE_HR');
        $sessionAdmin = $this->createUser('qstats_sadmin_'.uniqid(), '', '', 'ROLE_SESSION_MANAGER');
        $formerHrManager = $this->createTeacher('formerhr');

        foreach ([$hrManager, $formerHrManager] as $user) {
            $this->em->persist(
                (new CourseRelUser())->setCourse($assignedCourse)->setUser($user)->setRelationType(1)->setStatus(4)
            );
        }
        $session = $this->createSession('Question stats '.uniqid());
        $session->addCourse($sessionCourse);
        $session->addUserInSession(Session::DRH, $hrManager);
        $session->addUserInSession(Session::SESSION_ADMIN, $sessionAdmin);
        $this->em->persist($session);
        $otherSession = $this->createSession('Question stats other '.uniqid());
        $otherSession->addCourse($otherCourse);
        $this->em->persist($otherSession);
        $this->em->flush();

        self::assertTrue($this->isManaged($assignedCourse, $hrManager));
        self::assertTrue($this->isManaged($sessionCourse, $hrManager));
        self::assertFalse($this->isManaged($otherCourse, $hrManager));

        self::assertTrue($this->isManaged($sessionCourse, $sessionAdmin));
        self::assertFalse($this->isManaged($assignedCourse, $sessionAdmin));
        self::assertFalse($this->isManaged($otherCourse, $sessionAdmin));

        self::assertFalse($this->isManaged($assignedCourse, $formerHrManager), 'The assignment goes with the role.');
    }

    private function createTeacher(string $name): User
    {
        return $this->createUser('qstats_'.$name.'_'.uniqid(), '', '', 'ROLE_TEACHER');
    }

    /**
     * Reads both entities again, as a new request does.
     */
    private function isManaged(Course $course, User $user): bool
    {
        $this->em->clear();

        return MySpace::isCourseManagedByUser(
            $this->em->find(Course::class, $course->getId()),
            $this->em->find(User::class, $user->getId()),
        );
    }
}
