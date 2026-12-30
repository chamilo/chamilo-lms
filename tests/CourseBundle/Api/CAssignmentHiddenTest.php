<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Service\Assignment\AssignmentGroupCategoryResolver;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A teacher hides an assignment to prepare it: its instructions and documents must stay out of reach of the
 * learners, who can guess its number, but not of the people who prepare it.
 */
final class CAssignmentHiddenTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testHiddenAssignmentIsForTheTeachersOnly(): void
    {
        $ctx = $this->bootstrapScenario(ResourceLink::VISIBILITY_DRAFT);

        $this->assertSame(403, $this->read($ctx, $ctx['student']));
        $this->assertSame(200, $this->read($ctx, $ctx['teacher']));
    }

    public function testPublishedAssignmentIsOpenToTheLearners(): void
    {
        $ctx = $this->bootstrapScenario(ResourceLink::VISIBILITY_PUBLISHED);

        $this->assertSame(200, $this->read($ctx, $ctx['student']));
    }

    public function testHiddenAssignmentOfASessionIsForItsCoachesOnly(): void
    {
        $session = $this->createSession('Hidden assignment session');
        $ctx = $this->bootstrapScenario(ResourceLink::VISIBILITY_DRAFT, $session);
        $coach = $this->createUser('hidden_assignment_coach');
        $sessionStudent = $this->createUser('hidden_assignment_session_student');
        $session->addCourse($ctx['course']);
        $session->addGeneralCoach($coach);
        $session->addUserInCourse(Session::STUDENT, $sessionStudent, $ctx['course']);
        $this->getEntityManager()->flush();

        $this->assertSame(200, $this->read($ctx, $coach, '&sid='.$session->getId()));
        $this->assertSame(403, $this->read($ctx, $sessionStudent, '&sid='.$session->getId()));
    }

    public function testHiddenAssignmentSharedByGroupsStaysClosedToTheirMembers(): void
    {
        $ctx = $this->bootstrapScenario(ResourceLink::VISIBILITY_DRAFT);
        $em = $this->getEntityManager();
        $group = $this->createGroup('Hidden assignment group', $ctx['course']);
        $em->persist(
            (new CGroupRelUser())
                ->setStatus(1)
                ->setUser($ctx['student'])
                ->setGroup($group)
                ->setRole('')
                ->setCId((int) $ctx['course']->getId())
        );
        $ctx['assignment']->setGroupCategoryWorkId(AssignmentGroupCategoryResolver::ALL_GROUPS);
        $em->flush();
        $em->refresh($group);
        $context = '&gid='.$group->getIid();

        $this->assertSame(403, $this->read($ctx, $ctx['student'], $context));

        $this->getEntityManager()
            ->createQuery('UPDATE '.ResourceLink::class.' l SET l.visibility = :visibility WHERE l.resourceNode = :node')
            ->setParameter('visibility', ResourceLink::VISIBILITY_PUBLISHED)
            ->setParameter('node', (int) $ctx['assignment']->getResourceNode()->getId())
            ->execute()
        ;
        $this->getEntityManager()->clear();

        $this->assertSame(200, $this->read($ctx, $ctx['student'], $context));
    }

    /**
     * @param array{course: Course, assignment: CAssignment, ...} $ctx
     */
    private function read(array $ctx, User $user, string $context = ''): int
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            '/api/c_assignments/'.$ctx['assignment']->getIid().'?cid='.$ctx['course']->getId().$context
        )->getStatusCode();
    }

    /**
     * @return array{course: Course, teacher: User, student: User, assignment: CAssignment}
     */
    private function bootstrapScenario(int $visibility, ?Session $session = null): array
    {
        $course = $this->createCourse('Hidden assignment course');
        $course->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('hidden_assignment_teacher');
        $student = $this->createUser('hidden_assignment_student');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $assignment = (new CAssignment())
            ->setTitle('Assignment')
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(100)
            ->setCreator($teacher)
            ->setUser($teacher)
            ->setActive(1)
            ->addCourseLink($course, $session, null, $visibility)
        ;
        $em = $this->getEntityManager();
        $em->persist($assignment);
        $em->flush();

        return ['course' => $course, 'teacher' => $teacher, 'student' => $student, 'assignment' => $assignment];
    }
}
