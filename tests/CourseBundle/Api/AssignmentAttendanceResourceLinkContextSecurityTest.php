<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The default API Platform create operation of an attendance sheet must not let a teacher publish it
 * in, or nest it under, a course they cannot edit (api-coursebundle-02).
 */
final class AssignmentAttendanceResourceLinkContextSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAttendanceCreationRejectsResourceLinkEntriesTargetingAnotherCourse(): void
    {
        [$teacher, $ownCourse, $victimCourse] = $this->bootstrapCourses('attendance');

        $this->createClientWithCredentials($this->getUserTokenFromUser($teacher))->request(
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

        $this->assertResponseStatusCodeSame(403);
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
