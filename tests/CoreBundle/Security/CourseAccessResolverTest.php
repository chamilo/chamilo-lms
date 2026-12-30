<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Security\CourseAccessResolver;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class CourseAccessResolverTest extends WebTestCase
{
    use ChamiloTestTrait;

    /**
     * A CLOSED course is not a full lockout in Chamilo: legacy api_protect_course_script()
     * kept it reachable by the course's own teacher(s), unlike HIDDEN which is admin-only.
     * Regression coverage for the bug where CourseAccessResolver granted no contextual role
     * at all for a CLOSED course, 403-ing the teacher out of their own course tools
     * (c_tools / c_tool_intros) even though their course_rel_user subscription was untouched.
     *
     * @throws ORMException
     * @throws OptimisticLockException
     */
    public function testClosedCourseKeepsTeacherAccessButNotStudentAccess(): void
    {
        static::createClient();
        $em = $this->getEntityManager();
        $resolver = static::getContainer()->get(CourseAccessResolver::class);

        $teacher = $this->createUser('closed_course_teacher');
        $student = $this->createUser('closed_course_student');

        $course = $this->createCourse('closed_course');
        $course->setVisibility(Course::CLOSED);
        $course->addSubscriptionForUser($teacher, 0, null, CourseRelUser::TEACHER);
        $course->addSubscriptionForUser($student, 0, null, CourseRelUser::STUDENT);
        $em->persist($course);
        $em->flush();

        $this->assertSame(
            [ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER],
            $resolver->resolveCourseRoles($teacher, $course),
            'The course teacher must keep access to their own course while it is closed.'
        );

        $this->assertSame(
            [],
            $resolver->resolveCourseRoles($student, $course),
            'A closed course must not be reachable by a merely subscribed student, only its teacher(s).'
        );
    }

    /**
     * A learner does not enter a Closed course through their group either, as a member or as its tutor.
     */
    public function testClosedCourseGivesNoGroupRoleToItsLearners(): void
    {
        static::createClient();
        $em = $this->getEntityManager();
        $resolver = static::getContainer()->get(CourseAccessResolver::class);

        $teacher = $this->createUser('closed_group_teacher');
        $member = $this->createUser('closed_group_member');
        $tutor = $this->createUser('closed_group_tutor');
        $course = $this->createCourse('closed_group_course');
        $course->setVisibility(Course::REGISTERED);
        $course->addSubscriptionForUser($teacher, 0, null, CourseRelUser::TEACHER);
        $course->addSubscriptionForUser($member, 0, null, CourseRelUser::STUDENT);
        $course->addSubscriptionForUser($tutor, 0, null, CourseRelUser::STUDENT);
        $em->flush();

        $group = $this->createGroup('Closed group', $course);
        $memberRelation = (new CGroupRelUser())->setStatus(1)->setUser($member)->setGroup($group)->setRole('')->setCId($course->getId());
        $tutorRelation = (new CGroupRelTutor())->setUser($tutor)->setGroup($group)->setCId($course->getId());
        $em->persist($memberRelation);
        $em->persist($tutorRelation);
        $group->getMembers()->add($memberRelation);
        $group->getTutors()->add($tutorRelation);
        $em->flush();

        $this->assertSame([ResourceNodeVoter::ROLE_CURRENT_COURSE_GROUP_STUDENT], $resolver->resolveGroupRoles($member, $course, $group));
        $this->assertSame([ResourceNodeVoter::ROLE_CURRENT_COURSE_GROUP_TEACHER], $resolver->resolveGroupRoles($tutor, $course, $group));

        $course->setVisibility(Course::CLOSED);
        $em->flush();

        $this->assertSame([], $resolver->resolveGroupRoles($member, $course, $group));
        $this->assertSame([], $resolver->resolveGroupRoles($tutor, $course, $group));
        $this->assertSame([ResourceNodeVoter::ROLE_CURRENT_COURSE_GROUP_TEACHER], $resolver->resolveGroupRoles($teacher, $course, $group));
    }

    /**
     * Sanity check that the CLOSED fix did not loosen HIDDEN, which must stay admin-only
     * (no contextual role for anyone, teacher included) per legacy semantics.
     *
     * @throws ORMException
     * @throws OptimisticLockException
     */
    public function testHiddenCourseGrantsNoRoleEvenToItsTeacher(): void
    {
        static::createClient();
        $em = $this->getEntityManager();
        $resolver = static::getContainer()->get(CourseAccessResolver::class);

        $teacher = $this->createUser('hidden_course_teacher');

        $course = $this->createCourse('hidden_course');
        $course->setVisibility(Course::HIDDEN);
        $course->addSubscriptionForUser($teacher, 0, null, CourseRelUser::TEACHER);
        $em->persist($course);
        $em->flush();

        $this->assertSame(
            [],
            $resolver->resolveCourseRoles($teacher, $course),
            'A HIDDEN course must stay admin-only, unlike CLOSED which keeps teacher access.'
        );
    }

    /**
     * A general coach only holds rights on the courses of their own session. Passing their
     * session id with the request of a registered course outside that session must not
     * grant them the session teacher role.
     */
    public function testGeneralCoachGetsNoRoleOutsideTheirSession(): void
    {
        static::createClient();
        $em = $this->getEntityManager();
        $resolver = static::getContainer()->get(CourseAccessResolver::class);

        $coach = $this->createUser('general_coach_scope');

        $inSession = $this->createCourse('general_coach_in_session');
        $inSession->setVisibility(Course::REGISTERED);
        $outside = $this->createCourse('general_coach_outside_session');
        $outside->setVisibility(Course::REGISTERED);

        $session = $this->createSession('general_coach_scope_session');
        $session->addGeneralCoach($coach);
        $session->addCourse($inSession);
        $em->persist($session);
        $em->flush();

        $this->assertSame(
            [ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_TEACHER],
            $resolver->resolveCourseRoles($coach, $inSession, $session),
            'A general coach is a teacher of the courses of their session.'
        );

        $this->assertSame(
            [],
            $resolver->resolveCourseRoles($coach, $outside, $session),
            'A general coach must get no role in a course that is not part of their session.'
        );
    }

    /**
     * An HR manager who follows a session reads its courses as a learner does, like in 1.11.x.
     */
    public function testHrManagerOfASessionReadsItsCoursesAsALearner(): void
    {
        static::createClient();
        $em = $this->getEntityManager();
        $resolver = static::getContainer()->get(CourseAccessResolver::class);

        $hrManager = $this->createUser('hr_session_scope', '', '', 'ROLE_HR');
        $formerHrManager = $this->createUser('hr_session_former', '', '', 'ROLE_STUDENT');
        $otherHrManager = $this->createUser('hr_session_other', '', '', 'ROLE_HR');

        $inSession = $this->createCourse('hr_in_session');
        $inSession->setVisibility(Course::REGISTERED);
        $outside = $this->createCourse('hr_outside_session');
        $outside->setVisibility(Course::REGISTERED);

        $session = $this->createSession('hr_scope_session');
        $session->addUserInSession(Session::DRH, $hrManager);
        $session->addUserInSession(Session::DRH, $formerHrManager);
        $session->addCourse($inSession);
        $em->persist($session);
        $em->flush();

        $this->assertSame(
            [ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_STUDENT],
            $resolver->resolveCourseRoles($hrManager, $inSession, $session)
        );
        $this->assertSame([], $resolver->resolveCourseRoles($hrManager, $outside, $session), 'Not a course of the session.');
        $this->assertSame([], $resolver->resolveCourseRoles($hrManager, $inSession), 'Outside the session.');
        $this->assertSame([], $resolver->resolveCourseRoles($formerHrManager, $inSession, $session), 'No longer an HR manager.');
        $this->assertSame([], $resolver->resolveCourseRoles($otherHrManager, $inSession, $session), 'Does not follow the session.');
    }
}
