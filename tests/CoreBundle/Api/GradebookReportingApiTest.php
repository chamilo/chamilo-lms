<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\GradebookComment;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelItem;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What teachers and learners read out of a gradebook (reports, history, badges, skills) and the small
 * settings they can save there (score ranges, comments, skill validation).
 *
 * The numbers shown here decide grades and certificates, so the tests pin the arithmetic on a known
 * set of scores, and that a learner only ever reaches their own figures.
 */
final class GradebookReportingApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    /**
     * Course with a gradebook holding one evaluation (out of 20, worth 100) where s1 scored 15 and s2 scored 10.
     *
     * @return array{course: Course, otherCourse: Course, teacher: User, otherTeacher: User, s1: User, s2: User, outsider: User, client: Client, rootId: int, evaluationId: int}
     */
    private function bootstrap(string $suffix, bool $withGradebook = true): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Rep '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $otherCourse = $this->createCourse('Gb Rep Other '.$suffix);
        $otherCourse->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('gb_rep_teacher_'.$suffix);
        $otherTeacher = $this->createUser('gb_rep_other_teacher_'.$suffix);
        $s1 = $this->createUser('gb_rep_s1_'.$suffix);
        $s2 = $this->createUser('gb_rep_s2_'.$suffix);
        $outsider = $this->createUser('gb_rep_outsider_'.$suffix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($s1);
        $course->addUserAsStudent($s2);
        $otherCourse->addUserAsTeacher($otherTeacher);
        $otherCourse->addUserAsStudent($outsider);
        $courseRepo->update($course);
        $courseRepo->update($otherCourse);

        $client = $this->gbClient($teacher);
        $rootId = 0;
        $evaluationId = 0;
        if ($withGradebook) {
            $rootId = $this->gbInitialize($client, $course);
            $evaluationId = $this->gbPost($client, '/api/gradebook/evaluations/action', $course, [
                'action' => 'create',
                'categoryId' => $rootId,
                'title' => 'Midterm',
                'weight' => 100,
                'maxScore' => 20,
                'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/overview', $course)['evaluationCsrfToken'],
            ])['evaluationId'];
            $this->gbPost($client, '/api/gradebook/evaluation-results/action', $course, [
                'action' => 'save_scores',
                'evaluationId' => $evaluationId,
                'scores' => [(int) $s1->getId() => 15, (int) $s2->getId() => 10],
                'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/evaluation-results', $course, ['evaluationId' => $evaluationId])['csrfToken'],
            ]);
            $this->assertResponseIsSuccessful();
        }

        return [
            'course' => $course,
            'otherCourse' => $otherCourse,
            'teacher' => $teacher,
            'otherTeacher' => $otherTeacher,
            's1' => $s1,
            's2' => $s2,
            'outsider' => $outsider,
            'client' => $client,
            'rootId' => $rootId,
            'evaluationId' => $evaluationId,
        ];
    }

    private function createQuizIn(Course $course, User $creator, string $title): CQuiz
    {
        /** @var CQuizRepository $repo */
        $repo = self::getContainer()->get(CQuizRepository::class);
        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setParent($this->getCourse($course->getId()))
            ->setCreator($this->getUser($creator->getUsername()))
            ->addCourseLink($this->getCourse($course->getId()))
        ;
        $repo->create($quiz);

        return $quiz;
    }

    // ---------------------------------------------------------------- report

    public function testReportShowsEachLearnerScoreAsAPercentageOfTheMaximum(): void
    {
        $ctx = $this->bootstrap('report');

        $data = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course']);

        $this->assertResponseIsSuccessful();
        $this->assertSame(2, $data['totalItems']);
        $this->assertCount(1, $data['columns']);
        $key = 'evaluation:'.$ctx['evaluationId'];
        $this->assertSame($key, $data['columns'][0]['key']);
        $percentages = [];
        foreach ($data['rows'] as $row) {
            $percentages[$row['user']['username']] = [$row['scores'][$key]['percentage'], $row['total']['percentage']];
        }
        $this->assertEquals([
            $ctx['s1']->getUsername() => [75.0, 75.0],
            $ctx['s2']->getUsername() => [50.0, 50.0],
        ], $percentages);
    }

    public function testReportIsPagedSortedAndSearchable(): void
    {
        $ctx = $this->bootstrap('paging');
        $s1 = $ctx['s1']->getUsername();
        $s2 = $ctx['s2']->getUsername();

        $second = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'], ['itemsPerPage' => 1, 'page' => 2, 'sortBy' => 'username']);
        $this->assertSame(2, $second['totalItems']);
        $this->assertSame([$s2], array_column(array_column($second['rows'], 'user'), 'username'));

        $descending = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'], ['itemsPerPage' => 1, 'sortBy' => 'username', 'sortDirection' => 'desc']);
        $this->assertSame([$s2], array_column(array_column($descending['rows'], 'user'), 'username'));

        $found = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'], ['search' => strtoupper($s1)]);
        $this->assertSame(1, $found['totalItems'], 'The search ignores case.');
        $this->assertSame([$s1], array_column(array_column($found['rows'], 'user'), 'username'));
    }

    /**
     * The gradebook of bootstrap() with a category "Unit 1" (weight 40) where s1 scored 5 of 10 in "Oral".
     *
     * @param array<string, mixed> $ctx
     *
     * @return array{categoryId: int, oralId: int}
     */
    private function addUnit(array $ctx): array
    {
        $overview = $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course']);
        $categoryId = $this->gbPost($ctx['client'], '/api/gradebook/categories/action', $ctx['course'], [
            'action' => 'create',
            'title' => 'Unit 1',
            'weight' => 40,
            'visible' => true,
            'submittedCsrfToken' => $overview['csrfToken'],
        ])['categoryId'];
        $this->assertResponseIsSuccessful();
        $oralId = $this->gbPost($ctx['client'], '/api/gradebook/evaluations/action', $ctx['course'], [
            'action' => 'create',
            'categoryId' => $categoryId,
            'title' => 'Oral',
            'weight' => 100,
            'maxScore' => 10,
            'submittedCsrfToken' => $overview['evaluationCsrfToken'],
        ])['evaluationId'];
        $this->assertResponseIsSuccessful();
        $this->gbPost($ctx['client'], '/api/gradebook/evaluation-results/action', $ctx['course'], [
            'action' => 'save_scores',
            'evaluationId' => $oralId,
            'scores' => [(int) $ctx['s1']->getId() => 5],
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/evaluation-results', $ctx['course'], ['evaluationId' => $oralId])['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        return ['categoryId' => $categoryId, 'oralId' => $oralId];
    }

    public function testTheReportShowsTheAssessmentsOfEachCategoryOnlyWhenThePlatformAsksForThem(): void
    {
        $ctx = $this->bootstrap('details');
        $unit = $this->addUnit($ctx);
        $keys = fn (array $extra = []): array => array_column(
            $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'], $extra)['columns'],
            'key',
        );
        $category = 'category:'.$unit['categoryId'];
        $midterm = 'evaluation:'.$ctx['evaluationId'];
        $oral = 'evaluation:'.$unit['oralId'];
        $before = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course']);
        $this->assertSame([$category, $midterm], array_column($before['columns'], 'key'));

        $this->gbSetSetting('gradebook.gradebook_detailed_admin_view', 'true');
        $data = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'], ['sortBy' => 'username']);

        $this->assertSame([$oral, $category, $midterm], array_column($data['columns'], 'key'));
        $this->assertSame('Unit 1', $data['columns'][0]['categoryTitle']);
        $this->assertTrue($data['columns'][1]['hasDetails']);
        $this->assertEquals(50, $data['rows'][0]['scores'][$oral]['percentage']);
        // The details change neither the weights nor the total.
        $this->assertSame(
            array_column($before['columns'], 'relativeWeight'),
            array_column(\array_slice($data['columns'], 1), 'relativeWeight'),
        );
        $totals = static fn (array $report): array => array_column(array_map(
            static fn (array $row): array => ['user' => $row['user']['username'], 'total' => $row['total']['percentage']],
            $report['rows'],
        ), 'total', 'user');
        $this->assertEqualsCanonicalizing($totals($before), $totals($data));
        $this->assertSame([$category, $midterm], $keys(['all' => 'true']), 'The printed list keeps one column per category.');
        $this->assertSame([$oral], $keys(['categoryId' => $unit['categoryId']]));
    }

    public function testACategoryWithoutScoreRangesUsesThoseOfTheGradebook(): void
    {
        $ctx = $this->bootstrap('ranges_sub');
        $unit = $this->addUnit($ctx);
        $this->gbSetSetting('gradebook.gradebook_score_display_custom', 'true');
        $this->gbSetSetting('gradebook.gradebook_score_display_custom_standalone', 'true');
        $this->scoringAction($ctx, ['ranges' => [['score' => 60, 'display' => 'Fail'], ['score' => 100, 'display' => 'Pass']]]);

        $data = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'], ['categoryId' => $unit['categoryId'], 'search' => $ctx['s1']->getUsername()]);
        $this->assertTrue($data['settings']['hasScoreRanges']);
        $this->assertSame('Fail', $data['rows'][0]['customScore']);
        $this->assertTrue($this->gbGet($ctx['client'], '/api/gradebook/graph', $ctx['course'], ['categoryId' => $unit['categoryId']])['enabled']);
    }

    public function testLowScoresAreMarkedOnlyWhenThePlatformColoursThem(): void
    {
        $ctx = $this->bootstrap('colour');
        $this->gbSetSetting('gradebook.gradebook_score_display_colorsplit', '60');
        $marks = fn (): array => array_map(
            static fn (array $row): bool => $row['total']['belowColorSplit'],
            $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'], ['sortBy' => 'username'])['rows'],
        );
        $this->assertSame([false, false], $marks());

        $this->gbSetSetting('gradebook.my_display_coloring', 'true');
        $this->assertSame([false, true], $marks(), '75% is over the limit and 50% is under it.');
    }

    public function testTheScoreModelOfTheCourseReplacesTheScores(): void
    {
        $ctx = $this->bootstrap('model');
        $this->gbSetSetting('exercise.score_grade_model', (string) json_encode(['models' => [[
            'id' => 1,
            'variable' => 'Model',
            'display_score_name' => 1,
            'score_list' => [
                ['variable' => 'Low level', 'css_class' => 'btn-danger', 'min' => 0, 'max' => 60],
                ['variable' => 'High level', 'css_class' => 'btn-success', 'min' => 61, 'max' => 100],
            ],
        ]]]));

        $data = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'], ['sortBy' => 'username']);

        $key = 'evaluation:'.$ctx['evaluationId'];
        $this->assertNull($data['columns'][0]['relativeWeight'], 'The title goes without its weight.');
        $this->assertSame(['High level', 'Low level'], array_map(static fn (array $row): string => $row['scores'][$key]['display'], $data['rows']));
        $this->assertSame(['btn-success', 'btn-danger'], array_map(static fn (array $row): string => $row['total']['scoreLevel']['cssClass'], $data['rows']));
    }

    public function testTheReportHasTheProfileFieldsChosenByThePlatform(): void
    {
        $ctx = $this->bootstrap('fields');
        $em = $this->getEntityManager();
        $field = (new ExtraField())
            ->setItemType(ExtraField::USER_FIELD_TYPE)
            ->setValueType(ExtraField::FIELD_TYPE_TEXT)
            ->setVariable('gb_department')
            ->setDisplayText('Department')
        ;
        $em->persist($field);
        $em->persist((new ExtraFieldValues())->setField($field)->setItemId((int) $ctx['s1']->getId())->setFieldValue('Sales'));
        $em->flush();
        $this->gbSetSetting('gradebook.gradebook_flatview_extrafields_columns', '{"variables":["gb_department"]}');

        $data = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'], ['search' => $ctx['s1']->getUsername()]);

        $this->assertSame(['Department'], array_column($data['extraFieldColumns'], 'label'));
        $this->assertSame('Sales', $data['rows'][0]['extraFields']['gb_department']);
    }

    public function testReportOfACourseWithoutGradebookIsEmpty(): void
    {
        $ctx = $this->bootstrap('report_empty', false);

        $data = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course']);

        $this->assertResponseIsSuccessful();
        $this->assertSame([], $data['rows']);
    }

    public function testReportIsNotReadableByLearnersOrByOtherCourses(): void
    {
        $ctx = $this->bootstrap('report_denied');

        $this->gbGet($this->gbClient($ctx['s1']), '/api/gradebook/report', $ctx['course']);
        $this->assertResponseStatusCodeSame(403);

        $this->gbGet($this->gbClient($ctx['outsider']), '/api/gradebook/report', $ctx['course']);
        $this->assertResponseStatusCodeSame(403);
    }

    // ---------------------------------------------------------------- learner report

    public function testTeacherAndLearnerBothReadTheLearnerReport(): void
    {
        $ctx = $this->bootstrap('learner');
        $userId = (int) $ctx['s1']->getId();

        $asTeacher = $this->gbGet($ctx['client'], '/api/gradebook/learner-report', $ctx['course'], ['userId' => $userId]);
        $this->assertResponseIsSuccessful();
        $this->assertSame($userId, $asTeacher['learner']['id']);
        $this->assertTrue($asTeacher['canManage']);
        $this->assertEquals(15, $asTeacher['rows'][0]['score']);
        $this->assertEquals(75, $asTeacher['rows'][0]['percentage']);
        $this->assertEquals(75, $asTeacher['total']['percentage']);
        $this->assertSame('Assessment', $asTeacher['rows'][0]['typeLabel']);
        $this->assertSame('', $asTeacher['rows'][0]['categoryTitle'], 'The main category has no title of its own.');
        $this->assertNotEmpty($asTeacher['learner']['avatar']);

        $asLearner = $this->gbGet($this->gbClient($ctx['s1']), '/api/gradebook/learner-report', $ctx['course']);
        $this->assertResponseIsSuccessful();
        $this->assertSame($userId, $asLearner['learner']['id']);
        $this->assertFalse($asLearner['canManage']);
    }

    public function testALearnerCannotReadTheReportOfAnotherLearner(): void
    {
        $ctx = $this->bootstrap('learner_other');

        $this->gbGet($this->gbClient($ctx['s1']), '/api/gradebook/learner-report', $ctx['course'], ['userId' => (int) $ctx['s2']->getId()]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testTheLearnerReportRefusesACategoryOfAnotherCourse(): void
    {
        $ctx = $this->bootstrap('learner_category');
        $otherId = $this->gbInitialize($this->gbClient($ctx['otherTeacher']), $ctx['otherCourse']);

        $this->gbGet($this->gbClient($ctx['s1']), '/api/gradebook/learner-report', $ctx['course'], ['categoryId' => $otherId]);
        $this->assertResponseStatusCodeSame(403);

        // Nor does someone who is not in the course.
        $this->gbGet($this->gbClient($ctx['outsider']), '/api/gradebook/learner-report', $ctx['course']);
        $this->assertResponseStatusCodeSame(403);
    }

    // ---------------------------------------------------------------- history

    public function testHistoryOfAnEvaluationRecordsItsEdits(): void
    {
        $ctx = $this->bootstrap('history');
        $this->gbPost($ctx['client'], '/api/gradebook/evaluations/action', $ctx['course'], [
            'action' => 'update',
            'evaluationId' => $ctx['evaluationId'],
            'categoryId' => $ctx['rootId'],
            'title' => 'Midterm v2',
            'weight' => 100,
            'maxScore' => 20,
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['evaluationCsrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        $data = $this->gbGet($ctx['client'], '/api/gradebook/history', $ctx['course'], ['kind' => 'evaluation', 'itemId' => $ctx['evaluationId']]);

        $this->assertResponseIsSuccessful();
        $this->assertSame('evaluation', $data['kind']);
        $this->assertSame('Midterm v2', $data['itemTitle']);
        $this->assertCount(1, $data['rows'], 'The edit left one log line, holding the previous values.');
    }

    public function testHistoryNeedsAValidKindAndAnItemOfTheCourse(): void
    {
        $ctx = $this->bootstrap('history_invalid');

        $this->gbGet($ctx['client'], '/api/gradebook/history', $ctx['course'], ['kind' => 'banana', 'itemId' => $ctx['evaluationId']]);
        $this->assertResponseStatusCodeSame(400);

        $this->gbGet($ctx['client'], '/api/gradebook/history', $ctx['course'], ['kind' => 'evaluation']);
        $this->assertResponseStatusCodeSame(400);

        $this->gbGet($ctx['client'], '/api/gradebook/history', $ctx['course'], ['kind' => 'evaluation', 'itemId' => 2147483000]);
        $this->assertResponseStatusCodeSame(404);

        $this->gbGet($ctx['client'], '/api/gradebook/history', $ctx['course'], ['kind' => 'link', 'itemId' => 2147483000]);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testHistoryOfAnotherCoursesEvaluationIsNotFound(): void
    {
        $ctx = $this->bootstrap('history_foreign');
        $otherClient = $this->gbClient($ctx['otherTeacher']);
        $this->gbInitialize($otherClient, $ctx['otherCourse']);

        $this->gbGet($otherClient, '/api/gradebook/history', $ctx['otherCourse'], ['kind' => 'evaluation', 'itemId' => $ctx['evaluationId']]);

        $this->assertResponseStatusCodeSame(404, 'Not even its existence is disclosed.');
    }

    // ---------------------------------------------------------------- graph, advanced settings, lti, link options

    public function testTeacherToolsAreClosedToLearners(): void
    {
        $ctx = $this->bootstrap('tools');
        $learner = $this->gbClient($ctx['s1']);

        foreach (['graph', 'advanced-settings', 'lti-options', 'link-options'] as $path) {
            $this->gbGet($learner, '/api/gradebook/'.$path, $ctx['course']);
            $this->assertResponseStatusCodeSame(403, $path);
        }

        $this->gbPost($learner, '/api/gradebook/scoring-settings/action', $ctx['course'], ['submittedCsrfToken' => 'x']);
        $this->assertResponseStatusCodeSame(403, 'scoring-settings/action');
    }

    public function testGraphIsDisabledByDefault(): void
    {
        $ctx = $this->bootstrap('graph');

        $data = $this->gbGet($ctx['client'], '/api/gradebook/graph', $ctx['course']);

        $this->assertResponseIsSuccessful();
        $this->assertFalse($data['enabled']);
        $this->assertSame([], $data['resources']);
    }

    public function testAdvancedSettingsExposeWhatTheTeacherMayManage(): void
    {
        $ctx = $this->bootstrap('advanced');

        $data = $this->gbGet($ctx['client'], '/api/gradebook/advanced-settings', $ctx['course']);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['canManage']);
        $this->assertSame($ctx['rootId'], $data['category']['id']);
        $this->assertTrue($data['category']['isRoot']);
        $this->assertFalse($data['gradeModelEnabled']);
    }

    public function testLtiOptionsOfACourseWithoutToolsAreEmpty(): void
    {
        $ctx = $this->bootstrap('lti');

        $data = $this->gbGet($ctx['client'], '/api/gradebook/lti-options', $ctx['course']);

        $this->assertResponseIsSuccessful();
        $this->assertSame([], $data['tools']);
    }

    public function testLinkOptionsOfferTheExercisesOfTheCourse(): void
    {
        $ctx = $this->bootstrap('linkopts');
        $quiz = $this->createQuizIn($ctx['course'], $ctx['teacher'], 'Offered quiz');

        $data = $this->gbGet($ctx['client'], '/api/gradebook/link-options', $ctx['course']);

        $this->assertResponseIsSuccessful();
        $this->assertNotSame('', $data['csrfToken']);
        $exercises = array_values(array_filter($data['types'], static fn (array $type): bool => 1 === $type['type']))[0];
        $this->assertTrue($exercises['available']);
        $this->assertContains('Offered quiz', array_column($exercises['items'], 'title'));
        $this->assertContains($quiz->getIid(), array_column($exercises['items'], 'id'));
    }

    // ---------------------------------------------------------------- badges

    public function testBadgesAreReadableByTheirOwnerAndByTheTeacherOnly(): void
    {
        $ctx = $this->bootstrap('badges');
        $s1 = (int) $ctx['s1']->getId();

        $this->gbGet($this->gbClient($ctx['s1']), '/api/gradebook/badges', $ctx['course']);
        $this->assertResponseIsSuccessful();

        $asTeacher = $this->gbGet($ctx['client'], '/api/gradebook/badges', $ctx['course'], ['userId' => $s1]);
        $this->assertResponseIsSuccessful();
        $this->assertSame($s1, $asTeacher['learner']['id']);

        $this->gbGet($this->gbClient($ctx['s1']), '/api/gradebook/badges', $ctx['course'], ['userId' => (int) $ctx['s2']->getId()]);
        $this->assertResponseStatusCodeSame(403, 'A learner cannot read the badges of a classmate.');
    }

    public function testBadgesOfACourseWithoutGradebookAreNotFound(): void
    {
        $ctx = $this->bootstrap('badges_none', false);

        $this->gbGet($this->gbClient($ctx['s1']), '/api/gradebook/badges', $ctx['course']);

        $this->assertResponseStatusCodeSame(404);
    }

    // ---------------------------------------------------------------- scoring settings

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function scoringAction(array $ctx, array $payload, ?string $token = null, ?Client $client = null): array
    {
        $client ??= $ctx['client'];
        $token ??= $this->gbGet($client, '/api/gradebook/scoring-settings', $ctx['course'])['csrfToken'];

        return $this->gbPost($client, '/api/gradebook/scoring-settings/action', $ctx['course'], $payload + [
            'categoryId' => $ctx['rootId'],
            'submittedCsrfToken' => $token,
        ]);
    }

    public function testTeacherSavesScoreRangesAndTheyReplaceThePreviousOnes(): void
    {
        $ctx = $this->bootstrap('scoring');
        $this->gbSetSetting('gradebook.gradebook_score_display_custom', 'true');

        $this->scoringAction($ctx, ['ranges' => [['score' => 100, 'display' => 'Pass'], ['score' => 50, 'display' => 'Fail']]]);
        $this->assertResponseIsSuccessful();
        $saved = $this->gbGet($ctx['client'], '/api/gradebook/scoring-settings', $ctx['course']);
        $this->assertTrue($saved['customEnabled']);
        $this->assertEquals([['score' => 50, 'display' => 'Fail'], ['score' => 100, 'display' => 'Pass']], $saved['ranges'], 'Ranges come back ordered by boundary.');

        $this->scoringAction($ctx, ['ranges' => [['score' => 80, 'display' => 'Good']]]);
        $this->assertEquals([['score' => 80, 'display' => 'Good']], $this->gbGet($ctx['client'], '/api/gradebook/scoring-settings', $ctx['course'])['ranges']);

        $this->scoringAction($ctx, ['ranges' => []]);
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $this->gbGet($ctx['client'], '/api/gradebook/scoring-settings', $ctx['course'])['ranges'], 'An empty list changes nothing.');
    }

    /**
     * @param list<array<string, mixed>> $ranges
     */
    #[DataProvider('invalidRanges')]
    public function testInvalidScoreRangesAreRejectedAndNothingIsStored(array $ranges): void
    {
        $ctx = $this->bootstrap('badrange'.dechex(crc32(serialize($ranges))));
        $this->gbSetSetting('gradebook.gradebook_score_display_custom', 'true');

        $this->scoringAction($ctx, ['ranges' => $ranges]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame([], $this->gbGet($ctx['client'], '/api/gradebook/scoring-settings', $ctx['course'])['ranges']);
    }

    /**
     * @return iterable<string, array{0: list<array<string, mixed>>}>
     */
    public static function invalidRanges(): iterable
    {
        yield 'zero boundary' => [[['score' => 0, 'display' => 'x']]];

        yield 'boundary above 100' => [[['score' => 101, 'display' => 'x']]];

        yield 'non numeric boundary' => [[['score' => 'high', 'display' => 'x']]];

        yield 'duplicate boundary' => [[['score' => 50, 'display' => 'a'], ['score' => 50, 'display' => 'b']]];

        yield 'label over 40 characters' => [[['score' => 50, 'display' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']]];

        yield 'more than 20 ranges' => [array_map(static fn (int $i): array => ['score' => $i + 1, 'display' => 'r'.$i], range(1, 21))];
    }

    public function testScoreRangesNeedTheCustomDisplaySettingAndAValidToken(): void
    {
        $ctx = $this->bootstrap('scoring_off');

        $this->scoringAction($ctx, ['ranges' => [['score' => 50, 'display' => 'x']]]);
        $this->assertResponseStatusCodeSame(403, 'Custom score display is off by default.');

        $this->gbSetSetting('gradebook.gradebook_score_display_custom', 'true');
        $this->scoringAction($ctx, ['ranges' => [['score' => 50, 'display' => 'x']]], 'forged');
        $this->assertResponseStatusCodeSame(403);
    }

    // ---------------------------------------------------------------- comments

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function commentAction(array $ctx, array $payload, ?string $token = null): array
    {
        $token ??= $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'])['commentCsrfToken'] ?? '';

        return $this->gbPost($ctx['client'], '/api/gradebook/comments/action', $ctx['course'], $payload + [
            'categoryId' => $ctx['rootId'],
            'submittedCsrfToken' => $token,
        ]);
    }

    public function testCommentsAreRefusedUnlessThePlatformEnablesThem(): void
    {
        $ctx = $this->bootstrap('comment_off');

        $this->commentAction($ctx, ['userId' => (int) $ctx['s1']->getId(), 'comment' => 'Nice'], 'x');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testTeacherWritesAndRewritesALearnerComment(): void
    {
        $ctx = $this->bootstrap('comment');
        $this->gbSetSetting('gradebook.allow_gradebook_comments', 'true');
        $userId = (int) $ctx['s1']->getId();

        $this->commentAction($ctx, ['userId' => $userId, 'comment' => 'Good start']);
        $this->assertResponseIsSuccessful();
        $this->commentAction($ctx, ['userId' => $userId, 'comment' => 'Much better now']);
        $this->assertResponseIsSuccessful();

        $em = $this->getEntityManager();
        $em->clear();
        $comments = $em->getRepository(GradebookComment::class)->findAll();
        $mine = array_values(array_filter($comments, static fn (GradebookComment $c): bool => (int) $c->getUser()->getId() === $userId));
        $this->assertCount(1, $mine, 'Rewriting updates the comment instead of adding another.');
        $this->assertSame('Much better now', $mine[0]->getComment());

        $report = $this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course']);
        $row = array_values(array_filter($report['rows'], static fn (array $r): bool => $r['user']['id'] === $userId))[0];
        $this->assertSame('Much better now', $row['comment']);
    }

    public function testCommentsAreValidatedAndScopedToTheCourse(): void
    {
        $ctx = $this->bootstrap('comment_invalid');
        $this->gbSetSetting('gradebook.allow_gradebook_comments', 'true');

        $this->commentAction($ctx, ['userId' => (int) $ctx['s1']->getId(), 'comment' => str_repeat('a', 10001)]);
        $this->assertResponseStatusCodeSame(400);

        $this->commentAction($ctx, ['userId' => (int) $ctx['outsider']->getId(), 'comment' => 'Hi']);
        $this->assertResponseStatusCodeSame(403);

        $this->commentAction($ctx, ['userId' => (int) $ctx['s1']->getId(), 'comment' => 'Hi'], 'forged');
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(0, $this->getEntityManager()->getRepository(GradebookComment::class)->count([]));
    }

    // ---------------------------------------------------------------- learner skills

    /**
     * @return array{0: Skill, 1: SkillRelItem}
     */
    private function skillLinkedToTheCourse(array $ctx, bool $acquirable = true): array
    {
        $quiz = $this->createQuizIn($ctx['course'], $ctx['teacher'], 'Skill quiz');
        $em = $this->getEntityManager();
        $skill = (new Skill())
            ->setTitle('Skill '.uniqid())
            ->setShortCode('sk')
            ->setDescription('d')
            ->setAccessUrlId((int) $this->getAccessUrl()->getId())
            ->setIcon('')
            ->setStatus(1)
            ->setAcquirable($acquirable)
            ->setUpdatedAt(new DateTime())
        ;
        $em->persist($skill);
        $item = (new SkillRelItem())
            ->setSkill($skill)
            ->setItemType(1)
            ->setItemId((int) $quiz->getIid())
            ->setCourseId((int) $ctx['course']->getId())
            ->setSessionId(0)
            ->setCreatedBy((int) $ctx['teacher']->getId())
            ->setUpdatedBy((int) $ctx['teacher']->getId())
            ->setCreatedAt(new DateTime())
            ->setUpdatedAt(new DateTime())
        ;
        $em->persist($item);
        $em->flush();

        return [$skill, $item];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function skillAction(array $ctx, array $payload, ?string $token = null): array
    {
        $token ??= $this->gbGet($ctx['client'], '/api/gradebook/learner-skills', $ctx['course'], ['userId' => (int) $ctx['s1']->getId()])['csrfToken'];

        return $this->gbPost($ctx['client'], '/api/gradebook/learner-skills/action', $ctx['course'], $payload + [
            'userId' => (int) $ctx['s1']->getId(),
            'submittedCsrfToken' => $token,
        ]);
    }

    public function testLearnerSkillsAreOffUnlessThePlatformEnablesThem(): void
    {
        $ctx = $this->bootstrap('skills_off');

        $this->gbGet($ctx['client'], '/api/gradebook/learner-skills', $ctx['course'], ['userId' => (int) $ctx['s1']->getId()]);
        $this->assertResponseStatusCodeSame(403);

        $this->skillAction($ctx, ['skillId' => 1], 'x');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testTeacherAwardsAndWithdrawsASkillOfALearner(): void
    {
        $ctx = $this->bootstrap('skills');
        $this->gbSetSetting('skill.allow_skill_rel_items', 'true');
        [$skill] = $this->skillLinkedToTheCourse($ctx);
        $skillId = (int) $skill->getId();
        $userId = (int) $ctx['s1']->getId();

        $listing = $this->gbGet($ctx['client'], '/api/gradebook/learner-skills', $ctx['course'], ['userId' => $userId]);
        $this->assertResponseIsSuccessful();
        $this->assertSame([$skillId], array_column($listing['skills'], 'id'));
        $this->assertFalse($listing['skills'][0]['acquired']);

        $awarded = $this->skillAction($ctx, ['skillId' => $skillId]);
        $this->assertResponseIsSuccessful();
        $this->assertTrue($awarded['acquired']);
        $this->assertSame(1, $this->getEntityManager()->getRepository(SkillRelUser::class)->count(['skill' => $skillId]));
        $this->assertTrue($this->gbGet($ctx['client'], '/api/gradebook/learner-skills', $ctx['course'], ['userId' => $userId])['skills'][0]['acquired']);

        $withdrawn = $this->skillAction($ctx, ['skillId' => $skillId]);
        $this->assertResponseIsSuccessful();
        $this->assertFalse($withdrawn['acquired'], 'The same call toggles the skill back off.');
        $this->assertSame(0, $this->getEntityManager()->getRepository(SkillRelUser::class)->count(['skill' => $skillId]));
    }

    public function testSkillAwardsAreValidatedAgainstTheCourse(): void
    {
        $ctx = $this->bootstrap('skills_invalid');
        $this->gbSetSetting('skill.allow_skill_rel_items', 'true');
        [$skill] = $this->skillLinkedToTheCourse($ctx);
        [$locked] = $this->skillLinkedToTheCourse($ctx, false);
        $unlinked = (new Skill())
            ->setTitle('Unlinked')
            ->setShortCode('un')
            ->setDescription('d')
            ->setAccessUrlId((int) $this->getAccessUrl()->getId())
            ->setIcon('')
            ->setStatus(1)
            ->setAcquirable(true)
            ->setUpdatedAt(new DateTime())
        ;
        $this->getEntityManager()->persist($unlinked);
        $this->getEntityManager()->flush();

        $this->skillAction($ctx, ['skillId' => 2147483000]);
        $this->assertResponseStatusCodeSame(404);

        $this->skillAction($ctx, ['skillId' => (int) $unlinked->getId()]);
        $this->assertResponseStatusCodeSame(403, 'The skill is not linked to this course.');

        $this->skillAction($ctx, ['skillId' => (int) $locked->getId()]);
        $this->assertResponseStatusCodeSame(400, 'The skill cannot be acquired.');

        $this->skillAction($ctx, ['skillId' => (int) $skill->getId(), 'userId' => (int) $ctx['outsider']->getId()]);
        $this->assertResponseStatusCodeSame(403, 'The learner must belong to the course.');

        $this->skillAction($ctx, ['skillId' => (int) $skill->getId()], 'forged');
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(0, $this->getEntityManager()->getRepository(SkillRelUser::class)->count([]));
    }
}
