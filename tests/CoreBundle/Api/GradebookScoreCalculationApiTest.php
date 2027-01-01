<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * What a learner's total is worth decides certificates and pass/fail, so these tests feed known
 * scores through the report endpoint and pin the arithmetic: weights of sub-categories and
 * evaluations, the two calculation modes, and which exercise attempt counts.
 */
final class GradebookScoreCalculationApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    private const TYPE_EXERCISE = 1;

    /**
     * @return array{course: Course, teacher: User, s1: User, s2: User, s3: User, client: Client, rootId: int}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Calc '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('gb_calc_teacher_'.$suffix);
        $s1 = $this->createUser('gb_calc_s1_'.$suffix);
        $s2 = $this->createUser('gb_calc_s2_'.$suffix);
        $s3 = $this->createUser('gb_calc_s3_'.$suffix);
        $course->addUserAsTeacher($teacher);
        foreach ([$s1, $s2, $s3] as $student) {
            $course->addUserAsStudent($student);
        }
        $courseRepo->update($course);

        $client = $this->gbClient($teacher);
        $rootId = $this->gbInitialize($client, $course);

        return compact('course', 'teacher', 's1', 's2', 's3', 'client', 'rootId');
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function category(array $ctx, array $payload): array
    {
        $token = $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['csrfToken'];

        return $this->gbPost($ctx['client'], '/api/gradebook/categories/action', $ctx['course'], $payload + ['submittedCsrfToken' => $token]);
    }

    /**
     * @param array<string, mixed>  $ctx
     * @param array<int, int|float> $scores user id => score
     */
    private function evaluation(array $ctx, int $categoryId, string $title, float $weight, float $max, array $scores): int
    {
        $evaluationId = $this->gbPost($ctx['client'], '/api/gradebook/evaluations/action', $ctx['course'], [
            'action' => 'create',
            'categoryId' => $categoryId,
            'title' => $title,
            'weight' => $weight,
            'maxScore' => $max,
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['evaluationCsrfToken'],
        ])['evaluationId'];
        $this->assertResponseIsSuccessful();
        $this->gbPost($ctx['client'], '/api/gradebook/evaluation-results/action', $ctx['course'], [
            'action' => 'save_scores',
            'evaluationId' => $evaluationId,
            'scores' => $scores,
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/evaluation-results', $ctx['course'], ['evaluationId' => $evaluationId])['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        return $evaluationId;
    }

    /**
     * @param array<string, mixed> $ctx
     *
     * @return array<string, float|null> username => total percentage
     */
    private function totals(array $ctx): array
    {
        $totals = [];
        foreach ($this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'])['rows'] as $row) {
            $totals[$row['user']['username']] = $row['total']['percentage'] ?? null;
        }

        return $totals;
    }

    public function testSubCategoriesAndEvaluationsAreCombinedByTheirWeights(): void
    {
        $ctx = $this->bootstrap('weights');
        $unit = $this->category($ctx, ['action' => 'create', 'title' => 'Unit', 'weight' => 50])['categoryId'];
        $this->assertResponseIsSuccessful();
        $s1 = (int) $ctx['s1']->getId();
        $s2 = (int) $ctx['s2']->getId();
        // Root: an evaluation worth 50. Unit (worth 50): an evaluation worth 100 inside it.
        $this->evaluation($ctx, $ctx['rootId'], 'Midterm', 50, 20, [$s1 => 10, $s2 => 20]);
        $this->evaluation($ctx, $unit, 'Unit test', 100, 10, [$s1 => 10, $s2 => 2]);

        $totals = $this->totals($ctx);

        // s1: 50% of 50 + 100% of 50 = 75. s2: 100% of 50 + 20% of 50 = 60.
        $this->assertEquals(75.0, $totals[$ctx['s1']->getUsername()]);
        $this->assertEquals(60.0, $totals[$ctx['s2']->getUsername()]);
        $this->assertArrayHasKey($ctx['s3']->getUsername(), $totals, 'A learner without results is still listed.');
        $this->assertNotEquals(75.0, $totals[$ctx['s3']->getUsername()]);
    }

    public function testAHiddenSubCategoryCountsForTeachersButNotForTheLearner(): void
    {
        $ctx = $this->bootstrap('hidden');
        $unit = $this->category($ctx, ['action' => 'create', 'title' => 'Draft unit', 'weight' => 50])['categoryId'];
        $s1 = (int) $ctx['s1']->getId();
        $this->evaluation($ctx, $ctx['rootId'], 'Midterm', 50, 20, [$s1 => 20]);
        $this->evaluation($ctx, $unit, 'Draft test', 100, 10, [$s1 => 0]);
        $learner = $this->gbClient($ctx['s1']);
        $own = fn (): float => $this->gbGet($learner, '/api/gradebook/learner-report', $ctx['course'], ['userId' => $s1])['total']['percentage'];
        $this->assertEquals(50.0, $own(), 'The unit drags the total down while it is visible.');

        $this->category($ctx, ['action' => 'update', 'categoryId' => $unit, 'title' => 'Draft unit', 'weight' => 50, 'visible' => false]);
        $this->assertResponseIsSuccessful();

        $this->assertEquals(100.0, $own(), 'Once hidden it no longer counts for the learner.');
        $this->assertEquals(50.0, $this->totals($ctx)[$ctx['s1']->getUsername()], 'The teacher still sees the full picture.');
    }

    public function testPointsSumModeAddsWeightedPointsAgainstOneHundred(): void
    {
        $ctx = $this->bootstrap('points');
        $s1 = (int) $ctx['s1']->getId();
        $this->evaluation($ctx, $ctx['rootId'], 'Quiz A', 40, 10, [$s1 => 10]);
        $this->evaluation($ctx, $ctx['rootId'], 'Quiz B', 20, 10, [$s1 => 5]);
        $this->assertEquals(83.33, round($this->totals($ctx)[$ctx['s1']->getUsername()], 2), 'Weighted average: (40 + 10) / 60.');

        $this->category($ctx, ['action' => 'update', 'categoryId' => $ctx['rootId'], 'title' => 'Gradebook', 'calculationMode' => 'points_sum']);
        $this->assertResponseIsSuccessful();

        $this->assertEquals(50.0, $this->totals($ctx)[$ctx['s1']->getUsername()], 'Points sum: (40 + 10) against 100.');
    }

    public function testAnUnknownCalculationModeIsRejected(): void
    {
        $ctx = $this->bootstrap('badmode');

        $this->category($ctx, ['action' => 'update', 'categoryId' => $ctx['rootId'], 'title' => 'Gradebook', 'calculationMode' => 'median']);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testAnExerciseLinkUsesTheLatestCompletedAttempt(): void
    {
        $ctx = $this->bootstrap('exercise');
        $s1 = (int) $ctx['s1']->getId();
        $this->evaluation($ctx, $ctx['rootId'], 'Midterm', 50, 20, [$s1 => 20]);
        $quiz = $this->createQuiz($ctx);
        $this->gbPost($ctx['client'], '/api/gradebook/links/action', $ctx['course'], [
            'action' => 'create',
            'categoryId' => $ctx['rootId'],
            'type' => self::TYPE_EXERCISE,
            'refId' => $quiz->getIid(),
            'weight' => 50,
            'minScore' => 0,
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['linkCsrfToken'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertEquals(50.0, $this->totals($ctx)[$ctx['s1']->getUsername()], 'No attempt yet: the exercise counts as zero.');

        $this->attempt($ctx['s1'], $quiz, 4, 10, 'completed', '2026-01-01 10:00:00');
        $this->attempt($ctx['s1'], $quiz, 8, 10, 'completed', '2026-01-02 10:00:00');
        $this->attempt($ctx['s1'], $quiz, 10, 10, 'incomplete', '2026-01-03 10:00:00');

        // (100% of 50 + 80% of 50) / 100: the newest completed attempt, not the best and not the unfinished one.
        $this->assertEquals(90.0, $this->totals($ctx)[$ctx['s1']->getUsername()]);
        $this->assertEquals(0.0, $this->totals($ctx)[$ctx['s2']->getUsername()], 'A learner without results or attempts is not affected.');
    }

    public function testTheStoredFiguresOfATestFollowItsAttemptsOnceTheTeacherGeneratesThem(): void
    {
        $this->gbSetSetting('gradebook.allow_gradebook_stats', 'true');
        $ctx = $this->bootstrap('stats');
        $s1 = (int) $ctx['s1']->getId();
        $quiz = $this->createQuiz($ctx);
        $linkId = $this->link($ctx, $quiz, $ctx['rootId']);
        $unitId = $this->category($ctx, ['action' => 'create', 'title' => 'Unit', 'weight' => 0])['categoryId'];
        $sameTestId = $this->link($ctx, $quiz, $unitId);
        $this->attempt($ctx['s1'], $quiz, 4, 10, 'completed', '2026-01-01 10:00:00');
        $this->attempt($ctx['s1'], $quiz, 8, 10, 'completed', '2026-01-02 10:00:00');
        $this->attempt($ctx['s2'], $quiz, 4, 10, 'completed', '2026-01-02 10:00:00');
        $this->attempt($ctx['s2'], $quiz, 10, 10, 'incomplete', '2026-01-03 10:00:00');
        $this->attempt($ctx['teacher'], $quiz, 10, 10, 'completed', '2026-01-03 10:00:00');

        $this->generateStatistics($ctx['client'], $ctx, 'links', ['linkId' => $linkId]);
        $this->assertResponseIsSuccessful();

        $em = $this->getEntityManager();
        $em->clear();
        foreach ([$linkId, $sameTestId] as $id) {
            $link = $em->getRepository(GradebookLink::class)->find($id);
            $this->assertEquals([$s1 => 8, (int) $ctx['s2']->getId() => 4], $link->getUserScoreList(), 'Only learners of the course, with their newest finished attempt.');
            $this->assertEquals(8, $link->getBestScore());
            $this->assertEquals(4, $link->getAverageScore(), 'The three learners of the course count.');
            $this->assertEquals(10, $link->getScoreWeight());
        }
        $this->assertEquals(80.0, $this->totals($ctx)[$ctx['s1']->getUsername()], 'The Gradebook reads the stored figures.');
    }

    public function testTheStoredFiguresOfAnEvaluationCanBeGeneratedAgain(): void
    {
        $this->gbSetSetting('gradebook.allow_gradebook_stats', 'false');
        $ctx = $this->bootstrap('evalstats');
        $s1 = (int) $ctx['s1']->getId();
        $id = $this->evaluation($ctx, $ctx['rootId'], 'Midterm', 50, 20, [$s1 => 15, (int) $ctx['s2']->getId() => 5]);
        $this->generateStatistics($ctx['client'], $ctx, 'evaluations', ['evaluationId' => $id]);
        $this->assertResponseStatusCodeSame(400, 'There is nothing to generate while the platform does not store the figures.');

        $this->gbSetSetting('gradebook.allow_gradebook_stats', 'true');
        $this->generateStatistics($ctx['client'], $ctx, 'evaluations', ['evaluationId' => $id]);
        $this->assertResponseIsSuccessful();
        $em = $this->getEntityManager();
        $em->clear();
        $evaluation = $em->getRepository(GradebookEvaluation::class)->find($id);
        $this->assertEquals(15, $evaluation->getBestScore());
        $this->assertEquals(10, $evaluation->getAverageScore());
        $this->assertEquals(15, $evaluation->getUserScoreList()[$s1]);

        $this->generateStatistics($this->gbClient($ctx['s1']), $ctx, 'evaluations', ['evaluationId' => $id]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testTheScoreModelOfTheCourseSetsTheMaximumOfItsEvaluations(): void
    {
        $this->gbSetSetting('gradebook.allow_gradebook_stats', 'false');
        $this->gbSetSetting('exercise.score_grade_model', (string) json_encode(['models' => [[
            'id' => 1,
            'name' => 'Model',
            'score_list' => [
                ['name' => 'Low', 'css_class' => 'btn-danger', 'min' => 0, 'max' => 50, 'score_to_qualify' => 0],
                ['name' => 'High', 'css_class' => 'btn-success', 'min' => 51, 'max' => 60, 'score_to_qualify' => 60],
            ],
        ]]]));
        $ctx = $this->bootstrap('model');
        $id = $this->evaluation($ctx, $ctx['rootId'], 'Midterm', 50, 20, []);

        $this->assertEquals(60, $this->getEntityManager()->getRepository(GradebookEvaluation::class)->find($id)->getMax());
        $settings = $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['settings'];
        $this->assertEquals(60, $settings['scoreModelMax']);
        $this->assertSame(['Low', 'High'], array_column($settings['scoreModelLevels'], 'label'));
        $this->assertEquals([0, 60], array_column($settings['scoreModelLevels'], 'percentage'));
        $this->gbSetSetting('exercise.score_grade_model', '');
    }

    public function testALearnerIsComparedWithTheGroupUnlessThePlatformHidesIt(): void
    {
        $this->defaultSettings();
        $this->gbSetSetting('gradebook.gradebook_detailed_admin_view', 'true');
        $ctx = $this->bootstrap('summary');
        $this->evaluation($ctx, $ctx['rootId'], 'Midterm', 100, 20, [
            (int) $ctx['s1']->getId() => 20,
            (int) $ctx['s2']->getId() => 10,
        ]);
        $learner = $this->gbClient($ctx['s2']);

        $summary = $this->gbGet($learner, '/api/gradebook/learner-summary', $ctx['course']);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['Midterm'], $summary['chart']['labels']);
        $this->assertEquals([50], $summary['chart']['mine']);
        $this->assertEquals([75], $summary['chart']['average']);
        $this->assertSame(2, $summary['totalStats']['ranking']['position']);

        $this->gbSetSetting('gradebook.gradebook_hide_graph', 'true');
        $summary = $this->gbGet($learner, '/api/gradebook/learner-summary', $ctx['course']);
        $this->assertNull($summary['chart'] ?? null);
        $this->assertNotNull($summary['totalStats']);

        $this->gbSetSetting('gradebook.gradebook_hide_table', 'true');
        $summary = $this->gbGet($learner, '/api/gradebook/learner-summary', $ctx['course']);
        $this->assertNull($summary['totalStats'] ?? null);

        $this->defaultSettings();
        $summary = $this->gbGet($ctx['client'], '/api/gradebook/learner-summary', $ctx['course']);
        $this->assertNull($summary['chart'] ?? null, 'The comparison is about the current learner.');
    }

    public function testALearnerSeesTheLevelAndTheRangeOfTheirScores(): void
    {
        $this->defaultSettings();
        $ctx = $this->bootstrap('levels');
        $token = fn (): string => $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['evaluationCsrfToken'];
        $s1 = (int) $ctx['s1']->getId();
        $id = $this->evaluation($ctx, $ctx['rootId'], 'Midterm', 100, 100, [$s1 => 30]);
        $this->gbPost($ctx['client'], '/api/gradebook/evaluations/action', $ctx['course'], [
            'action' => 'update',
            'evaluationId' => $id,
            'categoryId' => $ctx['rootId'],
            'title' => 'Midterm',
            'weight' => 100,
            'maxScore' => 100,
            'minScore' => 50,
            'submittedCsrfToken' => $token(),
        ]);
        $this->assertResponseIsSuccessful();
        $this->gbSetSetting('exercise.score_grade_model', (string) json_encode(['models' => [[
            'id' => 1,
            'name' => 'Model',
            'score_list' => [
                ['name' => 'Low', 'css_class' => 'btn-danger', 'min' => 0, 'max' => 50, 'score_to_qualify' => 0],
                ['name' => 'High', 'css_class' => 'btn-success', 'min' => 51, 'max' => 100, 'score_to_qualify' => 60],
            ],
        ]]]));
        $learner = $this->gbClient($ctx['s1']);

        $overview = $this->gbGet($learner, '/api/gradebook/overview', $ctx['course']);
        $this->assertTrue($overview['items'][0]['belowMinimum']);
        $this->assertSame('Low', $overview['items'][0]['scoreLevel']['label']);
        $this->assertSame('Low', $overview['scoreSummary']['scoreLevel']['label']);

        $this->gbSetSetting('exercise.exercise_score_format', '1');
        $overview = $this->gbGet($learner, '/api/gradebook/overview', $ctx['course']);
        $this->assertNull($overview['items'][0]['scoreLevel'], 'The score format of the platform wins over the model.');
        $this->defaultSettings();
    }

    /**
     * Another test class may have left its own values in the cache of the settings.
     */
    private function defaultSettings(): void
    {
        foreach ([
            'gradebook.allow_gradebook_stats' => 'false',
            'gradebook.gradebook_detailed_admin_view' => 'false',
            'gradebook.gradebook_hide_graph' => 'false',
            'gradebook.gradebook_hide_table' => 'false',
            'gradebook.gradebook_use_exercise_score_settings_in_categories' => 'false',
            'gradebook.gradebook_use_exercise_score_settings_in_total' => 'false',
            'exercise.score_grade_model' => '',
            'exercise.exercise_score_format' => '0',
        ] as $name => $value) {
            $this->gbSetSetting($name, $value);
        }
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<string, int>   $payload
     */
    private function generateStatistics(Client $client, array $ctx, string $kind, array $payload): void
    {
        $overview = $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course']);
        $this->gbPost($client, '/api/gradebook/'.$kind.'/action', $ctx['course'], $payload + [
            'action' => 'generate_stats',
            'submittedCsrfToken' => $overview['links' === $kind ? 'linkCsrfToken' : 'evaluationCsrfToken'],
        ]);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function link(array $ctx, CQuiz $quiz, int $categoryId): int
    {
        $linkId = $this->gbPost($ctx['client'], '/api/gradebook/links/action', $ctx['course'], [
            'action' => 'create',
            'categoryId' => $categoryId,
            'type' => self::TYPE_EXERCISE,
            'refId' => $quiz->getIid(),
            'weight' => 50,
            'minScore' => 0,
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['linkCsrfToken'],
        ])['linkId'];
        $this->assertResponseIsSuccessful();

        return $linkId;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function createQuiz(array $ctx): CQuiz
    {
        /** @var CQuizRepository $repo */
        $repo = self::getContainer()->get(CQuizRepository::class);
        $course = $this->getCourse($ctx['course']->getId());
        $quiz = (new CQuiz())
            ->setTitle('Calc quiz')
            ->setParent($course)
            ->setCreator($this->getUser($ctx['teacher']->getUsername()))
            ->addCourseLink($course)
        ;
        $repo->create($quiz);

        return $quiz;
    }

    private function attempt(User $learner, CQuiz $quiz, float $score, float $max, string $status, string $date): void
    {
        $em = $this->getEntityManager();
        $attempt = (new TrackEExercise())
            ->setUser($this->getUser($learner->getUsername()))
            ->setCourse($em->getRepository(Course::class)->find($quiz->getFirstResourceLink()->getCourse()->getId()))
            ->setQuiz($em->getRepository(CQuiz::class)->find($quiz->getIid()))
            ->setStatus($status)
            ->setScore($score)
            ->setMaxScore($max)
            ->setExeDate(new DateTime($date))
            ->setDataTracking('')
            ->setUserIp('127.0.0.1')
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
        ;
        $em->persist($attempt);
        $em->flush();
    }
}
