<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The per-category score table of a finished attempt is shown to learners as a result page, so it has to follow the
 * exercise's own "what may the learner see" setting, and it must never be reachable for somebody else's attempt.
 */
final class CategorizedExerciseResultApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTheTableListsEachCategoryTheUncategorisedQuestionsAndTheTotal(): void
    {
        $fixture = $this->createAttempt();

        $response = $this->get($fixture['student'], $fixture['attempt']);

        $this->assertSame(200, $response->getStatusCode());
        $rows = [];
        foreach ($response->toArray()['categories'] as $row) {
            $rows[$row['title']] = $row;
        }
        $this->assertSame(['Algebra', 'Geometry', 'None', 'Total'], array_keys($rows), 'Categories are sorted by title, then the questions without one, then the total.');
        $this->assertSame('20 / 20', $this->compact($rows['Algebra']['absolute']), 'A fully correct category earns the whole platform maximum score (20).');
        $this->assertSame('0 / 20', $this->compact($rows['Geometry']['absolute']), 'A wrong answer earns nothing.');
        $this->assertSame('20 / 20', $this->compact($rows['None']['absolute']));
        $this->assertSame('12 / 20', $this->compact($rows['Total']['absolute']), '15 of 25 points is 60%, shown on the platform scale of 20.');
        $this->assertSame('60 %', $this->compact($rows['Total']['relative']));
        $this->assertSame('100 %', $this->compact($rows['Algebra']['relative']));
        $this->assertSame('0 %', $this->compact($rows['Geometry']['relative']));
    }

    public function testTheNoneRowIsLeftOutWhenNothingUncategorisedWasEarned(): void
    {
        $fixture = $this->createAttempt(['uncategorisedCorrect' => false]);

        $titles = array_column($this->get($fixture['student'], $fixture['attempt'])->toArray()['categories'], 'title');

        $this->assertSame(['Algebra', 'Geometry', 'Total'], $titles);
    }

    public function testNoTableIsReturnedWhenTheExerciseHidesItOrHasNoCategories(): void
    {
        $this->enablePageConfiguration();
        $hidden = $this->createAttempt(['pageConfiguration' => ['hide_category_table' => 'on']]);
        $plain = $this->createAttempt(['categorised' => false]);

        $this->assertSame([], $this->get($hidden['student'], $hidden['attempt'])->toArray()['categories']);
        $this->assertSame([], $this->get($plain['student'], $plain['attempt'])->toArray()['categories']);
    }

    #[DataProvider('learnerResultModes')]
    public function testALearnerSeesTheTableOnlyWhenTheResultSettingAllowsIt(int $mode, int $expectedStatus): void
    {
        $fixture = $this->createAttempt(['resultsDisabled' => $mode, 'maxAttempt' => 1]);
        $bufferLevel = ob_get_level();

        $this->assertSame($expectedStatus, $this->get($fixture['student'], $fixture['attempt'])->getStatusCode());
        $this->assertSame($bufferLevel, ob_get_level(), 'A refused request must not leave the legacy output buffer open.');
    }

    /**
     * @return iterable<string, array{0: int, 1: int}>
     */
    public static function learnerResultModes(): iterable
    {
        yield 'score and expected answers' => [0, 200];

        yield 'neither score nor answers' => [1, 403];

        yield 'score only' => [2, 200];

        yield 'final score only with categories' => [3, 200];

        yield 'score each attempt, answers on the last one' => [4, 200];

        yield 'score each attempt, answers on the last one, no feedback' => [10, 200];

        yield 'score only once the attempts are used' => [5, 200];

        yield 'ranking' => [6, 200];

        yield 'only the correct answers' => [7, 200];

        yield 'score, answers and ranking' => [8, 200];

        yield 'radar' => [9, 200];
    }

    public function testTheHideCategoryTableFlagIsIgnoredWhileThePageConfigurationSettingIsOff(): void
    {
        $fixture = $this->createAttempt(['pageConfiguration' => ['hide_category_table' => 'on']]);

        $this->assertNotSame([], $this->get($fixture['student'], $fixture['attempt'])->toArray()['categories']);
    }

    public function testATeacherSeesTheTableEvenWhenTheExerciseHidesTheResultsFromLearners(): void
    {
        $fixture = $this->createAttempt(['resultsDisabled' => 1]);

        $this->assertSame(403, $this->get($fixture['student'], $fixture['attempt'])->getStatusCode());
        $response = $this->get($fixture['teacher'], $fixture['attempt']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Total', array_column($response->toArray()['categories'], 'title')[3]);
    }

    public function testAnAttemptOfSomebodyElseIsNeverShownToAnotherLearnerOrAnOutsider(): void
    {
        $fixture = $this->createAttempt();
        $classmate = $this->createUser('cat_result_classmate');
        $outsider = $this->createUser('cat_result_outsider');
        $course = $this->getEntityManager()->find(Course::class, $fixture['courseId']);
        $course->addUserAsStudent($classmate);
        $course->setVisibility(Course::CLOSED);
        self::getContainer()->get(CourseRepository::class)->update($course);

        foreach ([$classmate, $outsider] as $user) {
            $response = $this->get($user, $fixture['attempt']);
            $this->assertSame(403, $response->getStatusCode(), 'Somebody else\'s attempt is refused, not a server error.');
            $this->assertStringNotContainsString('Algebra', $response->getContent(false), 'No category name of the attempt may leak.');
        }
    }

    public function testAnUnknownAttemptIsNotFound(): void
    {
        $fixture = $this->createAttempt();

        $this->assertSame(404, $this->get($fixture['student'], $fixture['attempt'] + 99999)->getStatusCode());
    }

    /**
     * @param array{resultsDisabled?: int, maxAttempt?: int, pageConfiguration?: array<string, mixed>, categorised?: bool, uncategorisedCorrect?: bool} $options
     *
     * @return array{student: User, teacher: User, attempt: int, courseId: int}
     */
    private function createAttempt(array $options = []): array
    {
        static $counter = 0;
        ++$counter;
        $em = $this->getEntityManager();
        $course = $this->createCourse('Categorised result '.$counter);
        $creator = $this->getAdmin();
        $student = $this->createUser('cat_result_student_'.$counter);
        $teacher = $this->createUser('cat_result_teacher_'.$counter, '', '', 'ROLE_TEACHER');
        $course->addUserAsStudent($student);
        $course->addUserAsTeacher($teacher);
        $em->flush();

        $categories = [];
        if ($options['categorised'] ?? true) {
            foreach (['Geometry', 'Algebra'] as $title) {
                $category = (new CQuizQuestionCategory())->setTitle($title)->setDescription('')->setCreator($creator)->setParent($course)->addCourseLink($course);
                $em->getRepository(CQuizQuestionCategory::class)->create($category);
                $categories[$title] = $category;
            }
        }

        $quiz = (new CQuiz())
            ->setTitle('Categorised exercise '.$counter)
            ->setCreator($creator)
            ->setParent($course)
            ->setMaxAttempt($options['maxAttempt'] ?? 0)
            ->setResultsDisabled($options['resultsDisabled'] ?? 0)
            ->setPageResultConfiguration($options['pageConfiguration'] ?? [])
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $em->getRepository(CQuiz::class)->create($quiz);

        // [title, category, weight, answered correctly]
        $definitions = [
            ['Solve x+1=2', 'Algebra', 10.0, true],
            ['Area of a circle', 'Geometry', 10.0, false],
            ['Free general question', null, 5.0, $options['uncategorisedCorrect'] ?? true],
        ];
        $questions = [];
        $rows = [];
        foreach ($definitions as $index => [$title, $categoryTitle, $weight, $correct]) {
            $question = (new CQuizQuestion())
                ->setQuestion($title)
                ->setDescription('')
                ->setType(1)
                ->setLevel(1)
                ->setPosition($index + 1)
                ->setPonderation($weight)
                ->setCreator($creator)
                ->setParent($course)
                ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
            ;
            if (null !== $categoryTitle && isset($categories[$categoryTitle])) {
                $question->updateCategory($categories[$categoryTitle]);
            }
            $em->getRepository(CQuizQuestion::class)->create($question);
            $questions[] = $question;

            $right = (new CQuizAnswer())->setQuestion($question)->setAnswer('Right')->setCorrect(1)->setComment('')->setPonderation($weight)->setPosition(1);
            $wrong = (new CQuizAnswer())->setQuestion($question)->setAnswer('Wrong')->setCorrect(0)->setComment('')->setPonderation(0.0)->setPosition(2);
            $em->persist($right);
            $em->persist($wrong);
            $em->persist((new CQuizRelQuestion())->setQuiz($quiz)->setQuestion($question)->setQuestionOrder($index + 1));
            $rows[] = [$question, $right, $wrong, $weight, $correct];
        }
        $em->flush();

        $earned = array_sum(array_map(static fn (array $row): float => $row[4] ? $row[3] : 0.0, $rows));
        $attempt = (new TrackEExercise())
            ->setUser($student)
            ->setCourse($course)
            ->setQuiz($quiz)
            ->setStatus('completed')
            ->setScore($earned)
            ->setMaxScore(25.0)
            ->setDataTracking(implode(',', array_map(static fn (CQuizQuestion $question): int => (int) $question->getIid(), $questions)))
            ->setUserIp('127.0.0.1')
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
        ;
        $em->persist($attempt);
        foreach ($rows as $position => [$question, $right, $wrong, $weight, $correct]) {
            $em->persist(
                (new TrackEAttempt())
                    ->setTrackEExercise($attempt)
                    ->setUser($student)
                    ->setQuestionId((int) $question->getIid())
                    ->setAnswer((string) ($correct ? $right : $wrong)->getIid())
                    ->setPosition($position + 1)
                    ->setMarks($correct ? $weight : 0.0)
                    ->setTeacherComment('')
                    ->setTms(new DateTime())
                    ->setSecondsSpent(5)
            );
        }
        $em->flush();

        return ['student' => $student, 'teacher' => $teacher, 'attempt' => (int) $attempt->getExeId(), 'courseId' => (int) $course->getId()];
    }

    private function get(User $user, int $attemptId): ResponseInterface
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $response = $client->request('GET', '/api/categorized_exercise_results/'.$attemptId);
        $response->getStatusCode();

        return $response;
    }

    private function enablePageConfiguration(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('exercise.allow_quiz_results_page_config', 'true');
    }

    private function compact(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode($value)));
    }
}
