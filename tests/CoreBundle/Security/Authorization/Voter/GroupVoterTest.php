<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\CourseGroupTool;
use Chamilo\CoreBundle\Security\Authorization\Voter\GroupVoter;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class GroupVoterTest extends WebTestCase
{
    use ChamiloTestTrait;

    // @dataProvider provideVoteTests not working
    public function testVote(): void
    {
        $client = static::createClient();
        $tests = $this->provideVoteTests();
        $voter = $this->getContainer()->get(GroupVoter::class);
        foreach ($tests as $message => $test) {
            [$expected, $user, $group] = $test;
            $attribute = $test[3] ?? GroupVoter::VIEW;
            $client->loginUser($user);
            $token = $this->getContainer()->get(TokenStorageInterface::class)->getToken();
            $this->assertSame($expected, $voter->vote($token, $group, [$attribute]), $message);
        }
    }

    /**
     * setParent() only sets a transient value that any caller can point to any course. The
     * voter must judge the user against the course the group belongs to, or a teacher of one
     * course is a teacher of every group on the platform.
     */
    public function testVoteUsesTheCourseOfTheGroupNotItsTransientParent(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();

        $teacher = $this->createUser('teacher_of_other_course', '', '', 'ROLE_TEACHER');
        $teacherCourse = $this->createCourse('teacher_course');
        $teacherCourse->addSubscriptionForUser($teacher, 0, null, CourseRelUser::TEACHER);
        $em->persist($teacherCourse);

        $groupCourse = $this->createCourse('group_course');
        $groupCourse->setVisibility(Course::REGISTERED);
        $em->persist($groupCourse);
        $em->flush();

        $group = $this->createGroup('Group of another course', $groupCourse);
        $group->setParent($teacherCourse);

        $client->loginUser($teacher);
        $token = $this->getContainer()->get(TokenStorageInterface::class)->getToken();
        $voter = $this->getContainer()->get(GroupVoter::class);

        foreach (['VIEW', 'EDIT', 'DELETE'] as $attribute) {
            $this->assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $group, [$attribute]), $attribute);
        }
    }

    /**
     * A learner subscribed to a private course only through a session has no course_rel_user row
     * of the base course. Inside that session they must still enter the groups they are a member
     * of, or every session group of a private course is closed to its own members.
     */
    public function testSessionStudentEntersTheirGroupOfAPrivateCourseOnlyInThatSession(): void
    {
        $client = static::createClient();
        $em = $this->getEntityManager();

        $course = $this->createCourse('private_course_in_session');
        $course->setVisibility(Course::REGISTERED);
        $em->persist($course);

        $member = $this->createUser('session_group_member');
        $nonMember = $this->createUser('session_student_not_in_group');
        $otherSessionStudent = $this->createUser('student_of_another_session');

        $session = $this->createSession('Session of the group');
        $session->addCourse($course);
        $session->addUserInCourse(Session::STUDENT, $member, $course);
        $session->addUserInCourse(Session::STUDENT, $nonMember, $course);
        $em->persist($session);

        $otherSession = $this->createSession('Another session');
        $otherSession->addCourse($course);
        $otherSession->addUserInCourse(Session::STUDENT, $otherSessionStudent, $course);
        $em->persist($otherSession);
        $em->flush();

        $group = $this->createGroup('Session group', $course);
        $group->setStatus(true);
        foreach ([$member, $otherSessionStudent] as $user) {
            $relation = (new CGroupRelUser())
                ->setStatus(1)
                ->setUser($user)
                ->setGroup($group)
                ->setRole('')
                ->setCId($course->getId())
            ;
            $em->persist($relation);
            $group->getMembers()->add($relation);
        }
        $em->flush();

        $voter = $this->getContainer()->get(GroupVoter::class);
        $requestStack = $this->getContainer()->get(RequestStack::class);
        $tokenStorage = $this->getContainer()->get(TokenStorageInterface::class);
        $vote = function (User $user, ?int $sessionId) use ($client, $voter, $group, $requestStack, $tokenStorage): int {
            $client->loginUser($user);
            $request = new Request();
            $request->setSession(new HttpSession(new MockArraySessionStorage()));
            if (null !== $sessionId) {
                $request->getSession()->set('sid', $sessionId);
            }
            $requestStack->push($request);
            $token = $tokenStorage->getToken();
            $result = $voter->vote($token, $group, [GroupVoter::VIEW]);
            $requestStack->pop();

            return $result;
        };

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $vote($member, $session->getId()), 'member, in the session');
        $this->assertSame(VoterInterface::ACCESS_DENIED, $vote($member, null), 'member, outside any session');
        $this->assertSame(VoterInterface::ACCESS_DENIED, $vote($nonMember, $session->getId()), 'not a member of the group');
        $this->assertSame(
            VoterInterface::ACCESS_DENIED,
            $vote($otherSessionStudent, $session->getId()),
            'student of another session, in a session they do not belong to'
        );
    }

    public function provideVoteTests()
    {
        $em = $this->getEntityManager();
        $admin = $this->getAdmin();
        $student = $this->createUser('student');
        $studentWithAccess = $this->createUser('student_access');
        $studentInGroup2IsTutor = $this->createUser('student_group2_tutor');
        $studentInGroup2IsMember = $this->createUser('student_group2');

        $teacher = $this->createUser('teacher', '', '', 'ROLE_TEACHER');
        $teacherWithAccess = $this->createUser('teacher_with_access', '', '', 'ROLE_TEACHER');

        // Group in public course.
        $publicCourse = $this->createCourse('public');
        $publicCourse->addSubscriptionForUser($studentWithAccess, 0, null, CourseRelUser::STUDENT);
        $publicCourse->addSubscriptionForUser($teacherWithAccess, 0, null, CourseRelUser::TEACHER);
        $em->persist($publicCourse);

        $group = (new CGroup())
            ->setTitle('Group')
            ->setParent($publicCourse)
            ->setCreator($admin)
            ->setMaxStudent(100)
        ;
        $this->assertHasNoEntityViolations($group);
        $em->persist($group);
        $em->flush();

        yield 'admin access to course' => [VoterInterface::ACCESS_GRANTED, $admin, $group];

        // Every tool of a new group is private: only its members and tutors enter it.
        yield 'student with no access to course' => [VoterInterface::ACCESS_DENIED, $student, $group];

        yield 'student with access to course' => [VoterInterface::ACCESS_DENIED, $studentWithAccess, $group];

        yield 'teacher with no access to course' => [VoterInterface::ACCESS_DENIED, $teacher, $group];

        yield 'teacher with access to course' => [VoterInterface::ACCESS_GRANTED, $teacherWithAccess, $group];

        // A public tool opens the group space and that tool to every learner, and nothing else.
        $group->setDocState(CGroup::TOOL_PUBLIC);
        $em->flush();

        $documents = GroupVoter::viewToolAttribute(CourseGroupTool::DOCUMENTS);
        $work = GroupVoter::viewToolAttribute(CourseGroupTool::WORK);

        yield 'student enters a group with public documents' => [VoterInterface::ACCESS_GRANTED, $studentWithAccess, $group];

        yield 'student uses the public documents' => [VoterInterface::ACCESS_GRANTED, $studentWithAccess, $group, $documents];

        yield 'student does not use the private assignments' => [VoterInterface::ACCESS_DENIED, $studentWithAccess, $group, $work];

        yield 'teacher uses the private assignments' => [VoterInterface::ACCESS_GRANTED, $teacherWithAccess, $group, $work];

        $group->setDocState(CGroup::TOOL_PRIVATE);
        $em->flush();

        $group->setStatus(false);
        $em->persist($group);
        $em->flush();

        yield 'admin access to course' => [VoterInterface::ACCESS_GRANTED, $admin, $group];

        yield 'student with no access to course' => [VoterInterface::ACCESS_DENIED, $student, $group];

        yield 'student with access to course' => [VoterInterface::ACCESS_DENIED, $studentWithAccess, $group];

        yield 'teacher with no access to course' => [VoterInterface::ACCESS_DENIED, $teacher, $group];

        yield 'teacher with access to course' => [VoterInterface::ACCESS_GRANTED, $teacherWithAccess, $group];

        // REGISTERED course.
        $registeredCourse = $this->createCourse('registered');
        $registeredCourse->setVisibility(Course::REGISTERED);
        $registeredCourse->addSubscriptionForUser($studentWithAccess, 0, null, CourseRelUser::STUDENT);
        $registeredCourse->addSubscriptionForUser($studentInGroup2IsTutor, 0, null, CourseRelUser::STUDENT);
        $registeredCourse->addSubscriptionForUser($studentInGroup2IsMember, 0, null, CourseRelUser::STUDENT);
        $registeredCourse->addSubscriptionForUser($teacherWithAccess, 0, null, CourseRelUser::TEACHER);
        $em->persist($registeredCourse);
        $em->flush();

        $admin = $this->getAdmin();

        $group2 = (new CGroup())
            ->setTitle('Group2')
            ->setParent($registeredCourse)
            ->setCreator($admin)
            ->setStatus(false)
            ->setMaxStudent(100)
        ;
        $em->persist($group2);
        $em->flush();

        $groupRelUser = (new CGroupRelUser())
            ->setStatus(1)
            ->setUser($studentInGroup2IsMember)
            ->setGroup($group2)
            ->setRole('test')
            ->setCId($registeredCourse->getId())
        ;
        $em->persist($groupRelUser);
        $em->flush();
        $group2->getMembers()->add($groupRelUser);

        $groupRelTutor = (new CGroupRelTutor())
            ->setUser($studentInGroup2IsTutor)
            ->setGroup($group2)
            ->setCId($registeredCourse->getId())
        ;
        $em->persist($groupRelTutor);
        $em->flush();
        $group2->getTutors()->add($groupRelTutor);

        $denied = VoterInterface::ACCESS_DENIED;
        $granted = VoterInterface::ACCESS_GRANTED;

        yield 'admin access to reg course' => [$granted, $admin, $group2];

        yield 'teacher access to reg course' => [$granted, $teacherWithAccess, $group2];

        yield 'teacher no access to reg course' => [$denied, $teacher, $group2];

        yield 'student no access to reg course' => [$denied, $student, $group2];

        yield 'student access to reg course group status=false' => [$denied, $studentWithAccess, $group2];

        yield 'student in group2 access to reg course group status=false' => [$denied, $studentInGroup2IsMember, $group2];

        $group2->setStatus(true);
        $em->persist($group2);
        $em->flush();

        yield 'admin access to reg course status=true' => [$granted, $admin, $group2];

        yield 'teacher access to reg course status=true' => [$granted, $teacherWithAccess, $group2];

        yield 'teacher no access to reg course status=true' => [$denied, $teacher, $group2];

        yield 'student no access to reg course status=true' => [$denied, $student, $group2];

        yield 'student no access to group 2' => [$denied, $studentWithAccess, $group2];

        yield 'student access to reg course group status=true' => [$granted, $studentInGroup2IsMember, $group2];

        $documents = GroupVoter::viewToolAttribute(CourseGroupTool::DOCUMENTS);

        yield 'member uses the private documents' => [$granted, $studentInGroup2IsMember, $group2, $documents];

        yield 'tutor uses the private documents' => [$granted, $studentInGroup2IsTutor, $group2, $documents];

        yield 'non-member does not use the private documents' => [$denied, $studentWithAccess, $group2, $documents];

        $group2->setDocState(CGroup::TOOL_NOT_AVAILABLE);
        $em->flush();

        yield 'member does not use unavailable documents' => [$denied, $studentInGroup2IsMember, $group2, $documents];

        yield 'tutor uses unavailable documents' => [$granted, $studentInGroup2IsTutor, $group2, $documents];

        yield 'teacher uses unavailable documents' => [$granted, $teacherWithAccess, $group2, $documents];

        $registeredCourse->setVisibility(Course::HIDDEN);
        $em->persist($registeredCourse);
        $em->flush();

        yield 'admin access to reg course hidden' => [$granted, $admin, $group2];

        yield 'teacher access to reg course hidden' => [$denied, $teacherWithAccess, $group2];

        yield 'teacher no access to reg course hidden' => [$denied, $teacher, $group2];

        yield 'studentWithAccess no access reg course hidden' => [$denied, $studentWithAccess, $group2];

        yield 'studentInGroup2IsMember to reg course hidden' => [$denied, $studentInGroup2IsMember, $group2];
    }
}
