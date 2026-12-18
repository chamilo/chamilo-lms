<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * With the detailed view on, a learner sees where they stand: their rank in the course, the best
 * result and the class average of each item. A wrong rank or an average that includes people who
 * never took the test would mislead them, so the figures are pinned with known scores.
 */
final class GradebookLearnerStatisticsApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    /**
     * s1 scores 20, s2 and s3 score 10 (a tie), s4 took nothing. The evaluation is out of 20.
     *
     * @return array{course: Course, teacher: User, s1: User, s2: User, s3: User, s4: User, client: Client, rootId: int, unitId: int}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Stat '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('gb_stat_teacher_'.$suffix);
        $students = [];
        foreach (['s1', 's2', 's3', 's4'] as $name) {
            $students[$name] = $this->createUser('gb_stat_'.$name.'_'.$suffix);
            $course->addUserAsStudent($students[$name]);
        }
        $course->addUserAsTeacher($teacher);
        $courseRepo->update($course);

        $client = $this->gbClient($teacher);
        $rootId = $this->gbInitialize($client, $course);
        $token = fn (): string => $this->gbGet($client, '/api/gradebook/overview', $course)['csrfToken'];
        $unitId = $this->gbPost($client, '/api/gradebook/categories/action', $course, [
            'action' => 'create',
            'title' => 'Unit',
            'weight' => 50,
            'submittedCsrfToken' => $token(),
        ])['categoryId'];
        $evaluationId = $this->gbPost($client, '/api/gradebook/evaluations/action', $course, [
            'action' => 'create',
            'categoryId' => $rootId,
            'title' => 'Midterm',
            'weight' => 50,
            'maxScore' => 20,
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/overview', $course)['evaluationCsrfToken'],
        ])['evaluationId'];
        $this->gbPost($client, '/api/gradebook/evaluation-results/action', $course, [
            'action' => 'save_scores',
            'evaluationId' => $evaluationId,
            'scores' => [
                (int) $students['s1']->getId() => 20,
                (int) $students['s2']->getId() => 10,
                (int) $students['s3']->getId() => 10,
            ],
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/evaluation-results', $course, ['evaluationId' => $evaluationId])['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();
        $unitEvaluationId = $this->gbPost($client, '/api/gradebook/evaluations/action', $course, [
            'action' => 'create',
            'categoryId' => $unitId,
            'title' => 'Unit test',
            'weight' => 100,
            'maxScore' => 10,
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/overview', $course)['evaluationCsrfToken'],
        ])['evaluationId'];
        $this->gbPost($client, '/api/gradebook/evaluation-results/action', $course, [
            'action' => 'save_scores',
            'evaluationId' => $unitEvaluationId,
            'scores' => [(int) $students['s2']->getId() => 8, (int) $students['s3']->getId() => 4],
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/evaluation-results', $course, ['evaluationId' => $unitEvaluationId])['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        return $students + compact('course', 'teacher', 'client', 'rootId', 'unitId');
    }

    /**
     * @param array<string, mixed> $ctx
     *
     * @return list<array<string, mixed>>
     */
    private function itemsSeenBy(array $ctx, User $learner, ?int $categoryId = null): array
    {
        $extra = null === $categoryId ? [] : ['categoryId' => $categoryId];

        return $this->gbGet($this->gbClient($learner), '/api/gradebook/overview', $ctx['course'], $extra)['items'];
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>
     */
    private function item(array $items, string $title): array
    {
        $found = array_values(array_filter($items, static fn (array $i): bool => $title === ($i['title'] ?? null)));
        $this->assertCount(1, $found, 'Item '.$title);

        return $found[0];
    }

    public function testALearnerSeesRankBestResultAndAverageOfAnEvaluationWhenTheDetailedViewIsOn(): void
    {
        $ctx = $this->bootstrap('on');
        $this->gbSetSetting('gradebook.gradebook_detailed_admin_view', 'true');

        $stats = $this->item($this->itemsSeenBy($ctx, $ctx['s2']), 'Midterm')['stats'];

        $this->assertSame(['position' => 2, 'total' => 4], $stats['ranking'], 'Second place behind the 20, with 4 learners in the course.');
        $this->assertEquals(20.0, $stats['best']['score']);
        $this->assertEquals(13.33, round($stats['average']['score'], 2), 'The average is over the three learners who have a result: (20 + 10 + 10) / 3.');
    }

    public function testLearnersWithTheSameScoreShareTheirRank(): void
    {
        $ctx = $this->bootstrap('ties');
        $this->gbSetSetting('gradebook.gradebook_detailed_admin_view', 'true');

        $second = $this->item($this->itemsSeenBy($ctx, $ctx['s2']), 'Midterm')['stats']['ranking']['position'];
        $third = $this->item($this->itemsSeenBy($ctx, $ctx['s3']), 'Midterm')['stats']['ranking']['position'];
        $first = $this->item($this->itemsSeenBy($ctx, $ctx['s1']), 'Midterm')['stats']['ranking']['position'];
        $last = $this->item($this->itemsSeenBy($ctx, $ctx['s4']), 'Midterm')['stats']['ranking']['position'];

        $this->assertSame([1, 2, 2, 4], [$first, $second, $third, $last], 'A tie shares a position and the next one is skipped.');
    }

    public function testSubCategoriesCarryTheirOwnStatistics(): void
    {
        $ctx = $this->bootstrap('category');
        $this->gbSetSetting('gradebook.gradebook_detailed_admin_view', 'true');

        $unit = $this->item($this->itemsSeenBy($ctx, $ctx['s2']), 'Unit');

        $this->assertSame('category', $unit['kind']);
        $this->assertEquals(80.0, $unit['percentage'], 'The learner\'s own result: 8 out of 10.');
        $this->assertSame(1, $unit['stats']['ranking']['position'], 'Ahead of the learner who scored 4.');
        $this->assertEquals(60.0, round($unit['stats']['average']['percentage'], 1), 'Average of 80% and 40%.');
    }

    public function testNoStatisticsAreShownWhenTheDetailedViewIsOff(): void
    {
        $ctx = $this->bootstrap('off');

        $item = $this->item($this->itemsSeenBy($ctx, $ctx['s2']), 'Midterm');

        $this->assertArrayNotHasKey('stats', $item, 'A learner must not see the others by default.');
        $this->assertEquals(50.0, $item['percentage']);
    }

    public function testTeachersAndNonRankedLearnersDoNotGetPersonalStatistics(): void
    {
        $ctx = $this->bootstrap('teacher');
        $this->gbSetSetting('gradebook.gradebook_detailed_admin_view', 'true');

        $teacherItems = $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['items'];

        $this->assertArrayNotHasKey('stats', $this->item($teacherItems, 'Midterm'), 'Statistics are the learner\'s view, not the teacher\'s.');
    }
}
