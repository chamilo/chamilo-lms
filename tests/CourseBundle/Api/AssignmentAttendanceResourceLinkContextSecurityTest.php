<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * CAssignment and CAttendance have no legitimate multi-course/multi-session use case, so the
 * default API Platform create operation must always bind them to the course that gated the
 * request, never to whatever cid/sid/gid the client names in resourceLinkList, however many
 * entries it sends (api-coursebundle-02).
 */
final class AssignmentAttendanceResourceLinkContextSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAssignmentCreationIgnoresExtraResourceLinkEntriesTargetingAnotherCourse(): void
    {
        [$teacher, $ownCourse, $victimCourse] = $this->bootstrapCourses('assignment');

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request(
            'POST',
            '/api/c_assignments?cid='.$ownCourse->getId(),
            [
                'json' => [
                    'title' => 'Injected assignment',
                    'description' => '',
                    'parentResourceNode' => (int) $ownCourse->getResourceNode()->getId(),
                    'resourceLinkList' => [
                        ['cid' => $victimCourse->getId(), 'visibility' => 2],
                        ['cid' => $victimCourse->getId(), 'visibility' => 2],
                    ],
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(201);

        $em = $this->getEntityManager();
        $em->clear();
        $assignment = $em->getRepository(CAssignment::class)->find($response->toArray()['iid']);
        $this->assertInstanceOf(CAssignment::class, $assignment);

        $links = $assignment->getResourceNode()->getResourceLinks();
        $this->assertCount(1, $links);
        $this->assertSame($ownCourse->getId(), $links->first()->getCourse()?->getId());
    }

    public function testAssignmentCreationRejectsParentResourceNodeOutsideCurrentCourse(): void
    {
        [$teacher, $ownCourse, $victimCourse] = $this->bootstrapCourses('assignment_parent');

        $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request(
            'POST',
            '/api/c_assignments?cid='.$ownCourse->getId(),
            [
                'json' => [
                    'title' => 'Injected assignment via parent',
                    'description' => '',
                    'parentResourceNode' => (int) $victimCourse->getResourceNode()->getId(),
                    'resourceLinkList' => [['visibility' => 2]],
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);

        $em = $this->getEntityManager();
        $em->clear();
        $this->assertSame(
            0,
            (int) $em->createQueryBuilder()
                ->select('COUNT(a.iid)')
                ->from(CAssignment::class, 'a')
                ->where('a.title = :title')
                ->setParameter('title', 'Injected assignment via parent')
                ->getQuery()
                ->getSingleScalarResult()
        );
    }

    public function testAttendanceCreationIgnoresExtraResourceLinkEntriesTargetingAnotherCourse(): void
    {
        [$teacher, $ownCourse, $victimCourse] = $this->bootstrapCourses('attendance');

        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request(
            'POST',
            '/api/attendances?cid='.$ownCourse->getId(),
            [
                'json' => [
                    'title' => 'Injected attendance',
                    'parentResourceNodeId' => (int) $ownCourse->getResourceNode()->getId(),
                    'resourceLinkList' => [
                        ['cid' => $victimCourse->getId(), 'visibility' => 2],
                        ['cid' => $victimCourse->getId(), 'visibility' => 2],
                    ],
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(201);

        $em = $this->getEntityManager();
        $em->clear();
        $attendance = $em->getRepository(CAttendance::class)->find($response->toArray()['iid']);
        $this->assertInstanceOf(CAttendance::class, $attendance);

        $links = $attendance->getResourceNode()->getResourceLinks();
        $this->assertCount(1, $links);
        $this->assertSame($ownCourse->getId(), $links->first()->getCourse()?->getId());
    }

    public function testAttendanceCreationRejectsParentResourceNodeIdOutsideCurrentCourse(): void
    {
        [$teacher, $ownCourse, $victimCourse] = $this->bootstrapCourses('attendance_parent');

        $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request(
            'POST',
            '/api/attendances?cid='.$ownCourse->getId(),
            [
                'json' => [
                    'title' => 'Injected attendance via parent',
                    'parentResourceNodeId' => (int) $victimCourse->getResourceNode()->getId(),
                    'resourceLinkList' => [['visibility' => 2]],
                ],
            ]
        );

        $this->assertResponseStatusCodeSame(403);

        $em = $this->getEntityManager();
        $em->clear();
        $this->assertSame(
            0,
            (int) $em->createQueryBuilder()
                ->select('COUNT(a.iid)')
                ->from(CAttendance::class, 'a')
                ->where('a.title = :title')
                ->setParameter('title', 'Injected attendance via parent')
                ->getQuery()
                ->getSingleScalarResult()
        );
    }

    /**
     * @return array{0: User, 1: Course, 2: Course}
     */
    private function bootstrapCourses(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $ownCourse = $this->createCourse('Own Course '.$suffix);
        $ownCourse->setVisibility(Course::REGISTERED);
        $victimCourse = $this->createCourse('Victim Course '.$suffix);
        $victimCourse->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('link_ctx_teacher_'.$suffix);
        $ownCourse->addUserAsTeacher($teacher);

        $courseRepo->update($ownCourse);
        $courseRepo->update($victimCourse);

        return [$teacher, $ownCourse, $victimCourse];
    }
}
