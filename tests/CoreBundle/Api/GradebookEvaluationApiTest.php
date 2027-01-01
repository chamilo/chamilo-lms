<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookResult;
use Chamilo\CoreBundle\Entity\GradebookResultLog;
use Chamilo\CoreBundle\Entity\GradebookScoreDisplay;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Manual evaluations, the scores teachers enter for them, and the score-distribution statistics.
 *
 * These endpoints write grades. The tests pin who may write them (teachers of the course only), that
 * what is written is validated against the evaluation (maximum score, numeric values, learners of the
 * course), and that nothing can be reached across courses or on a locked evaluation.
 */
final class GradebookEvaluationApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    /**
     * Course with an initialized gradebook, a teacher, two students and users of another course.
     *
     * @return array{course: Course, otherCourse: Course, teacher: User, student1: User, student2: User, outsider: User, otherTeacher: User, client: Client, rootId: int}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Eval '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $otherCourse = $this->createCourse('Gb Eval Other '.$suffix);
        $otherCourse->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('gb_eval_teacher_'.$suffix);
        $otherTeacher = $this->createUser('gb_eval_other_teacher_'.$suffix);
        $student1 = $this->createUser('gb_eval_s1_'.$suffix);
        $student2 = $this->createUser('gb_eval_s2_'.$suffix);
        $outsider = $this->createUser('gb_eval_outsider_'.$suffix);

        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student1);
        $course->addUserAsStudent($student2);
        $otherCourse->addUserAsTeacher($otherTeacher);
        $otherCourse->addUserAsStudent($outsider);
        $courseRepo->update($course);
        $courseRepo->update($otherCourse);

        $client = $this->client($teacher);
        $rootId = $this->initialize($client, $course);

        return [
            'course' => $course,
            'otherCourse' => $otherCourse,
            'teacher' => $teacher,
            'student1' => $student1,
            'student2' => $student2,
            'outsider' => $outsider,
            'otherTeacher' => $otherTeacher,
            'client' => $client,
            'rootId' => $rootId,
        ];
    }

    private function client(User $user): Client
    {
        return $this->getClientWithGuiCredentials($user->getUsername(), $user->getUsername());
    }

    private function query(Course $course, array $extra = []): string
    {
        return '?'.http_build_query(['cid' => $course->getId(), 'node' => $course->getResourceNode()->getId()] + $extra);
    }

    /**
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
        $token = $this->get($client, '/api/gradebook/overview', $course)['csrfToken'];
        $data = $this->post($client, '/api/gradebook/categories/action', $course, [
            'action' => 'initialize',
            'submittedCsrfToken' => $token,
        ]);
        $this->assertResponseIsSuccessful();

        return (int) $data['categoryId'];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function evaluationAction(Client $client, Course $course, array $payload, ?string $token = null): array
    {
        $token ??= $this->get($client, '/api/gradebook/overview', $course)['csrfToken'] ?? '';
        // The overview hands out one token per tool; the evaluation one is its own field.
        $overview = $this->get($client, '/api/gradebook/overview', $course);

        return $this->post($client, '/api/gradebook/evaluations/action', $course, $payload + [
            'submittedCsrfToken' => '' === $token ? '' : $overview['evaluationCsrfToken'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function createEvaluation(Client $client, Course $course, int $categoryId, array $extra = []): array
    {
        return $this->evaluationAction($client, $course, $extra + [
            'action' => 'create',
            'categoryId' => $categoryId,
            'title' => 'Midterm',
            'weight' => 30,
            'maxScore' => 20,
        ]);
    }

    private function evaluation(int $id): ?GradebookEvaluation
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(GradebookEvaluation::class)->find($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function results(Client $client, Course $course, int $evaluationId): array
    {
        return $this->get($client, '/api/gradebook/evaluation-results', $course, ['evaluationId' => $evaluationId]);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function resultAction(Client $client, Course $course, int $evaluationId, array $payload, ?string $token = null): array
    {
        $token ??= $this->results($client, $course, $evaluationId)['csrfToken'];

        return $this->post($client, '/api/gradebook/evaluation-results/action', $course, $payload + [
            'evaluationId' => $evaluationId,
            'submittedCsrfToken' => $token,
        ]);
    }

    /**
     * @return array<int, float|null> userId => score
     */
    private function scoresByUser(Client $client, Course $course, int $evaluationId): array
    {
        $scores = [];
        foreach ($this->results($client, $course, $evaluationId)['results'] as $row) {
            $scores[$row['userId']] = $row['score'];
        }

        return $scores;
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    // ---------------------------------------------------------------- evaluations/action

    public function testTeacherCreatesUpdatesHidesAndDeletesAnEvaluation(): void
    {
        $ctx = $this->bootstrap('crud');
        $course = $ctx['course'];

        $created = $this->createEvaluation($ctx['client'], $course, $ctx['rootId']);
        $this->assertResponseIsSuccessful();
        $id = $created['evaluationId'];
        $evaluation = $this->evaluation($id);
        $this->assertSame('Midterm', $evaluation->getTitle());
        $this->assertSame(20.0, (float) $evaluation->getMax());
        $this->assertSame(1, (int) $evaluation->getVisible(), 'A new evaluation is visible to learners.');
        $this->assertSame((int) $course->getId(), (int) $evaluation->getCourse()->getId());

        $this->evaluationAction($ctx['client'], $course, [
            'action' => 'update',
            'evaluationId' => $id,
            'categoryId' => $ctx['rootId'],
            'title' => 'Midterm v2',
            'weight' => 10,
            'maxScore' => 50,
        ]);
        $this->assertResponseIsSuccessful();
        $evaluation = $this->evaluation($id);
        $this->assertSame('Midterm v2', $evaluation->getTitle());
        $this->assertSame(50.0, (float) $evaluation->getMax());

        $this->evaluationAction($ctx['client'], $course, [
            'action' => 'set_visibility',
            'evaluationId' => $id,
            'visible' => false,
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, (int) $this->evaluation($id)->getVisible());

        $this->evaluationAction($ctx['client'], $course, ['action' => 'delete', 'evaluationId' => $id]);
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->evaluation($id));
    }

    public function testEvaluationCanBeMovedToAnotherCategoryOfTheSameGradebook(): void
    {
        $ctx = $this->bootstrap('move');
        $course = $ctx['course'];
        $overview = $this->get($ctx['client'], '/api/gradebook/overview', $course);
        $sub = $this->post($ctx['client'], '/api/gradebook/categories/action', $course, [
            'action' => 'create',
            'title' => 'Sub',
            'weight' => 10,
            'submittedCsrfToken' => $overview['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();
        $evaluationId = $this->createEvaluation($ctx['client'], $course, $ctx['rootId'])['evaluationId'];

        $this->evaluationAction($ctx['client'], $course, [
            'action' => 'move',
            'evaluationId' => $evaluationId,
            'targetCategoryId' => $sub['categoryId'],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSame($sub['categoryId'], (int) $this->evaluation($evaluationId)->getCategory()->getId());
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('invalidEvaluationForms')]
    public function testInvalidEvaluationFormsAreRejectedAndNothingIsStored(array $override): void
    {
        $ctx = $this->bootstrap('inv'.dechex(crc32(serialize($override))));
        $before = $this->getEntityManager()->getRepository(GradebookEvaluation::class)->count([]);

        $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'], $override);

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame($before, $this->getEntityManager()->getRepository(GradebookEvaluation::class)->count([]));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidEvaluationForms(): iterable
    {
        yield 'empty title' => [['title' => '   ']];

        yield 'title over 50 characters' => [['title' => str_repeat('a', 51)]];

        yield 'negative weight' => [['weight' => -1]];

        yield 'negative maximum score' => [['maxScore' => -5]];
    }

    public function testUnknownEvaluationActionIsRejected(): void
    {
        $ctx = $this->bootstrap('unknown_action');

        $this->evaluationAction($ctx['client'], $ctx['course'], ['action' => 'explode']);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testEvaluationActionWithAnInvalidCsrfTokenCreatesNothing(): void
    {
        $ctx = $this->bootstrap('csrf');

        $this->evaluationAction($ctx['client'], $ctx['course'], [
            'action' => 'create',
            'categoryId' => $ctx['rootId'],
            'title' => 'Forged',
            'weight' => 1,
            'maxScore' => 10,
        ], '');

        $this->assertResponseStatusCodeSame(403);
        $this->assertNull($this->getEntityManager()->getRepository(GradebookEvaluation::class)->findOneBy(['title' => 'Forged']));
    }

    public function testStudentCannotManageEvaluations(): void
    {
        $ctx = $this->bootstrap('student');

        $this->post($this->client($ctx['student1']), '/api/gradebook/evaluations/action', $ctx['course'], [
            'action' => 'create',
            'categoryId' => $ctx['rootId'],
            'title' => 'Sneaky',
            'weight' => 1,
            'maxScore' => 10,
            'submittedCsrfToken' => 'x',
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testTeacherOfAnotherCourseCannotTouchAnEvaluationThroughTheirOwnCourse(): void
    {
        $ctx = $this->bootstrap('foreign');
        $evaluationId = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];

        $otherClient = $this->client($ctx['otherTeacher']);
        $this->initialize($otherClient, $ctx['otherCourse']);
        $this->evaluationAction($otherClient, $ctx['otherCourse'], ['action' => 'delete', 'evaluationId' => $evaluationId]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->evaluation($evaluationId), 'The evaluation of the other course must survive.');
    }

    public function testEvaluationLockingNeedsTheSettingAndOnlyAnAdministratorCanUnlock(): void
    {
        $ctx = $this->bootstrap('lock');
        $evaluationId = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];

        $this->evaluationAction($ctx['client'], $ctx['course'], ['action' => 'lock', 'evaluationId' => $evaluationId]);
        $this->assertResponseStatusCodeSame(400, 'Locking is off by default.');

        $this->setSetting('gradebook.gradebook_locking_enabled', 'true');
        $this->evaluationAction($ctx['client'], $ctx['course'], ['action' => 'lock', 'evaluationId' => $evaluationId]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(1, (int) $this->evaluation($evaluationId)->getLocked());

        $this->evaluationAction($ctx['client'], $ctx['course'], ['action' => 'unlock', 'evaluationId' => $evaluationId]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(1, (int) $this->evaluation($evaluationId)->getLocked());

        $this->evaluationAction($ctx['client'], $ctx['course'], [
            'action' => 'update',
            'evaluationId' => $evaluationId,
            'categoryId' => $ctx['rootId'],
            'title' => 'Edited while locked',
            'weight' => 1,
            'maxScore' => 10,
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('Midterm', $this->evaluation($evaluationId)->getTitle());
    }

    // ---------------------------------------------------------------- evaluation-results/action

    public function testTeacherSavesScoresAndTheEvaluationStatisticsFollow(): void
    {
        $ctx = $this->bootstrap('scores');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $s1 = (int) $ctx['student1']->getId();
        $s2 = (int) $ctx['student2']->getId();
        $this->setSetting('gradebook.allow_gradebook_stats', 'true');

        $this->assertSame([$s1 => null, $s2 => null], $this->scoresByUser($ctx['client'], $ctx['course'], $id));

        $this->resultAction($ctx['client'], $ctx['course'], $id, [
            'action' => 'save_scores',
            'scores' => [$s1 => 18, $s2 => 10],
        ]);

        $this->assertResponseIsSuccessful();
        $scores = $this->scoresByUser($ctx['client'], $ctx['course'], $id);
        $this->assertEquals(18, $scores[$s1]);
        $this->assertEquals(10, $scores[$s2]);
        $evaluation = $this->results($ctx['client'], $ctx['course'], $id)['evaluation'];
        $this->assertEquals(18, $evaluation['bestScore']);
        $this->assertEquals(14, $evaluation['averageScore']);
    }

    public function testSingleScoreCanBeSetThenDeletedAndAllScoresCanBeCleared(): void
    {
        $ctx = $this->bootstrap('single');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $s1 = (int) $ctx['student1']->getId();
        $s2 = (int) $ctx['student2']->getId();

        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'set_score', 'userId' => $s1, 'score' => 12]);
        $this->assertResponseIsSuccessful();
        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'set_score', 'userId' => $s2, 'score' => 7]);
        $this->assertEquals(12, $this->scoresByUser($ctx['client'], $ctx['course'], $id)[$s1]);

        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'delete_score', 'userId' => $s1]);
        $this->assertResponseIsSuccessful();
        $scores = $this->scoresByUser($ctx['client'], $ctx['course'], $id);
        $this->assertNull($scores[$s1]);
        $this->assertEquals(7, $scores[$s2], 'Deleting one learner score leaves the others.');

        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'delete_all']);
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $this->getEntityManager()->getRepository(GradebookResult::class)->count(['evaluation' => $id]));
    }

    public function testSavingTheChangedScoresLeavesTheOtherLearnersWithoutOneAndKeepsTheHistory(): void
    {
        $ctx = $this->bootstrap('changed');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $s1 = (int) $ctx['student1']->getId();
        $s2 = (int) $ctx['student2']->getId();
        foreach ([12, 15, 15] as $score) {
            $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'save_scores', 'scores' => [$s1 => $score, $s2 => null]]);
            $this->assertResponseIsSuccessful();
        }

        $scores = $this->scoresByUser($ctx['client'], $ctx['course'], $id);
        $this->assertEquals(15, $scores[$s1]);
        $this->assertNull($scores[$s2]);
        // Only the change from 12 to 15.
        $logs = $this->getEntityManager()->getRepository(GradebookResultLog::class)->findBy(['evaluation' => $id]);
        $this->assertCount(1, $logs);
        $this->assertEquals(12, $logs[0]->getScore());
    }

    public function testTheSelectedScoresAreDeleted(): void
    {
        $ctx = $this->bootstrap('selected');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $s1 = (int) $ctx['student1']->getId();
        $s2 = (int) $ctx['student2']->getId();
        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'save_scores', 'scores' => [$s1 => 12, $s2 => 7]]);

        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'delete_scores', 'userIds' => []]);
        $this->assertResponseStatusCodeSame(400);
        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'delete_scores', 'userIds' => [$s1, (int) $ctx['otherTeacher']->getId()]]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertEquals(12, $this->scoresByUser($ctx['client'], $ctx['course'], $id)[$s1]);

        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'delete_scores', 'userIds' => [$s1]]);
        $this->assertResponseIsSuccessful();
        $scores = $this->scoresByUser($ctx['client'], $ctx['course'], $id);
        $this->assertNull($scores[$s1]);
        $this->assertEquals(7, $scores[$s2]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidScores')]
    public function testInvalidScoresAreRejectedAndNothingIsStored(array $payload, int $status): void
    {
        $ctx = $this->bootstrap('bs'.dechex(crc32(serialize($payload))));
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $studentId = (int) $ctx['student1']->getId();
        $resolved = [];
        foreach ($payload as $key => $value) {
            if (\is_array($value)) {
                $value = array_combine(
                    array_map(static fn ($k) => '@student1' === $k ? $studentId : $k, array_keys($value)),
                    $value,
                );
            }
            $resolved[$key] = '@student1' === $value ? $studentId : $value;
        }
        $payload = $resolved;

        $this->resultAction($ctx['client'], $ctx['course'], $id, $payload);

        $this->assertResponseStatusCodeSame($status);
        $this->assertSame(0, $this->getEntityManager()->getRepository(GradebookResult::class)->count(['evaluation' => $id]));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function invalidScores(): iterable
    {
        yield 'score above the maximum' => [['action' => 'set_score', 'userId' => '@student1', 'score' => 21], 400];

        yield 'negative score' => [['action' => 'set_score', 'userId' => '@student1', 'score' => -1], 400];

        yield 'missing score' => [['action' => 'set_score', 'userId' => '@student1'], 400];

        yield 'non numeric score' => [['action' => 'save_scores', 'scores' => ['@student1' => 'abc']], 400];

        yield 'unknown action' => [['action' => 'explode'], 400];
    }

    public function testScoresAreRoundedToThePlatformNumberOfDecimalsWhichIsZeroByDefault(): void
    {
        $ctx = $this->bootstrap('rounding');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $s1 = (int) $ctx['student1']->getId();

        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'set_score', 'userId' => $s1, 'score' => 12.5]);

        $this->assertResponseIsSuccessful();
        $this->assertEquals(13, $this->scoresByUser($ctx['client'], $ctx['course'], $id)[$s1]);
    }

    public function testScoresAreRoundedToThePlatformNumberOfDecimals(): void
    {
        $ctx = $this->bootstrap('rounding');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $s1 = (int) $ctx['student1']->getId();
        $this->setSetting('gradebook.gradebook_number_decimals', '0');

        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'set_score', 'userId' => $s1, 'score' => 12.4]);

        $this->assertResponseIsSuccessful();
        $this->assertEquals(12, $this->scoresByUser($ctx['client'], $ctx['course'], $id)[$s1]);
    }

    public function testScoreForALearnerOutsideTheCourseIsRejected(): void
    {
        $ctx = $this->bootstrap('outsider_score');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];

        $this->resultAction($ctx['client'], $ctx['course'], $id, [
            'action' => 'set_score',
            'userId' => (int) $ctx['outsider']->getId(),
            'score' => 10,
        ]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->getEntityManager()->getRepository(GradebookResult::class)->count(['evaluation' => $id]));
    }

    public function testMultipleAttemptsAreRejectedUnlessThePlatformEnablesThem(): void
    {
        $ctx = $this->bootstrap('attempts');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $s1 = (int) $ctx['student1']->getId();

        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'add_attempt', 'userId' => $s1, 'score' => 5]);
        $this->assertResponseStatusCodeSame(400);

        $this->setSetting('gradebook.gradebook_multiple_evaluation_attempts', 'true');
        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'add_attempt', 'userId' => $s1, 'score' => 5, 'comment' => 'first']);
        $this->assertResponseIsSuccessful();
        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'add_attempt', 'userId' => $s1, 'score' => 15]);
        $this->assertResponseIsSuccessful();

        $row = $this->results($ctx['client'], $ctx['course'], $id)['results'];
        $row = array_values(array_filter($row, static fn (array $r): bool => $r['userId'] === $s1))[0];
        $this->assertCount(2, $row['attempts']);

        $attemptId = $row['attempts'][0]['id'];
        $this->resultAction($ctx['client'], $ctx['course'], $id, ['action' => 'delete_attempt', 'userId' => $s1, 'attemptId' => $attemptId]);
        $this->assertResponseIsSuccessful();
    }

    public function testResultActionWithAnInvalidCsrfTokenStoresNothing(): void
    {
        $ctx = $this->bootstrap('result_csrf');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];

        $this->resultAction($ctx['client'], $ctx['course'], $id, [
            'action' => 'set_score',
            'userId' => (int) $ctx['student1']->getId(),
            'score' => 10,
        ], 'forged');

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->getEntityManager()->getRepository(GradebookResult::class)->count(['evaluation' => $id]));
    }

    public function testStudentCannotGradeOrReadTheResultsOfAnEvaluation(): void
    {
        $ctx = $this->bootstrap('student_results');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $student = $this->client($ctx['student1']);

        $this->results($student, $ctx['course'], $id);
        $this->assertResponseStatusCodeSame(403);

        $this->post($student, '/api/gradebook/evaluation-results/action', $ctx['course'], [
            'action' => 'set_score',
            'evaluationId' => $id,
            'userId' => (int) $ctx['student1']->getId(),
            'score' => 20,
            'submittedCsrfToken' => 'x',
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testResultsOfAnEvaluationOfAnotherCourseAreNotReadable(): void
    {
        $ctx = $this->bootstrap('foreign_results');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $otherClient = $this->client($ctx['otherTeacher']);
        $this->initialize($otherClient, $ctx['otherCourse']);

        $this->results($otherClient, $ctx['otherCourse'], $id);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testALockedEvaluationCannotBeGradedByItsTeacher(): void
    {
        $ctx = $this->bootstrap('locked_grades');
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $em = $this->getEntityManager();
        $em->getRepository(GradebookEvaluation::class)->find($id)->setLocked(1);
        $em->flush();

        $report = $this->results($ctx['client'], $ctx['course'], $id);

        $this->assertResponseIsSuccessful();
        $this->assertFalse($report['canManage']);
        $this->assertSame('', $report['csrfToken'], 'No grading token is issued for a locked evaluation.');

        $this->resultAction($ctx['client'], $ctx['course'], $id, [
            'action' => 'set_score',
            'userId' => (int) $ctx['student1']->getId(),
            'score' => 10,
        ], $report['csrfToken']);
        $this->assertResponseStatusCodeSame(403);
    }

    // ---------------------------------------------------------------- evaluation-statistics

    /**
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function statisticsContext(string $suffix, bool $withRanges = true): array
    {
        $ctx = $this->bootstrap($suffix);
        $id = $this->createEvaluation($ctx['client'], $ctx['course'], $ctx['rootId'])['evaluationId'];
        $this->resultAction($ctx['client'], $ctx['course'], $id, [
            'action' => 'save_scores',
            // Out of 20: 0.4 and 0.5 and 0.75 of the maximum.
            'scores' => [(int) $ctx['student1']->getId() => 8, (int) $ctx['student2']->getId() => 10],
        ]);
        $this->assertResponseIsSuccessful();

        if ($withRanges) {
            $this->setSetting('gradebook.gradebook_score_display_custom', 'true');
            $em = $this->getEntityManager();
            $root = $em->getRepository(GradebookCategory::class)->find($ctx['rootId']);
            foreach ([50 => 'Fail', 100 => 'Pass'] as $score => $label) {
                $em->persist(
                    (new GradebookScoreDisplay())->setScore((float) $score)->setDisplay($label)->setCategory($root)->setScoreColorPercent(0)
                );
            }
            $em->flush();
        }

        return [$ctx, $id];
    }

    public function testStatisticsCountEachResultInItsScoreRange(): void
    {
        [$ctx, $id] = $this->statisticsContext('stats');

        $data = $this->get($ctx['client'], '/api/gradebook/evaluation-statistics', $ctx['course'], ['evaluationId' => $id]);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['customEnabled']);
        $this->assertSame(2, $data['resultCount']);
        $counts = array_column($data['rows'], 'count', 'label');
        // 8/20 = 0.4 is below the 50% boundary; 10/20 = 0.5 is not (upper limit excluded).
        $this->assertSame(['Fail' => 1, 'Pass' => 1], $counts);
        $this->assertSame($id, $data['evaluation']['id']);
        $this->assertEquals(20, $data['evaluation']['maxScore']);
        $this->assertEquals(9, $data['evaluation']['averageScore']);

        // The list of results names each score with the same ranges.
        $results = $this->results($ctx['client'], $ctx['course'], $id)['results'];
        $this->assertEquals([40, 50], array_column($results, 'percentage'));
        $this->assertSame(['Fail', 'Pass'], array_column($results, 'ranking'));
    }

    public function testStatisticsStayEmptyWhenCustomScoreDisplayIsOff(): void
    {
        [$ctx, $id] = $this->statisticsContext('stats_off', false);

        $data = $this->get($ctx['client'], '/api/gradebook/evaluation-statistics', $ctx['course'], ['evaluationId' => $id]);

        $this->assertResponseIsSuccessful();
        $this->assertFalse($data['customEnabled']);
        $this->assertSame([], $data['rows']);
    }

    public function testStatisticsAreForTeachersOnly(): void
    {
        [$ctx, $id] = $this->statisticsContext('stats_student');

        $this->get($this->client($ctx['student1']), '/api/gradebook/evaluation-statistics', $ctx['course'], ['evaluationId' => $id]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testStatisticsNeedAnEvaluationThatBelongsToTheCourse(): void
    {
        [$ctx, $id] = $this->statisticsContext('stats_scope');

        $this->get($ctx['client'], '/api/gradebook/evaluation-statistics', $ctx['course']);
        $this->assertResponseStatusCodeSame(400, 'The evaluation id is required.');

        $this->get($ctx['client'], '/api/gradebook/evaluation-statistics', $ctx['course'], ['evaluationId' => 999999999]);
        $this->assertResponseStatusCodeSame(404);

        $otherClient = $this->client($ctx['otherTeacher']);
        $this->initialize($otherClient, $ctx['otherCourse']);
        $this->get($otherClient, '/api/gradebook/evaluation-statistics', $ctx['otherCourse'], ['evaluationId' => $id]);
        $this->assertResponseStatusCodeSame(403);
    }
}
