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
 * Closing, recalculating and deleting an attempt change a learner's result, so each of them must stay inside the
 * course the teacher manages, leave attempts of other exercises and courses alone, and keep honouring the platform
 * switch that forbids teachers from deleting results.
 */
final class ExerciseRuntimeAttemptLifecycleApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testStudentCannotCloseRecalculateOrDelete(): void
    {
        $context = $this->createContext('life_stu');

        foreach (['close', 'recalculate', 'delete'] as $action) {
            $this->post($context['learner'], $context, $action);
            $this->assertResponseStatusCodeSame(403, 'A student must not be able to '.$action.' an attempt.');
        }

        $this->assertSame('incomplete', $this->reload($context['attemptId'])?->getStatus());
    }

    public function testTeacherClosesAnIncompleteAttempt(): void
    {
        $context = $this->createContext('life_cls');

        $data = $this->post($context['teacher'], $context, 'close')->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['success']);
        $this->assertSame('', $this->reload($context['attemptId'])?->getStatus());
    }

    public function testClosingACompletedAttemptLeavesItsStatusAlone(): void
    {
        $context = $this->createContext('life_cmp', 'completed');

        $this->post($context['teacher'], $context, 'close');

        $this->assertResponseIsSuccessful();
        $this->assertSame('completed', $this->reload($context['attemptId'])?->getStatus());
    }

    public function testTeacherOfAnotherCourseCannotTouchTheAttempt(): void
    {
        $context = $this->createContext('life_oth');
        $otherCourse = $this->createCourse('Lifecycle other course');
        $outsider = $this->createUser('life_oth_outsider', '', '', 'ROLE_TEACHER');
        $otherCourse->addUserAsTeacher($outsider);
        self::getContainer()->get(CourseRepository::class)->update($otherCourse);

        foreach (['close', 'recalculate', 'delete'] as $action) {
            // They teach the course in the query string, but the exercise belongs to another one.
            $this->post($outsider, $context, $action, $otherCourse);
            $this->assertResponseStatusCodeSame(403, $action.' must reject an exercise outside the current course.');
        }

        $this->assertSame('incomplete', $this->reload($context['attemptId'])?->getStatus());
    }

    public function testAnAttemptOfAnotherExerciseIsNotFound(): void
    {
        $context = $this->createContext('life_xex');
        $otherQuiz = $this->createQuiz($context['course'], 'Lifecycle sibling quiz');
        $siblingAttemptId = $this->createAttempt($context['course'], $otherQuiz, $context['learner'], 'incomplete');

        // Exercise A in the URL, attempt of exercise B: it must not be closed through the wrong exercise.
        foreach (['close', 'recalculate', 'delete'] as $action) {
            $this->post($context['teacher'], ['attemptId' => $siblingAttemptId] + $context, $action);
            $this->assertResponseStatusCodeSame(404);
        }

        $this->assertSame('incomplete', $this->reload($siblingAttemptId)?->getStatus());
    }

    public function testUnknownAttemptIsNotFound(): void
    {
        $context = $this->createContext('life_unk');

        $this->post($context['teacher'], ['attemptId' => 999999999] + $context, 'close');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testRecalculatingAnAttemptWithoutAPersistedQuestionListIsABadRequest(): void
    {
        $context = $this->createContext('life_rec');

        $this->post($context['teacher'], $context, 'recalculate');

        $this->assertResponseStatusCodeSame(400);
    }

    public function testTeacherDeletesAnAttemptIntoTheRecycleBin(): void
    {
        $context = $this->createContext('life_del');
        $this->setLimitTeacherAccess('false');

        $data = $this->post($context['teacher'], $context, 'delete')->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['success']);
        $this->assertNull($this->reload($context['attemptId']), 'The attempt must leave the results table.');
    }

    public function testTeacherCannotDeleteWhenTheLimitedAccessSettingIsOnButAdminCan(): void
    {
        $context = $this->createContext('life_lim');
        $this->setLimitTeacherAccess('true');

        $this->post($context['teacher'], $context, 'delete');
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->reload($context['attemptId']));

        $admin = $this->createUser('life_lim_admin', '', '', 'ROLE_ADMIN');
        $this->post($admin, $context, 'delete');
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->reload($context['attemptId']));
    }

    private function setLimitTeacherAccess(string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('exercise.limit_exercise_teacher_access', $value);
    }

    /**
     * @param array{course: Course, quiz: CQuiz, teacher: User, learner: User, attemptId: int} $context
     */
    private function post(User $user, array $context, string $action, ?Course $asCourse = null): ResponseInterface
    {
        $url = '/api/exercise/runtime/'.$context['quiz']->getIid().'/attempt/'.$context['attemptId'].'/'.$action
            .'?cid='.($asCourse ?? $context['course'])->getId().'&sid=0';

        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('POST', $url, ['json' => []]);
    }

    /**
     * @return array{course: Course, quiz: CQuiz, teacher: User, learner: User, attemptId: int}
     */
    private function createContext(string $prefix, string $status = 'incomplete'): array
    {
        $course = $this->createCourse('Lifecycle '.$prefix);
        $teacher = $this->createUser($prefix.'_teacher', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser($prefix.'_learner');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $quiz = $this->createQuiz($course, 'Lifecycle quiz '.$prefix);

        return [
            'course' => $course,
            'quiz' => $quiz,
            'teacher' => $teacher,
            'learner' => $learner,
            'attemptId' => $this->createAttempt($course, $quiz, $learner, $status),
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

    private function createAttempt(Course $course, CQuiz $quiz, User $learner, string $status): int
    {
        $attempt = (new TrackEExercise())
            ->setQuiz($quiz)
            ->setCourse($course)
            ->setSession(null)
            ->setUser($learner)
            ->setUserIp('203.0.113.7')
            ->setScore(0.0)
            ->setMaxScore(10.0)
            ->setStatus($status)
            ->setDataTracking('')
            ->setStartDate(new DateTime('-2 hours'))
            ->setExeDate(new DateTime('-1 hour'))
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
