<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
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
