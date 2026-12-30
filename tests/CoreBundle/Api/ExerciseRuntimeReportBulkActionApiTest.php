<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The report's bulk actions act on many learners' results at once. They must never reach attempts of another
 * exercise or course whose ids the teacher merely typed in, must respect the platform switches that forbid teachers
 * from deleting or cleaning results, and must report honestly how many attempts they did and did not process.
 */
final class ExerciseRuntimeReportBulkActionApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testStudentCannotRunAnyBulkAction(): void
    {
        $context = $this->createContext('bulk_stu');

        foreach (['delete_selected', 'clean_before_date', 'recalculate_all'] as $action) {
            $this->act($context['learner'], $context, ['action' => $action, 'attemptIds' => [$context['attemptId']], 'beforeDate' => '2999-01-01']);
            $this->assertResponseStatusCodeSame(403, 'A student must not run '.$action.'.');
        }

        $this->assertNotNull($this->reload($context['attemptId']));
    }

    public function testTeacherOfAnotherCourseCannotRunABulkActionOnThisExercise(): void
    {
        $context = $this->createContext('bulk_oth');
        $otherCourse = $this->createCourse('Bulk other course');
        $outsider = $this->createUser('bulk_oth_outsider', '', '', 'ROLE_TEACHER');
        $otherCourse->addUserAsTeacher($outsider);
        self::getContainer()->get(CourseRepository::class)->update($otherCourse);

        $this->act($outsider, $context, ['action' => 'delete_selected', 'attemptIds' => [$context['attemptId']]], $otherCourse);

        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->reload($context['attemptId']));
    }

    public function testUnsupportedActionIsABadRequest(): void
    {
        $context = $this->createContext('bulk_bad');

        $this->act($context['teacher'], $context, ['action' => 'drop_database']);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testDeleteSelectedNeedsAtLeastOneAttempt(): void
    {
        $context = $this->createContext('bulk_non');
        $this->setSetting('exercise.limit_exercise_teacher_access', 'false');

        $this->act($context['teacher'], $context, ['action' => 'delete_selected', 'attemptIds' => [0, -4]]);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testDeleteSelectedOnlyTouchesAttemptsOfThisExerciseAndCourse(): void
    {
        $context = $this->createContext('bulk_sel');
        $this->setSetting('exercise.limit_exercise_teacher_access', 'false');
        $second = $this->createAttempt($context['course'], $context['quiz'], $context['learner']);
        $siblingQuiz = $this->createQuiz($context['course'], 'Bulk sibling quiz');
        $siblingAttempt = $this->createAttempt($context['course'], $siblingQuiz, $context['learner']);
        $foreign = $this->createContext('bulk_for');

        $data = $this->act($context['teacher'], $context, [
            'action' => 'delete_selected',
            'attemptIds' => [$context['attemptId'], $second, $siblingAttempt, $foreign['attemptId'], $second],
        ])->toArray();

        $this->assertResponseIsSuccessful();
        // Duplicates collapse: four distinct ids were submitted, two of them are this exercise's.
        $this->assertSame(2, $data['processedCount']);
        $this->assertSame(2, $data['failedCount']);
        $this->assertNull($this->reload($context['attemptId']));
        $this->assertNull($this->reload($second));
        $this->assertNotNull($this->reload($siblingAttempt), 'An attempt of another exercise must survive.');
        $this->assertNotNull($this->reload($foreign['attemptId']), 'An attempt of another course must survive.');
    }

    public function testLimitedTeacherAccessBlocksDeletionForTeachersOnly(): void
    {
        $context = $this->createContext('bulk_lim');
        $this->setSetting('exercise.limit_exercise_teacher_access', 'true');
        $payload = ['action' => 'delete_selected', 'attemptIds' => [$context['attemptId']]];

        $this->act($context['teacher'], $context, $payload);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->reload($context['attemptId']));

        $this->act($this->createUser('bulk_lim_admin', '', '', 'ROLE_ADMIN'), $context, $payload);
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->reload($context['attemptId']));
    }

    public function testCleanBeforeDateRejectsMalformedDates(): void
    {
        $context = $this->createContext('bulk_dat');
        $this->setSetting('exercise.limit_exercise_teacher_access', 'false');
        $this->setSetting('exercise.disable_clean_exercise_results_for_teachers', 'false');

        foreach (['', 'yesterday', '2026-13-01', '2026-02-30', '01/02/2026'] as $date) {
            $this->act($context['teacher'], $context, ['action' => 'clean_before_date', 'beforeDate' => $date]);
            $this->assertResponseStatusCodeSame(400, 'The date "'.$date.'" must be refused.');
        }

        $this->assertNotNull($this->reload($context['attemptId']));
    }

    public function testCleanBeforeDateKeepsNewerAttemptsAndIncludesTheWholeChosenDay(): void
    {
        $context = $this->createContext('bulk_cln');
        $this->setSetting('exercise.limit_exercise_teacher_access', 'false');
        $this->setSetting('exercise.disable_clean_exercise_results_for_teachers', 'false');

        $oldAttempt = $this->createAttempt($context['course'], $context['quiz'], $context['learner'], new DateTime('-10 days 08:00'));
        $cutoffDayLate = $this->createAttempt($context['course'], $context['quiz'], $context['learner'], new DateTime('-5 days 12:00'));
        $newer = $this->createAttempt($context['course'], $context['quiz'], $context['learner'], new DateTime('-2 days 12:00'));
        $siblingOld = $this->createAttempt(
            $context['course'],
            $this->createQuiz($context['course'], 'Bulk clean sibling'),
            $context['learner'],
            new DateTime('-10 days 08:00')
        );

        $data = $this->act($context['teacher'], $context, [
            'action' => 'clean_before_date',
            'beforeDate' => (new DateTime('-5 days'))->format('Y-m-d'),
        ])->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertNull($this->reload($oldAttempt));
        $this->assertNull($this->reload($cutoffDayLate), 'Attempts later on the chosen day are included.');
        $this->assertNotNull($this->reload($newer));
        $this->assertNotNull($this->reload($siblingOld), 'Another exercise is never cleaned.');
        // The default attempt of the context is "now", so it is newer than the cut-off as well.
        $this->assertNotNull($this->reload($context['attemptId']));
        $this->assertSame(2, $data['processedCount']);
    }

    public function testCleaningCanBeDisabledForTeachersSeparately(): void
    {
        $context = $this->createContext('bulk_dis');
        $this->setSetting('exercise.limit_exercise_teacher_access', 'false');
        $this->setSetting('exercise.disable_clean_exercise_results_for_teachers', 'true');
        $payload = ['action' => 'clean_before_date', 'beforeDate' => '2999-01-01'];

        $this->act($context['teacher'], $context, $payload);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->reload($context['attemptId']));

        // Deleting selected attempts is a different switch and stays available.
        $this->act($context['teacher'], $context, ['action' => 'delete_selected', 'attemptIds' => [$context['attemptId']]]);
        $this->assertResponseIsSuccessful();

        $context2 = $this->createContext('bulk_dis2');
        $this->act($this->createUser('bulk_dis_admin', '', '', 'ROLE_ADMIN'), $context2, $payload);
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->reload($context2['attemptId']));
    }

    public function testRecalculateAllCountsAttemptsItCannotScoreAsFailed(): void
    {
        $context = $this->createContext('bulk_rec');
        $this->createAttempt($context['course'], $context['quiz'], $context['learner']);

        $data = $this->act($context['teacher'], $context, ['action' => 'recalculate_all'])->toArray();

        $this->assertResponseIsSuccessful();
        // Neither attempt carries a persisted question list, so nothing can be rescored — and it is said so.
        $this->assertSame(0, $data['processedCount']);
        $this->assertSame(2, $data['failedCount']);
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    /**
     * @param array<string, mixed>                    $payload
     * @param array{course: Course, quiz: CQuiz, ...} $context
     */
    private function act(User $user, array $context, array $payload, ?Course $asCourse = null): ResponseInterface
    {
        $url = '/api/exercise/runtime/'.$context['quiz']->getIid().'/attempts/action?cid='.($asCourse ?? $context['course'])->getId().'&sid=0';

        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('POST', $url, ['json' => $payload]);
    }

    /**
     * @return array{course: Course, quiz: CQuiz, teacher: User, learner: User, attemptId: int}
     */
    private function createContext(string $prefix): array
    {
        $course = $this->createCourse('Bulk '.$prefix);
        $teacher = $this->createUser($prefix.'_teacher', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser($prefix.'_learner');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $quiz = $this->createQuiz($course, 'Bulk quiz '.$prefix);

        return [
            'course' => $course,
            'quiz' => $quiz,
            'teacher' => $teacher,
            'learner' => $learner,
            'attemptId' => $this->createAttempt($course, $quiz, $learner),
        ];
    }

    private function createQuiz(Course $course, string $title): CQuiz
    {
        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        return $quiz;
    }

    private function createAttempt(Course $course, CQuiz $quiz, User $learner, ?DateTime $finishedAt = null): int
    {
        $finishedAt ??= new DateTime('-1 hour');
        $attempt = (new TrackEExercise())
            ->setQuiz($quiz)
            ->setCourse($course)
            ->setSession(null)
            ->setUser($learner)
            ->setUserIp('203.0.113.7')
            ->setScore(0.0)
            ->setMaxScore(10.0)
            ->setStatus('completed')
            ->setDataTracking('')
            ->setStartDate((clone $finishedAt)->modify('-1 hour'))
            ->setExeDate($finishedAt)
            ->setExeDuration(3600)
            ->setStepsCounter(1)
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
            ->setQuestionsToCheck('')
        ;
        $em = $this->getEntityManager();
        $em->persist($attempt);
        $em->flush();

        return $attempt->getExeId();
    }

    private function reload(int $attemptId): ?TrackEExercise
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->find(TrackEExercise::class, $attemptId);
    }
}
