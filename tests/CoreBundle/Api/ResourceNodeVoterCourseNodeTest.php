<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A course's own resource node is reachable through /api/resource_nodes. It must follow the
 * rules of the course itself: only who may enter the course reads it, and only its teachers
 * change it. Anybody else, signed in or not, must be refused. Nobody removes it this way, not
 * even an admin: a course is deleted through CourseHelper::deleteCourse(), which cleans up the
 * data a bare node removal would leave behind.
 */
final class ResourceNodeVoterCourseNodeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAnonymousCannotReadChangeOrDeleteCourseNode(): void
    {
        $ctx = $this->bootstrapScenario('anon');
        $url = '/api/resource_nodes/'.$ctx['node'];

        self::createClient()->request('GET', $url);
        $this->assertResponseStatusCodeSame(401);

        self::createClient()->request('PATCH', $url, [
            'headers' => ['content-type' => 'application/merge-patch+json'],
            'json' => ['title' => 'changed by anonymous'],
        ]);
        $this->assertResponseStatusCodeSame(401);

        self::createClient()->request('DELETE', $url);
        $this->assertResponseStatusCodeSame(401);

        $this->assertCourseNodeUntouched($ctx);
    }

    public function testOutsiderCannotReadChangeOrDeleteCourseNode(): void
    {
        $ctx = $this->bootstrapScenario('outsider');
        $url = '/api/resource_nodes/'.$ctx['node'];
        $token = $this->getUserTokenFromUser($ctx['outsider']);

        $this->createClientWithCredentials($token)->request('GET', $url);
        $this->assertResponseStatusCodeSame(403);

        $this->createClientWithCredentials($token)->request('PATCH', $url, [
            'headers' => ['content-type' => 'application/merge-patch+json'],
            'json' => ['title' => 'changed by outsider'],
        ]);
        $this->assertResponseStatusCodeSame(403);

        $this->createClientWithCredentials($token)->request('DELETE', $url);
        $this->assertResponseStatusCodeSame(403);

        $this->assertCourseNodeUntouched($ctx);
    }

    public function testStudentReadsButCannotChangeCourseNode(): void
    {
        $ctx = $this->bootstrapScenario('student');
        $url = '/api/resource_nodes/'.$ctx['node'].'?cid='.$ctx['course']->getId();
        $token = $this->getUserTokenFromUser($ctx['student']);

        // The documents list loads the course root node this way.
        $this->createClientWithCredentials($token)->request('GET', $url);
        $this->assertResponseStatusCodeSame(200);

        $this->createClientWithCredentials($token)->request('PATCH', $url, [
            'headers' => ['content-type' => 'application/merge-patch+json'],
            'json' => ['title' => 'changed by student'],
        ]);
        $this->assertResponseStatusCodeSame(403);

        $this->createClientWithCredentials($token)->request('DELETE', $url);
        $this->assertResponseStatusCodeSame(403);

        $this->assertCourseNodeUntouched($ctx);
    }

    public function testTeacherStillEditsCourseNode(): void
    {
        $ctx = $this->bootstrapScenario('teacher');

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            'PATCH',
            '/api/resource_nodes/'.$ctx['node'].'?cid='.$ctx['course']->getId(),
            [
                'headers' => ['content-type' => 'application/merge-patch+json'],
                'json' => ['title' => 'changed by teacher'],
            ]
        );
        $this->assertResponseStatusCodeSame(200);
    }

    public function testTeacherCannotDeleteCourseNode(): void
    {
        $ctx = $this->bootstrapScenario('teacher_delete');

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['teacher']))->request(
            'DELETE',
            '/api/resource_nodes/'.$ctx['node'].'?cid='.$ctx['course']->getId()
        );
        $this->assertResponseStatusCodeSame(403);

        $this->assertCourseNodeUntouched($ctx);
    }

    public function testAdminCannotDeleteCourseNode(): void
    {
        $ctx = $this->bootstrapScenario('admin_delete');

        $adminToken = $this->getUserToken(['username' => 'admin', 'password' => 'admin'], true);
        $this->createClientWithCredentials($adminToken)->request('DELETE', '/api/resource_nodes/'.$ctx['node']);
        $this->assertResponseStatusCodeSame(403);

        $this->assertCourseNodeUntouched($ctx);
    }

    /**
     * @param array{node: int, title: string, ...} $ctx
     */
    private function assertCourseNodeUntouched(array $ctx): void
    {
        $this->getEntityManager()->clear();

        $adminToken = $this->getUserToken(['username' => 'admin', 'password' => 'admin'], true);
        $this->createClientWithCredentials($adminToken)->request('GET', '/api/resource_nodes/'.$ctx['node']);
        $this->assertResponseStatusCodeSame(200);
        $this->assertJsonContains(['title' => $ctx['title']]);
    }

    /**
     * @return array{course: Course, node: int, title: string, teacher: User, student: User, outsider: User}
     */
    private function bootstrapScenario(string $suffix): array
    {
        $_SERVER['REMOTE_ADDR'] = 'localhost';

        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('RNV course node '.$suffix);
        $course->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('rnv_cn_teacher_'.$suffix);
        $student = $this->createUser('rnv_cn_student_'.$suffix);
        $outsider = $this->createUser('rnv_cn_outsider_'.$suffix);

        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $courseRepo->update($course);

        return [
            'course' => $course,
            'node' => (int) $course->getResourceNode()->getId(),
            'title' => (string) $course->getResourceNode()->getTitle(),
            'teacher' => $teacher,
            'student' => $student,
            'outsider' => $outsider,
        ];
    }
}
