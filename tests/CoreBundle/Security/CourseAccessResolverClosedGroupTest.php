<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Security\CourseAccessResolver;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A learner does not enter a Closed course through their group either, as a member or as its tutor.
 */
class CourseAccessResolverClosedGroupTest extends WebTestCase
{
    use ChamiloTestTrait;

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
        $course->addUserAsTeacher($teacher)->addUserAsStudent($member)->addUserAsStudent($tutor);
        $coached = $this->createSession('closed_group_session');
        $coached->addCourse($course)->addUserInCourse(Session::COURSE_COACH, $member, $course);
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
        $this->assertSame(
            [ResourceNodeVoter::ROLE_CURRENT_COURSE_GROUP_STUDENT],
            $resolver->resolveGroupRoles($member, $course, $group, $coached),
            'A coach of the session enters the Closed course.'
        );
    }
}
