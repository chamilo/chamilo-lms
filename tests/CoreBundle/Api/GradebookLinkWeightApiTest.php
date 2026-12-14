<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Online-activity links (an exercise counted in the gradebook) and the weights of a category.
 *
 * Weights decide how much each item counts toward a learner's final grade, so these tests pin that
 * only teachers of the course can change them, that what is stored is validated, and that nothing
 * outside the selected category, or on a locked item, can be reached through a weight request.
 */
final class GradebookLinkWeightApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    private const TYPE_EXERCISE = 1;

    /**
     * @return array{course: Course, otherCourse: Course, teacher: User, student: User, otherTeacher: User, client: Client, rootId: int, quiz: CQuiz}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Link '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $otherCourse = $this->createCourse('Gb Link Other '.$suffix);
        $otherCourse->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('gb_link_teacher_'.$suffix);
        $otherTeacher = $this->createUser('gb_link_other_teacher_'.$suffix);
        $student = $this->createUser('gb_link_student_'.$suffix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $otherCourse->addUserAsTeacher($otherTeacher);
        $courseRepo->update($course);
        $courseRepo->update($otherCourse);

        $client = $this->client($teacher);

        return [
            'course' => $course,
            'otherCourse' => $otherCourse,
            'teacher' => $teacher,
            'student' => $student,
            'otherTeacher' => $otherTeacher,
            'client' => $client,
            'rootId' => $this->initialize($client, $course),
            'quiz' => $this->createQuizIn($course, $teacher, 'Quiz '.$suffix),
        ];
    }

    private function createQuizIn(Course $course, User $creator, string $title): CQuiz
    {
        /** @var CQuizRepository $repo */
        $repo = self::getContainer()->get(CQuizRepository::class);
        // Logging in reboots the kernel: re-read both from the live entity manager.
        $course = $this->getCourse($course->getId());
        $creator = $this->getUser($creator->getUsername());

        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setParent($course)
            ->setCreator($creator)
            ->addCourseLink($course)
        ;
        $repo->create($quiz);

        return $quiz;
    }

    private function client(User $user): Client
    {
        return $this->getClientWithGuiCredentials($user->getUsername(), $user->getUsername());
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function query(Course $course, array $extra = []): string
    {
        return '?'.http_build_query(['cid' => $course->getId(), 'node' => $course->getResourceNode()->getId()] + $extra);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function get(Client $client, string $path, Course $course, array $extra = []): array
    {
        $this->gbSelectClient($client);

        return $client->request('GET', $path.$this->query($course, $extra), [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray(false);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function post(Client $client, string $path, Course $course, array $payload): array
    {
        $this->gbSelectClient($client);

        return $client->request('POST', $path.$this->query($course), [
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'json' => $payload,
        ])->toArray(false);
    }

    private function initialize(Client $client, Course $course): int
    {
        $data = $this->post($client, '/api/gradebook/categories/action', $course, [
            'action' => 'initialize',
            'submittedCsrfToken' => $this->get($client, '/api/gradebook/overview', $course)['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        return (int) $data['categoryId'];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function categoryAction(Client $client, Course $course, array $payload): array
    {
        return $this->post($client, '/api/gradebook/categories/action', $course, $payload + [
            'submittedCsrfToken' => $this->get($client, '/api/gradebook/overview', $course)['csrfToken'],
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function linkAction(Client $client, Course $course, array $payload, ?string $token = null): array
    {
        $token ??= $this->get($client, '/api/gradebook/overview', $course)['linkCsrfToken'];

        return $this->post($client, '/api/gradebook/links/action', $course, $payload + ['submittedCsrfToken' => $token]);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function evaluationAction(Client $client, Course $course, array $payload): array
    {
        return $this->post($client, '/api/gradebook/evaluations/action', $course, $payload + [
            'submittedCsrfToken' => $this->get($client, '/api/gradebook/overview', $course)['evaluationCsrfToken'],
        ]);
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function createLink(array $ctx, array $override = []): array
    {
        return $this->linkAction($ctx['client'], $ctx['course'], $override + [
            'action' => 'create',
            'categoryId' => $ctx['rootId'],
            'type' => self::TYPE_EXERCISE,
            'refId' => $ctx['quiz']->getIid(),
            'weight' => 20,
            'minScore' => 0,
        ]);
    }

    private function link(int $id): ?GradebookLink
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(GradebookLink::class)->find($id);
    }

    private function evaluation(int $id): ?GradebookEvaluation
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(GradebookEvaluation::class)->find($id);
    }

    // ---------------------------------------------------------------- links/action

    public function testTeacherLinksAnExerciseThenEditsHidesMovesAndUnlinksIt(): void
    {
        $ctx = $this->bootstrap('crud');
        $course = $ctx['course'];

        $created = $this->createLink($ctx);
        $this->assertResponseIsSuccessful();
        $id = $created['linkId'];
        $link = $this->link($id);
        $this->assertSame(self::TYPE_EXERCISE, (int) $link->getType());
        $this->assertSame(20.0, (float) $link->getWeight());
        $this->assertSame(1, (int) $link->getVisible(), 'A new link counts for learners.');
        $this->assertSame((int) $ctx['quiz']->getResourceNode()->getId(), (int) $link->getResourceNode()->getId());

        $this->linkAction($ctx['client'], $course, ['action' => 'update', 'linkId' => $id, 'weight' => 35, 'minScore' => 5]);
        $this->assertResponseIsSuccessful();
        $link = $this->link($id);
        $this->assertSame(35.0, (float) $link->getWeight());
        $this->assertSame(5.0, (float) $link->getMinScore());

        $this->linkAction($ctx['client'], $course, ['action' => 'set_visibility', 'linkId' => $id, 'visible' => false]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, (int) $this->link($id)->getVisible());

        $sub = $this->categoryAction($ctx['client'], $course, ['action' => 'create', 'title' => 'Sub', 'weight' => 10]);
        $this->linkAction($ctx['client'], $course, ['action' => 'move', 'linkId' => $id, 'targetCategoryId' => $sub['categoryId']]);
        $this->assertResponseIsSuccessful();
        $this->assertSame($sub['categoryId'], (int) $this->link($id)->getCategory()->getId());

        $this->linkAction($ctx['client'], $course, ['action' => 'delete', 'linkId' => $id]);
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->link($id));
        $this->assertNotNull($this->getEntityManager()->getRepository(CQuiz::class)->find($ctx['quiz']->getIid()), 'Unlinking must not delete the exercise.');
    }

    public function testTheSameExerciseCannotBeLinkedTwiceToACategory(): void
    {
        $ctx = $this->bootstrap('duplicate');
        $this->createLink($ctx);
        $this->assertResponseIsSuccessful();

        $this->createLink($ctx);

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame(1, $this->getEntityManager()->getRepository(GradebookLink::class)->count(['course' => $ctx['course']]));
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('invalidLinkForms')]
    public function testInvalidLinkFormsAreRejectedAndNothingIsStored(array $override, int $status): void
    {
        $ctx = $this->bootstrap('inv'.dechex(crc32(serialize($override))));

        $this->createLink($ctx, $override);

        $this->assertResponseStatusCodeSame($status);
        $this->assertSame(0, $this->getEntityManager()->getRepository(GradebookLink::class)->count(['course' => $ctx['course']]));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function invalidLinkForms(): iterable
    {
        yield 'negative weight' => [['weight' => -1], 400];

        yield 'negative minimum score' => [['minScore' => -1], 400];

        yield 'unsupported type' => [['type' => 99], 400];

        yield 'missing resource id' => [['refId' => 0], 400];

        yield 'resource that does not exist in the course' => [['refId' => 2147483000], 403];
    }

    public function testAnExerciseOfAnotherCourseCannotBeLinked(): void
    {
        $ctx = $this->bootstrap('foreign_quiz');
        $foreign = $this->createQuizIn($ctx['otherCourse'], $ctx['otherTeacher'], 'Foreign quiz');

        $this->createLink($ctx, ['refId' => $foreign->getIid()]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->getEntityManager()->getRepository(GradebookLink::class)->count(['course' => $ctx['course']]));
    }

    public function testUnknownLinkActionIsRejected(): void
    {
        $ctx = $this->bootstrap('unknown');

        $this->linkAction($ctx['client'], $ctx['course'], ['action' => 'explode']);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testLinkActionWithAnInvalidCsrfTokenCreatesNothing(): void
    {
        $ctx = $this->bootstrap('csrf');

        $this->linkAction($ctx['client'], $ctx['course'], [
            'action' => 'create',
            'categoryId' => $ctx['rootId'],
            'type' => self::TYPE_EXERCISE,
            'refId' => $ctx['quiz']->getIid(),
            'weight' => 5,
            'minScore' => 0,
        ], 'forged');

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->getEntityManager()->getRepository(GradebookLink::class)->count(['course' => $ctx['course']]));
    }

    public function testStudentCannotManageLinks(): void
    {
        $ctx = $this->bootstrap('student');

        $this->linkAction($this->client($ctx['student']), $ctx['course'], [
            'action' => 'create',
            'categoryId' => $ctx['rootId'],
            'type' => self::TYPE_EXERCISE,
            'refId' => $ctx['quiz']->getIid(),
            'weight' => 5,
            'minScore' => 0,
        ], 'x');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testTeacherOfAnotherCourseCannotChangeOrDeleteALinkThroughTheirOwnCourse(): void
    {
        $ctx = $this->bootstrap('foreign_link');
        $id = $this->createLink($ctx)['linkId'];
        $otherClient = $this->client($ctx['otherTeacher']);
        $this->initialize($otherClient, $ctx['otherCourse']);

        $this->linkAction($otherClient, $ctx['otherCourse'], ['action' => 'update', 'linkId' => $id, 'weight' => 99, 'minScore' => 0]);
        $this->assertResponseStatusCodeSame(403);
        $this->linkAction($otherClient, $ctx['otherCourse'], ['action' => 'delete', 'linkId' => $id]);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(20.0, (float) $this->link($id)->getWeight());
    }

    public function testALockedLinkCannotBeEditedByItsTeacher(): void
    {
        $ctx = $this->bootstrap('locked_link');
        $id = $this->createLink($ctx)['linkId'];
        $em = $this->getEntityManager();
        $em->getRepository(GradebookLink::class)->find($id)->setLocked(1);
        $em->flush();

        $this->linkAction($ctx['client'], $ctx['course'], ['action' => 'update', 'linkId' => $id, 'weight' => 1, 'minScore' => 0]);
        $this->assertResponseStatusCodeSame(403);
        $this->linkAction($ctx['client'], $ctx['course'], ['action' => 'delete', 'linkId' => $id]);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(20.0, (float) $this->link($id)->getWeight());
    }

    // ---------------------------------------------------------------- weights

    /**
     * Category "Unit" worth 90 points, holding one linked exercise and two evaluations.
     *
     * @return array{0: array{course: Course, otherCourse: Course, teacher: User, student: User, otherTeacher: User, client: Client, rootId: int, quiz: CQuiz}, 1: int, 2: int, 3: list<int>}
     */
    private function weightedCategory(string $suffix): array
    {
        $ctx = $this->bootstrap($suffix);
        $categoryId = (int) $this->categoryAction($ctx['client'], $ctx['course'], ['action' => 'create', 'title' => 'Unit', 'weight' => 90])['categoryId'];
        $linkId = (int) $this->createLink($ctx, ['categoryId' => $categoryId, 'weight' => 10])['linkId'];
        $evaluationIds = [];
        foreach (['Quiz A', 'Quiz B'] as $title) {
            $evaluationIds[] = (int) $this->evaluationAction($ctx['client'], $ctx['course'], [
                'action' => 'create',
                'categoryId' => $categoryId,
                'title' => $title,
                'weight' => 10,
                'maxScore' => 20,
            ])['evaluationId'];
        }
        $this->assertResponseIsSuccessful();

        return [$ctx, $categoryId, $linkId, $evaluationIds];
    }

    /**
     * @return array<string, mixed>
     */
    private function weightReport(Client $client, Course $course, int $categoryId): array
    {
        return $this->get($client, '/api/gradebook/weights', $course, ['categoryId' => $categoryId]);
    }

    /**
     * @param array<int, array<string, mixed>> $weights
     *
     * @return array<string, mixed>
     */
    private function weightAction(array $ctx, int $categoryId, string $action, array $weights = [], ?string $token = null): array
    {
        $token ??= $this->weightReport($ctx['client'], $ctx['course'], $categoryId)['csrfToken'];

        return $this->post($ctx['client'], '/api/gradebook/weights/action', $ctx['course'], [
            'action' => $action,
            'categoryId' => $categoryId,
            'weights' => $weights,
            'submittedCsrfToken' => $token,
        ]);
    }

    public function testWeightReportListsTheItemsOfTheCategoryAgainstItsExpectedTotal(): void
    {
        [$ctx, $categoryId, $linkId, $evaluationIds] = $this->weightedCategory('report');

        $report = $this->weightReport($ctx['client'], $ctx['course'], $categoryId);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($report['canManage']);
        $this->assertEquals(90, $report['expectedTotal']);
        $this->assertEquals(30, $report['currentTotal']);
        $byKind = [];
        foreach ($report['items'] as $item) {
            $byKind[$item['kind']][] = $item['id'];
        }
        $this->assertSame([$linkId], $byKind['link']);
        $this->assertEqualsCanonicalizing($evaluationIds, $byKind['evaluation']);
    }

    public function testSavingWeightsUpdatesTheLinkAndTheEvaluations(): void
    {
        [$ctx, $categoryId, $linkId, $evaluationIds] = $this->weightedCategory('save');

        $this->weightAction($ctx, $categoryId, 'save', [
            ['kind' => 'link', 'id' => $linkId, 'weight' => 50],
            ['kind' => 'evaluation', 'id' => $evaluationIds[0], 'weight' => 25],
            ['kind' => 'evaluation', 'id' => $evaluationIds[1], 'weight' => 15],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSame(50.0, (float) $this->link($linkId)->getWeight());
        $this->assertSame(25.0, (float) $this->evaluation($evaluationIds[0])->getWeight());
        $this->assertSame(15.0, (float) $this->evaluation($evaluationIds[1])->getWeight());
        $this->assertEquals(90, $this->weightReport($ctx['client'], $ctx['course'], $categoryId)['currentTotal']);
    }

    public function testAutoDistributeSplitsTheCategoryWeightEvenlyAmongItsItems(): void
    {
        [$ctx, $categoryId, $linkId, $evaluationIds] = $this->weightedCategory('distribute');

        $this->weightAction($ctx, $categoryId, 'auto_distribute');

        $this->assertResponseIsSuccessful();
        $this->assertSame(30.0, (float) $this->link($linkId)->getWeight());
        $this->assertSame(30.0, (float) $this->evaluation($evaluationIds[0])->getWeight());
        $this->assertSame(30.0, (float) $this->evaluation($evaluationIds[1])->getWeight());
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('invalidWeightRows')]
    public function testInvalidWeightRowsAreRejectedAndNothingIsChanged(array $row, int $status): void
    {
        [$ctx, $categoryId, , $evaluationIds] = $this->weightedCategory('bad'.dechex(crc32(serialize($row))));
        $row['id'] = $evaluationIds[0];

        $this->weightAction($ctx, $categoryId, 'save', [$row]);

        $this->assertResponseStatusCodeSame($status);
        $this->assertSame(10.0, (float) $this->evaluation($evaluationIds[0])->getWeight());
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function invalidWeightRows(): iterable
    {
        yield 'negative weight' => [['kind' => 'evaluation', 'weight' => -5], 400];

        yield 'non numeric weight' => [['kind' => 'evaluation', 'weight' => 'lots'], 400];

        yield 'missing weight' => [['kind' => 'evaluation'], 400];

        yield 'unsupported item kind' => [['kind' => 'banana', 'weight' => 5], 400];
    }

    public function testAnItemOfAnotherCategoryCannotBeReweightedThroughThisOne(): void
    {
        [$ctx, $categoryId, , $evaluationIds] = $this->weightedCategory('other_cat');
        $other = $this->categoryAction($ctx['client'], $ctx['course'], ['action' => 'create', 'title' => 'Elsewhere', 'weight' => 10])['categoryId'];

        $this->weightAction($ctx, $other, 'save', [['kind' => 'evaluation', 'id' => $evaluationIds[0], 'weight' => 99]]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(10.0, (float) $this->evaluation($evaluationIds[0])->getWeight());
    }

    public function testALockedEvaluationKeepsItsWeight(): void
    {
        [$ctx, $categoryId, , $evaluationIds] = $this->weightedCategory('locked_weight');
        $em = $this->getEntityManager();
        $em->getRepository(GradebookEvaluation::class)->find($evaluationIds[0])->setLocked(1);
        $em->flush();

        $this->weightAction($ctx, $categoryId, 'save', [['kind' => 'evaluation', 'id' => $evaluationIds[0], 'weight' => 99]]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(10.0, (float) $this->evaluation($evaluationIds[0])->getWeight());
    }

    public function testUnknownWeightActionIsRejected(): void
    {
        [$ctx, $categoryId] = $this->weightedCategory('unknown_weight');

        $this->weightAction($ctx, $categoryId, 'explode');

        $this->assertResponseStatusCodeSame(400);
    }

    public function testWeightActionWithAnInvalidCsrfTokenChangesNothing(): void
    {
        [$ctx, $categoryId, $linkId] = $this->weightedCategory('weight_csrf');

        $this->weightAction($ctx, $categoryId, 'auto_distribute', [], 'forged');

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(10.0, (float) $this->link($linkId)->getWeight());
    }

    public function testStudentCanNeitherReadNorChangeWeights(): void
    {
        [$ctx, $categoryId, $linkId] = $this->weightedCategory('weight_student');
        $student = $this->client($ctx['student']);

        $this->weightReport($student, $ctx['course'], $categoryId);
        $this->assertResponseStatusCodeSame(403);

        $this->post($student, '/api/gradebook/weights/action', $ctx['course'], [
            'action' => 'auto_distribute',
            'categoryId' => $categoryId,
            'submittedCsrfToken' => 'x',
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(10.0, (float) $this->link($linkId)->getWeight());
    }

    public function testWeightsOfACourseWithoutGradebookAreNotFound(): void
    {
        $ctx = $this->bootstrap('no_gradebook');
        $otherClient = $this->client($ctx['otherTeacher']);

        $this->get($otherClient, '/api/gradebook/weights', $ctx['otherCourse']);

        $this->assertResponseStatusCodeSame(404);
    }
}
