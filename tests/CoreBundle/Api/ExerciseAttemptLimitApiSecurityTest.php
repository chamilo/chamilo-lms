<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Component\HttpFoundation\Response;

/**
 * Regression test for the attempt-limit bypass on
 * POST /api/exercise/runtime/{exerciseId}/attempt.
 *
 * Attempts are counted per (origLpId, origLpItemId, origLpItemViewId). The processor used to read
 * that triple straight from the query string and seal the new row with it, so a learner who had
 * already spent every allowed attempt could append a never-seen id (e.g.
 * ?learnpath_item_view_id=7) to open a fresh, private, empty counter and take the test again — an
 * unlimited number of times, each result feeding the gradebook.
 *
 * The processor must now resolve the triple through a validated lookup: a forged id resolves to the
 * plain exercise-tool context (0, 0, 0) and hits the same exhausted counter, while a real in-lesson
 * attempt keeps its own separate counter.
 */
final class ExerciseAttemptLimitApiSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testPlainSecondAttemptIsRejected(): void
    {
        $context = $this->createExerciseWithOneAttemptLimit('plain');
        $this->consumeAllowedAttempt($context);

        $before = $this->countUserAttempts($context['quiz'], $context['student']);
        $payload = $this->postAttempt($context, '');

        $this->assertFalse($payload['success']);
        $this->assertSame('legacy_required', $payload['status']);
        $this->assertSame($before, $this->countUserAttempts($context['quiz'], $context['student']));
    }

    public function testForgedViewIdDoesNotBypassTheLimit(): void
    {
        $context = $this->createExerciseWithOneAttemptLimit('viewid');
        $this->consumeAllowedAttempt($context);

        $before = $this->countUserAttempts($context['quiz'], $context['student']);
        $payload = $this->postAttempt($context, '&learnpath_item_view_id=7');

        $this->assertFalse($payload['success'], 'A forged learnpath_item_view_id must not open a new attempt counter.');
        $this->assertSame('legacy_required', $payload['status']);
        $this->assertSame(
            $before,
            $this->countUserAttempts($context['quiz'], $context['student']),
            'No attempt row may be created for the rejected request.'
        );
    }

    public function testForgedFullTripleDoesNotBypassTheLimit(): void
    {
        $context = $this->createExerciseWithOneAttemptLimit('triple');
        $this->consumeAllowedAttempt($context);

        $before = $this->countUserAttempts($context['quiz'], $context['student']);
        $payload = $this->postAttempt(
            $context,
            '&learnpath_id=999999&learnpath_item_id=999999&learnpath_item_view_id=999999'
        );

        $this->assertFalse($payload['success'], 'A fully forged learning-path triple must not open a new attempt counter.');
        $this->assertSame('legacy_required', $payload['status']);
        $this->assertSame($before, $this->countUserAttempts($context['quiz'], $context['student']));
    }

    public function testLegitimateLearnpathAttemptKeepsItsOwnCounter(): void
    {
        $context = $this->createExerciseWithOneAttemptLimit('lesson');
        $this->consumeAllowedAttempt($context);

        // A real lesson attempt carries the three ids of a published quiz item opened by this user,
        // so it must still be allowed: it counts against its own (lpId, lpItemId, lpItemViewId)
        // counter, separate from the exhausted exercise-tool one.
        [$lpId, $lpItemId, $lpItemViewId] = $this->createLearnpathQuizContext($context);

        $before = $this->countUserAttempts($context['quiz'], $context['student']);
        $payload = $this->postAttempt(
            $context,
            \sprintf('&learnpath_id=%d&learnpath_item_id=%d&learnpath_item_view_id=%d', $lpId, $lpItemId, $lpItemViewId)
        );

        $this->assertTrue($payload['success'], 'A legitimate in-lesson attempt must still be allowed.');
        $this->assertSame('incomplete', $payload['status']);
        $this->assertSame(
            $before + 1,
            $this->countUserAttempts($context['quiz'], $context['student']),
            'The legitimate in-lesson attempt is created.'
        );

        $created = $this->getEntityManager()->getRepository(TrackEExercise::class)->find((int) $payload['attemptId']);
        $this->assertInstanceOf(TrackEExercise::class, $created);
        $this->assertSame($lpId, (int) $created->getOrigLpId());
        $this->assertSame($lpItemId, (int) $created->getOrigLpItemId());
        $this->assertSame($lpItemViewId, (int) $created->getOrigLpItemViewId(), 'The row is sealed with the validated view id.');
    }

    /**
     * The ids of the lesson are optional when the attempt starts, and the lesson receives it when it ends. That
     * must not free the counter where it started again and again.
     */
    public function testFinishingInsideALessonDoesNotFreeTheLimit(): void
    {
        $context = $this->createExerciseWithOneAttemptLimit('finish');
        [$lpId, $lpItemId, $lpItemViewId] = $this->createLearnpathQuizContext($context);
        $lesson = \sprintf('&learnpath_id=%d&learnpath_item_id=%d&learnpath_item_view_id=%d', $lpId, $lpItemId, $lpItemViewId);

        $first = $this->consumeAllowedAttempt($context, '', $lesson);
        $second = $this->consumeAllowedAttempt($context, '', $lesson);

        $em = $this->getEntityManager();
        $em->clear();
        $this->assertSame($lpItemViewId, (int) $em->find(TrackEExercise::class, $first)->getOrigLpItemViewId());
        $this->assertSame(0, (int) $em->find(TrackEExercise::class, $second)->getOrigLpItemViewId(), 'The lesson has no room left.');

        $this->assertFalse($this->postAttempt($context, '')['success']);
        $this->assertFalse($this->postAttempt($context, $lesson)['success']);
    }

    /**
     * An attempt cannot start in a lesson that is not published, so it cannot end in one to free the limit.
     */
    public function testFinishingInsideADraftLessonDoesNotFreeTheLimit(): void
    {
        $context = $this->createExerciseWithOneAttemptLimit('finish_draft');
        [$lpId, $lpItemId, $lpItemViewId] = $this->createLearnpathQuizContext($context);
        $em = $this->getEntityManager();
        $em->find(CLp::class, $lpId)->getResourceNode()->getResourceLinks()->first()->setVisibility(ResourceLink::VISIBILITY_DRAFT);
        $em->flush();

        $attemptId = $this->consumeAllowedAttempt(
            $context,
            '',
            \sprintf('&learnpath_id=%d&learnpath_item_id=%d&learnpath_item_view_id=%d', $lpId, $lpItemId, $lpItemViewId)
        );

        $em = $this->getEntityManager();
        $em->clear();
        $this->assertSame(0, (int) $em->find(TrackEExercise::class, $attemptId)->getOrigLpItemViewId());
        $this->assertFalse($this->postAttempt($context, '')['success']);
    }

    public function testFinishingLearnpathQuizRebasesTheElapsedTimeCursor(): void
    {
        $context = $this->createExerciseWithAttemptLimit('lp_time', 0);
        [$lpId, $lpItemId, $lpItemViewId] = $this->createLearnpathQuizContext($context, true);
        $query = '?cid='.$context['course']->getId().'&sid=0&origin=learnpath&learnpath_id='.$lpId.'&learnpath_item_id='.$lpItemId.'&learnpath_item_view_id='.$lpItemViewId;
        $token = $this->getUserTokenFromUser($context['student']);
        $baseUrl = '/api/exercise/runtime/'.$context['quiz']->getIid();
        $start = $this->createClientWithCredentials($token)
            ->request('POST', $baseUrl.'/attempt'.$query, ['json' => []])->toArray()
        ;
        $this->assertTrue($start['success']);
        $attemptId = (int) $start['attemptId'];

        $em = $this->getEntityManager();
        $attempt = $em->find(TrackEExercise::class, $attemptId);
        $itemView = $em->find(CLpItemView::class, $lpItemViewId);
        $this->assertInstanceOf(TrackEExercise::class, $attempt);
        $this->assertInstanceOf(CLpItemView::class, $itemView);
        $now = time();
        // Simulate two minutes already recorded by LP heartbeats and a third minute not yet recorded.
        $attempt->setStartDate((new DateTime())->setTimestamp($now - 180))->setExpiredTimeControl(null);
        $itemView->setTotalTime(120)->setStartTime($now - 60);
        $em->flush();

        $finish = $this->createClientWithCredentials($token)
            ->request('POST', $baseUrl.'/attempt/'.$attemptId.'/finish'.$query, ['json' => []])->toArray()
        ;
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertTrue($finish['success']);
        $em = $this->getEntityManager();
        $em->clear();
        $attempt = $em->find(TrackEExercise::class, $attemptId);
        $itemView = $em->find(CLpItemView::class, $lpItemViewId);
        $this->assertGreaterThanOrEqual(180, (int) $attempt->getExeDuration());
        $this->assertSame((int) $attempt->getExeDuration(), (int) $itemView->getTotalTime());
        $this->assertGreaterThanOrEqual($now, (int) $itemView->getStartTime(), 'The next LP heartbeat must not start from the pre-finish timestamp.');
        $this->assertLessThanOrEqual(time(), (int) $itemView->getStartTime());
        $duration = (int) $attempt->getExeDuration();
        $cursor = (int) $itemView->getStartTime();

        $syncUrl = '/api/learning_paths/'.$lpId.'/runtime/sync?cid='.$context['course']->getId().'&sid=0&gid=0';
        $this->createClientWithCredentials($token)->request('POST', $syncUrl, ['json' => ['itemId' => $lpItemId]]);
        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $em = $this->getEntityManager();
        $em->clear();
        $itemView = $em->find(CLpItemView::class, $lpItemViewId);
        $this->assertInstanceOf(CLpItemView::class, $itemView);
        $this->assertGreaterThanOrEqual($duration, (int) $itemView->getTotalTime());
        $this->assertLessThanOrEqual($duration + max(0, time() - $cursor), (int) $itemView->getTotalTime());
    }

    public function testLearnpathResultAllowsRetryInTheSameItemView(): void
    {
        $context = $this->createExerciseWithAttemptLimit('lp_retry', 0);
        [$lpId, $lpItemId, $lpItemViewId] = $this->createLearnpathQuizContext($context, true);
        $query = \sprintf('&origin=learnpath&learnpath_id=%d&learnpath_item_id=%d&learnpath_item_view_id=%d', $lpId, $lpItemId, $lpItemViewId);
        $attemptId = $this->consumeAllowedAttempt($context, $query);

        $actions = $this->getResultActions($context, $attemptId, $query);
        $this->assertTrue($actions['isLearningPathAttempt']);
        $this->assertFalse($actions['showFinalActions'], 'Do not show the standalone course navigation inside a lesson.');
        $this->assertTrue($actions['canTryAgain']);
        $this->assertNull($actions['remainingAttempts']);

        $retry = $this->postAttempt($context, $query);
        $this->assertTrue($retry['success']);
        $this->assertNotSame($attemptId, (int) $retry['attemptId']);
        $created = $this->getEntityManager()->find(TrackEExercise::class, (int) $retry['attemptId']);
        $this->assertInstanceOf(TrackEExercise::class, $created);
        $this->assertSame($lpId, (int) $created->getOrigLpId());
        $this->assertSame($lpItemId, (int) $created->getOrigLpItemId());
        $this->assertSame($lpItemViewId, (int) $created->getOrigLpItemViewId());
    }

    public function testLearnpathResultDoesNotOfferRetryAfterTheLimit(): void
    {
        $context = $this->createExerciseWithOneAttemptLimit('lp_retry_limit');
        [$lpId, $lpItemId, $lpItemViewId] = $this->createLearnpathQuizContext($context, true);
        $query = \sprintf('&origin=learnpath&learnpath_id=%d&learnpath_item_id=%d&learnpath_item_view_id=%d', $lpId, $lpItemId, $lpItemViewId);
        $attemptId = $this->consumeAllowedAttempt($context, $query);

        $actions = $this->getResultActions($context, $attemptId, $query);
        $this->assertFalse($actions['canTryAgain']);
        $this->assertSame(0, $actions['remainingAttempts']);
        $this->assertFalse($this->postAttempt($context, $query)['success']);
    }

    public function testLearnpathResultAllowsRetryUntilTheFiniteLimitIsReached(): void
    {
        $context = $this->createExerciseWithAttemptLimit('lp_retry_finite', 2);
        [$lpId, $lpItemId, $lpItemViewId] = $this->createLearnpathQuizContext($context, true);
        $query = \sprintf('&origin=learnpath&learnpath_id=%d&learnpath_item_id=%d&learnpath_item_view_id=%d', $lpId, $lpItemId, $lpItemViewId);
        $firstAttemptId = $this->consumeAllowedAttempt($context, $query);

        $actions = $this->getResultActions($context, $firstAttemptId, $query);
        $this->assertTrue($actions['canTryAgain']);
        $this->assertSame(1, $actions['remainingAttempts']);

        $secondAttemptId = $this->consumeAllowedAttempt($context, $query);
        $this->assertNotSame($firstAttemptId, $secondAttemptId);
        $actions = $this->getResultActions($context, $secondAttemptId, $query);
        $this->assertFalse($actions['canTryAgain']);
        $this->assertSame(0, $actions['remainingAttempts']);
    }

    public function testLearnpathResultDoesNotOfferRetryInSingleAttemptMode(): void
    {
        $context = $this->createExerciseWithAttemptLimit('lp_retry_single', 0);
        [$lpId, $lpItemId, $lpItemViewId] = $this->createLearnpathQuizContext($context);
        $query = \sprintf('&origin=learnpath&learnpath_id=%d&learnpath_item_id=%d&learnpath_item_view_id=%d', $lpId, $lpItemId, $lpItemViewId);
        $attemptId = $this->consumeAllowedAttempt($context, $query);

        $this->assertFalse($this->getResultActions($context, $attemptId, $query)['canTryAgain']);
    }

    public function testLearnpathResultDoesNotOfferRetryWithMissingOrForgedContext(): void
    {
        $context = $this->createExerciseWithAttemptLimit('lp_retry_forged', 0);
        [$lpId, $lpItemId, $lpItemViewId] = $this->createLearnpathQuizContext($context, true);
        $query = \sprintf('&origin=learnpath&learnpath_id=%d&learnpath_item_id=%d', $lpId, $lpItemId);
        $attemptId = $this->consumeAllowedAttempt($context, $query.'&learnpath_item_view_id='.$lpItemViewId);

        $this->assertFalse($this->getResultActions($context, $attemptId, '')['canTryAgain']);
        $this->assertFalse($this->getResultActions($context, $attemptId, $query.'&learnpath_item_view_id=999999')['canTryAgain']);
    }

    public function testStandaloneResultStillOffersRetry(): void
    {
        $context = $this->createExerciseWithAttemptLimit('standalone_retry', 0);
        $attemptId = $this->consumeAllowedAttempt($context);
        $actions = $this->getResultActions($context, $attemptId, '');
        $this->assertTrue($actions['showFinalActions']);
        $this->assertTrue($actions['canTryAgain']);
    }

    public function testRuntimeShowsStartButtonWhileAttemptsRemain(): void
    {
        $context = $this->createExerciseWithOneAttemptLimit('runtime_open');

        $payload = $this->getRuntime($context, '');

        $this->assertTrue($payload['canStartAttempt'], 'The Start button shows while an attempt is still available.');
    }

    public function testRuntimeHidesStartButtonWhenLimitReached(): void
    {
        $context = $this->createExerciseWithOneAttemptLimit('runtime_spent');
        $this->consumeAllowedAttempt($context);

        $payload = $this->getRuntime($context, '');

        $this->assertFalse($payload['canStartAttempt'], 'The Start button hides once the limit is spent.');
    }

    public function testRuntimeStartButtonStaysHiddenWithForgedViewId(): void
    {
        $context = $this->createExerciseWithOneAttemptLimit('runtime_forged');
        $this->consumeAllowedAttempt($context);

        $payload = $this->getRuntime($context, '&learnpath_item_view_id=7');

        $this->assertFalse($payload['canStartAttempt'], 'A forged view id must not bring the Start button back.');
    }

    /**
     * @param array{course: Course, quiz: CQuiz, student: User} $context
     *
     * @return array<string, mixed>
     */
    private function getResultActions(array $context, int $attemptId, string $extraQuery): array
    {
        $url = '/api/exercise/runtime/'.$context['quiz']->getIid().'/attempt/'.$attemptId.'/result?cid='.$context['course']->getId().'&sid=0'.$extraQuery;
        $response = $this
            ->createClientWithCredentials($this->getUserTokenFromUser($context['student']))
            ->request('GET', $url)
        ;
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        return $response->toArray()['finalActions'];
    }

    /**
     * @param array{course: Course, quiz: CQuiz, student: User} $context
     *
     * @return array<string, mixed>
     */
    private function getRuntime(array $context, string $extraQuery): array
    {
        $url = '/api/exercise/runtime/'.$context['quiz']->getIid().'?cid='.$context['course']->getId().'&sid=0'.$extraQuery;

        $response = $this
            ->createClientWithCredentials($this->getUserTokenFromUser($context['student']))
            ->request('GET', $url)
        ;

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        return $response->toArray();
    }

    /**
     * @param array{course: Course, quiz: CQuiz, student: User} $context
     *
     * @return array<string, mixed>
     */
    private function postAttempt(array $context, string $extraQuery): array
    {
        $url = '/api/exercise/runtime/'.$context['quiz']->getIid().'/attempt?cid='.$context['course']->getId().'&sid=0'.$extraQuery;

        $response = $this
            ->createClientWithCredentials($this->getUserTokenFromUser($context['student']))
            ->request('POST', $url, ['json' => []])
        ;

        // The processor always returns the representation (a rejection carries success=false in the
        // body), so API Platform answers 201 whether or not a new attempt was created.
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $response->toArray();
    }

    /**
     * @param array{course: Course, quiz: CQuiz, student: User} $context
     */
    private function consumeAllowedAttempt(array $context, string $extraQuery = '', ?string $finishQuery = null): int
    {
        $token = $this->getUserTokenFromUser($context['student']);
        $baseUrl = '/api/exercise/runtime/'.$context['quiz']->getIid();
        $contextQuery = '?cid='.$context['course']->getId().'&sid=0';
        $query = $contextQuery.$extraQuery;

        $start = $this
            ->createClientWithCredentials($token)
            ->request('POST', $baseUrl.'/attempt'.$query, ['json' => []])
            ->toArray()
        ;
        $this->assertTrue($start['success'], 'The first, allowed attempt must start.');

        $this
            ->createClientWithCredentials($token)
            ->request('POST', $baseUrl.'/attempt/'.$start['attemptId'].'/finish'.$contextQuery.($finishQuery ?? $extraQuery), ['json' => []])
        ;
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return (int) $start['attemptId'];
    }

    private function countUserAttempts(CQuiz $quiz, User $student): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(attempt.exeId)')
            ->from(TrackEExercise::class, 'attempt')
            ->andWhere('IDENTITY(attempt.quiz) = :quizId')
            ->andWhere('IDENTITY(attempt.user) = :userId')
            ->setParameter('quizId', (int) $quiz->getIid())
            ->setParameter('userId', (int) $student->getId())
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * @return array{course: Course, quiz: CQuiz, student: User}
     */
    private function createExerciseWithOneAttemptLimit(string $suffix): array
    {
        return $this->createExerciseWithAttemptLimit($suffix, 1);
    }

    /**
     * @return array{course: Course, quiz: CQuiz, student: User}
     */
    private function createExerciseWithAttemptLimit(string $suffix, int $maxAttempt): array
    {
        $em = $this->getEntityManager();

        $course = $this->createCourse('Attempt limit '.$suffix);
        $student = $this->createUser('attempt_limit_student_'.$suffix);
        $course->addUserAsStudent($student);
        $em->flush();

        $quiz = (new CQuiz())
            ->setTitle('Attempt limit quiz '.$suffix)
            ->setMaxAttempt($maxAttempt)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        $question = (new CQuizQuestion())
            ->setQuestion('What is 2 + 2?')
            ->setType(1)
            ->setLevel(1)
            ->setPosition(1)
            ->setExtra('')
            ->setPonderation(10.0)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizQuestionRepository::class)->create($question);

        $position = 1;
        foreach ([['4', 1, 10.0], ['5', 0, 0.0]] as [$answer, $correct, $weight]) {
            $em->persist(
                (new CQuizAnswer())
                    ->setQuestion($question)
                    ->setAnswer($answer)
                    ->setCorrect($correct)
                    ->setComment('')
                    ->setPonderation($weight)
                    ->setPosition($position)
            );
            ++$position;
        }

        $em->persist(
            (new CQuizRelQuestion())
                ->setQuiz($quiz)
                ->setQuestion($question)
                ->setQuestionOrder(1)
        );
        $em->flush();

        return ['course' => $course, 'quiz' => $quiz, 'student' => $student];
    }

    /**
     * Build a real learning path that publishes the exercise as a quiz item, plus the student's own
     * view of it, so the validated lookup accepts the triple.
     *
     * @param array{course: Course, quiz: CQuiz, student: User} $context
     *
     * @return array{0: int, 1: int, 2: int} the (lpId, lpItemId, lpItemViewId) triple
     */
    private function createLearnpathQuizContext(array $context, bool $allowMultipleAttempts = false): array
    {
        $em = $this->getEntityManager();

        // The HTTP calls that spent the allowed attempt rebooted the kernel, so the entities built
        // earlier are detached from the current manager. Reload them before persisting new links.
        $course = $em->find(Course::class, (int) $context['course']->getId());
        $student = $em->find(User::class, (int) $context['student']->getId());

        $lp = (new CLp())
            ->setTitle('Lesson with the quiz')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->setLpType(CLp::LP_TYPE)
            ->setPreventReinit(!$allowMultipleAttempts)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);

        $itemRepo = self::getContainer()->get(CLpItemRepository::class);
        $root = $itemRepo->getRootItem((int) $lp->getIid());

        $item = (new CLpItem())
            ->setLp($lp)
            ->setParent($root)
            ->setItemType('quiz')
            ->setTitle('Quiz step')
            ->setPath((string) $context['quiz']->getIid())
            ->setRef((string) $context['quiz']->getIid())
            ->setDisplayOrder(1)
            ->setPrerequisite('')
        ;
        $itemRepo->create($item);

        $lpView = (new CLpView())
            ->setUser($student)
            ->setLp($lp)
            ->setCourse($course)
            ->setViewCount(1)
            ->setLastItem(0)
        ;
        $em->persist($lpView);

        $itemView = (new CLpItemView())
            ->setItem($item)
            ->setView($lpView)
            ->setViewCount(1)
            ->setStartTime(0)
            ->setTotalTime(0)
            ->setScore(0.0)
        ;
        $em->persist($itemView);
        $em->flush();

        return [(int) $lp->getIid(), (int) $item->getIid(), (int) $itemView->getIid()];
    }
}
