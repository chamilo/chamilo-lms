<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\GradebookCalculationMode;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The Gradebook overview and category actions are the entry point of the whole tool: they decide who
 * may see a course's gradebook and who may build its category tree. These tests pin that a teacher can
 * initialize and edit the tree, that a student can only read it, and that a user from another course
 * gets nothing, whatever `cid`/`node` they send.
 */
final class GradebookCategoryApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    /**
     * @return array{course: Course, otherCourse: Course, teacher: User, student: User, outsider: User}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Cat '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $otherCourse = $this->createCourse('Gb Cat Other '.$suffix);
        $otherCourse->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('gb_cat_teacher_'.$suffix);
        $student = $this->createUser('gb_cat_student_'.$suffix);
        $outsider = $this->createUser('gb_cat_outsider_'.$suffix);

        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $otherCourse->addUserAsStudent($outsider);
        $courseRepo->update($course);
        $courseRepo->update($otherCourse);

        return [
            'course' => $course,
            'otherCourse' => $otherCourse,
            'teacher' => $teacher,
            'student' => $student,
            'outsider' => $outsider,
        ];
    }

    private function client(User $user): Client
    {
        return $this->getClientWithGuiCredentials($user->getUsername(), $user->getUsername());
    }

    private function query(Course $course, ?Course $nodeOf = null): string
    {
        $nodeOf ??= $course;

        return '?cid='.$course->getId().'&node='.$nodeOf->getResourceNode()->getId();
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(Client $client, Course $course, ?Course $nodeOf = null): array
    {
        $this->gbSelectClient($client);

        return $client->request('GET', '/api/gradebook/overview'.$this->query($course, $nodeOf), [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray(false);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function categoryAction(Client $client, Course $course, string $token, array $payload): array
    {
        $this->gbSelectClient($client);

        return $client->request('POST', '/api/gradebook/categories/action'.$this->query($course), [
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'json' => $payload + ['submittedCsrfToken' => $token],
        ])->toArray(false);
    }

    private function freshCategory(int $id): ?GradebookCategory
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(GradebookCategory::class)->find($id);
    }

    public function testOverviewOfACourseWithoutGradebookIsEmptyForItsTeacher(): void
    {
        $ctx = $this->bootstrap('empty');
        $client = $this->client($ctx['teacher']);

        $data = $this->overview($client, $ctx['course']);

        $this->assertResponseIsSuccessful();
        $this->assertFalse($data['hasGradebook']);
        $this->assertTrue($data['canManage']);
        $this->assertArrayNotHasKey('rootCategoryId', $data, 'Null fields are omitted from the payload.');
        $this->assertSame((int) $ctx['course']->getId(), $data['context']['cid']);
        $this->assertNotSame('', $data['csrfToken'], 'The teacher needs a token to run category actions.');
    }

    public function testTeacherInitializesThenCreatesUpdatesAndDeletesACategory(): void
    {
        $ctx = $this->bootstrap('lifecycle');
        $course = $ctx['course'];
        $client = $this->client($ctx['teacher']);

        $token = $this->overview($client, $course)['csrfToken'];

        $init = $this->categoryAction($client, $course, $token, ['action' => 'initialize']);
        $this->assertResponseIsSuccessful();
        $this->assertTrue($init['success']);
        $rootId = $init['categoryId'];
        $this->assertNotNull($rootId);

        $overview = $this->overview($client, $course);
        $this->assertTrue($overview['hasGradebook']);
        $this->assertSame($rootId, $overview['rootCategoryId']);

        $created = $this->categoryAction($client, $course, $token, [
            'action' => 'create',
            'title' => 'Unit 1',
            'weight' => 40,
        ]);
        $this->assertResponseIsSuccessful();
        $categoryId = $created['categoryId'];
        $category = $this->freshCategory($categoryId);
        $this->assertSame('Unit 1', $category->getTitle());
        $this->assertSame($rootId, $category->getParent()?->getId(), 'A new category hangs from the root when no parent is given.');

        $this->categoryAction($client, $course, $token, [
            'action' => 'update',
            'categoryId' => $categoryId,
            'title' => 'Unit 1 renamed',
            'weight' => 60,
        ]);
        $this->assertResponseIsSuccessful();
        $category = $this->freshCategory($categoryId);
        $this->assertSame('Unit 1 renamed', $category->getTitle());
        $this->assertSame(60.0, $category->getWeight());

        $this->categoryAction($client, $course, $token, ['action' => 'delete', 'categoryId' => $categoryId]);
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->freshCategory($categoryId));
    }

    public function testCreatingACategoryBeforeInitializingTheGradebookIsRejected(): void
    {
        $ctx = $this->bootstrap('uninit');
        $client = $this->client($ctx['teacher']);
        $token = $this->overview($client, $ctx['course'])['csrfToken'];

        $this->categoryAction($client, $ctx['course'], $token, ['action' => 'create', 'title' => 'Too early']);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testUnknownCategoryActionIsRejected(): void
    {
        $ctx = $this->bootstrap('unknown');
        $client = $this->client($ctx['teacher']);
        $token = $this->overview($client, $ctx['course'])['csrfToken'];

        $this->categoryAction($client, $ctx['course'], $token, ['action' => 'explode']);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testCategoryActionWithoutAValidCsrfTokenChangesNothing(): void
    {
        $ctx = $this->bootstrap('csrf');
        $client = $this->client($ctx['teacher']);

        $this->categoryAction($client, $ctx['course'], 'not-a-real-token', ['action' => 'initialize']);

        $this->assertResponseStatusCodeSame(403);
        $this->assertFalse($this->overview($client, $ctx['course'])['hasGradebook']);
    }

    public function testStudentCannotRunCategoryActions(): void
    {
        $ctx = $this->bootstrap('student_write');
        $teacherClient = $this->client($ctx['teacher']);
        $this->categoryAction(
            $teacherClient,
            $ctx['course'],
            $this->overview($teacherClient, $ctx['course'])['csrfToken'],
            ['action' => 'initialize'],
        );

        $studentClient = $this->client($ctx['student']);
        $this->categoryAction($studentClient, $ctx['course'], 'whatever', ['action' => 'create', 'title' => 'Sneaky']);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testStudentSeesTheOverviewButCannotManageIt(): void
    {
        $ctx = $this->bootstrap('student_read');
        $teacherClient = $this->client($ctx['teacher']);
        $this->categoryAction(
            $teacherClient,
            $ctx['course'],
            $this->overview($teacherClient, $ctx['course'])['csrfToken'],
            ['action' => 'initialize'],
        );

        $data = $this->overview($this->client($ctx['student']), $ctx['course']);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['hasGradebook']);
        $this->assertFalse($data['canManage']);
        $this->assertFalse($data['canViewAll']);
    }

    public function testUserOfAnotherCourseCannotReadTheOverview(): void
    {
        $ctx = $this->bootstrap('outsider');

        $this->overview($this->client($ctx['outsider']), $ctx['course']);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testOverviewRejectsANodeThatBelongsToAnotherCourse(): void
    {
        $ctx = $this->bootstrap('node_mismatch');

        $this->overview($this->client($ctx['teacher']), $ctx['course'], $ctx['otherCourse']);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testTeacherCannotActOnACourseTheyDoNotTeachByClaimingItsNode(): void
    {
        $ctx = $this->bootstrap('foreign_write');
        $client = $this->client($ctx['teacher']);
        $token = $this->overview($client, $ctx['course'])['csrfToken'];

        $this->categoryAction($client, $ctx['otherCourse'], $token, ['action' => 'initialize']);

        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * @return array{client: Client, rootId: int, childId: int}
     */
    private function categoryTree(array $ctx): array
    {
        $client = $this->client($ctx['teacher']);
        $token = $this->overview($client, $ctx['course'])['csrfToken'];
        $rootId = $this->categoryAction($client, $ctx['course'], $token, ['action' => 'initialize'])['categoryId'];
        $childId = $this->categoryAction($client, $ctx['course'], $token, ['action' => 'create', 'title' => 'Unit 1', 'weight' => 40])['categoryId'];

        return ['client' => $client, 'rootId' => $rootId, 'childId' => $childId];
    }

    private function lockCategory(int $id): void
    {
        $this->freshCategory($id)->setLocked(1);
        $this->getEntityManager()->flush();
    }

    /**
     * @param array<string, mixed> $json
     */
    private function genericRequest(Client $client, string $method, Course $course, int $categoryId, array $json = []): void
    {
        $this->gbSelectClient($client);
        $client->request(
            $method,
            '/api/gradebook_categories/'.$categoryId.$this->query($course),
            [] === $json ? [] : ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => $json],
        );
    }

    /**
     * A locked gradebook is final: the category actions refuse the teacher, so the generic operations must too.
     */
    public function testTeacherCannotChangeALockedCategoryWithTheGenericOperations(): void
    {
        $ctx = $this->bootstrap('locked');
        $tree = $this->categoryTree($ctx);
        $this->lockCategory($tree['childId']);

        $this->genericRequest($tree['client'], 'PATCH', $ctx['course'], $tree['childId'], ['calculationMode' => 'points_sum']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(GradebookCalculationMode::WEIGHTED_AVERAGE, $this->freshCategory($tree['childId'])->getCalculationMode());

        $this->genericRequest($tree['client'], 'DELETE', $ctx['course'], $tree['childId']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->freshCategory($tree['childId']));
    }

    public function testAdministratorCanStillChangeALockedCategory(): void
    {
        $ctx = $this->bootstrap('locked_admin');
        $tree = $this->categoryTree($ctx);
        $this->lockCategory($tree['childId']);

        $admin = $this->getClientWithGuiCredentials('admin', 'admin');
        $this->genericRequest($admin, 'PATCH', $ctx['course'], $tree['childId'], ['calculationMode' => 'points_sum']);

        $this->assertResponseIsSuccessful();
        $this->assertSame(GradebookCalculationMode::POINTS_SUM, $this->freshCategory($tree['childId'])->getCalculationMode());
    }

    /**
     * Deleting the root category removes the whole gradebook, scores included.
     */
    public function testTheRootCategoryCannotBeDeletedWithTheGenericOperation(): void
    {
        $ctx = $this->bootstrap('root');
        $tree = $this->categoryTree($ctx);

        $this->genericRequest($tree['client'], 'DELETE', $ctx['course'], $tree['rootId']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->freshCategory($tree['rootId']));

        $this->genericRequest($tree['client'], 'DELETE', $ctx['course'], $tree['childId']);
        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->freshCategory($tree['childId']));
    }
}
