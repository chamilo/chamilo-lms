<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Service\Gradebook\GradebookLinkManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Once a Gradebook link (or its whole category) is locked, the grades that were published from the exercise must stop
 * moving: no attempt may be closed, rescored or deleted, one by one or in bulk — except by a platform administrator,
 * and only while the platform keeps the locking switch on.
 */
final class ExerciseGradebookLockApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const array LOCKED_ENDPOINTS = ['close', 'recalculate', 'delete', 'bulk_delete', 'bulk_recalculate', 'bulk_clean'];

    public function testLockedLinkBlocksEveryAttemptMutation(): void
    {
        $context = $this->createContext('glock_lnk', linkLocked: true);

        foreach (self::LOCKED_ENDPOINTS as $endpoint) {
            $response = $this->call($context['teacher'], $context, $endpoint);
            $this->assertResponseStatusCodeSame(400, $endpoint.' must be refused on a locked exercise.');
            $this->assertStringContainsString('locked by gradebook', $response->getContent(false));
        }

        $attempt = $this->reload($context['attemptId']);
        $this->assertNotNull($attempt, 'No attempt may be deleted.');
        $this->assertSame('incomplete', $attempt->getStatus(), 'No attempt may be closed.');
    }

    public function testLockedCategoryBlocksEvenWhenTheLinkItselfIsNot(): void
    {
        $context = $this->createContext('glock_cat', categoryLocked: true);

        foreach (['close', 'bulk_delete'] as $endpoint) {
            $this->call($context['teacher'], $context, $endpoint);
            $this->assertResponseStatusCodeSame(400);
        }
    }

    public function testUnlockedLinkDoesNotBlock(): void
    {
        $context = $this->createContext('glock_off');

        $this->call($context['teacher'], $context, 'close');

        $this->assertResponseIsSuccessful();
    }

    public function testAnotherExercisesLockDoesNotBlockThisOne(): void
    {
        $locked = $this->createContext('glock_oth', linkLocked: true);
        $free = $this->createQuiz($locked['course'], 'Gradebook free quiz');
        $attemptId = $this->createAttempt($locked['course'], $free, $locked['learner']);

        $this->call($locked['teacher'], ['quiz' => $free, 'attemptId' => $attemptId] + $locked, 'close');

        $this->assertResponseIsSuccessful();
    }

    public function testPlatformAdminBypassesTheLock(): void
    {
        $context = $this->createContext('glock_adm', linkLocked: true);
        $admin = $this->createUser('glock_adm_admin', '', '', 'ROLE_ADMIN');

        $this->call($admin, $context, 'close');

        $this->assertResponseIsSuccessful();
        $this->assertSame('', $this->reload($context['attemptId'])?->getStatus());
    }

    public function testTurningTheLockingSwitchOffReleasesTheExercise(): void
    {
        $context = $this->createContext('glock_sw', linkLocked: true);
        self::getContainer()->get(SettingsManager::class)->updateSetting('gradebook.gradebook_locking_enabled', 'false');

        $this->call($context['teacher'], $context, 'close');

        $this->assertResponseIsSuccessful();
    }

    /**
     * @param array{course: Course, quiz: CQuiz, attemptId: int, ...} $context
     */
    private function call(User $user, array $context, string $endpoint): ResponseInterface
    {
        $base = '/api/exercise/runtime/'.$context['quiz']->getIid();
        $query = '?cid='.$context['course']->getId().'&sid=0';
        $attempt = $base.'/attempt/'.$context['attemptId'];
        $payload = match ($endpoint) {
            'bulk_delete' => ['action' => 'delete_selected', 'attemptIds' => [$context['attemptId']]],
            'bulk_recalculate' => ['action' => 'recalculate_all'],
            'bulk_clean' => ['action' => 'clean_before_date', 'beforeDate' => '2999-01-01'],
            default => [],
        };
        $url = str_starts_with($endpoint, 'bulk_') ? $base.'/attempts/action'.$query : $attempt.'/'.$endpoint.$query;

        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('POST', $url, ['json' => $payload]);
    }

    /**
     * @return array{course: Course, quiz: CQuiz, teacher: User, learner: User, attemptId: int}
     */
    private function createContext(string $prefix, bool $linkLocked = false, bool $categoryLocked = false): array
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('gradebook.gradebook_locking_enabled', 'true');
        $settings->updateSetting('exercise.limit_exercise_teacher_access', 'false');
        $settings->updateSetting('exercise.disable_clean_exercise_results_for_teachers', 'false');

        $course = $this->createCourse('Gradebook lock '.$prefix);
        $teacher = $this->createUser($prefix.'_teacher', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser($prefix.'_learner');
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $quiz = $this->createQuiz($course, 'Gradebook lock quiz '.$prefix);

        $em = $this->getEntityManager();
        $category = (new GradebookCategory())
            ->setTitle('Lock category '.$prefix)
            ->setCourse($course)
            ->setWeight(100)
            ->setVisible(true)
            ->setLocked($categoryLocked ? 1 : 0)
        ;
        $em->persist($category);
        $link = (new GradebookLink())
            ->setType(1)
            ->setResourceNode($quiz->getResourceNode())
            ->setCourse($course)
            ->setCategory($category)
            ->setWeight(10)
            ->setVisible(1)
            ->setLocked($linkLocked ? 1 : 0)
            ->setCreatedAt(new DateTime())
        ;
        $em->persist($link);
        $em->flush();

        // The helper that every endpoint relies on must see the fixture the way the tests mean it.
        $this->assertNotEmpty(self::getContainer()->get(GradebookLinkManager::class)->findLinks($course, null, 1, (int) $quiz->getIid()));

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

    private function createAttempt(Course $course, CQuiz $quiz, User $learner): int
    {
        $attempt = (new TrackEExercise())
            ->setQuiz($quiz)
            ->setCourse($course)
            ->setSession(null)
            ->setUser($learner)
            ->setUserIp('203.0.113.7')
            ->setScore(0.0)
            ->setMaxScore(10.0)
            ->setStatus('incomplete')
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
