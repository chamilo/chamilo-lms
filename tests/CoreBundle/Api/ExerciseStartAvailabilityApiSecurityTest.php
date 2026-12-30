<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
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
use ChamiloSession;
use Closure;
use DateTime;
use Exercise;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * An attempt gives the learner the questions, so it must not start before the course offers the exercise: an exercise
 * hidden in the tool starts only from a learning path that the learner may open now, and the visibility set in a
 * session wins over the one of the base course.
 */
final class ExerciseStartAvailabilityApiSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const PUBLISHED = ResourceLink::VISIBILITY_PUBLISHED;
    private const DRAFT = ResourceLink::VISIBILITY_DRAFT;

    private Course $course;
    private User $learner;
    private CQuiz $quiz;

    #[DataProvider('closedLessons')]
    public function testAHiddenExerciseDoesNotStartFromALessonTheLearnerCannotOpen(Closure $close): void
    {
        $this->createExercise(self::DRAFT);
        [$lpId, $query] = $this->createLesson();
        $close($this->getEntityManager()->find(CLp::class, $lpId));
        $this->getEntityManager()->flush();

        $this->assertRefused($query);
        $this->assertRefused(preg_replace('/&learnpath_item_view_id=\d+/', '', $query));
    }

    public static function closedLessons(): iterable
    {
        yield 'not started' => [static fn (CLp $lp) => $lp->setPublishedOn(new DateTime('+1 day'))];

        yield 'expired' => [static fn (CLp $lp) => $lp->setExpiredOn(new DateTime('-1 day'))];

        yield 'only for subscribed users' => [static fn (CLp $lp) => $lp->setSubscribeUsers(1)];

        yield 'draft' => [static fn (CLp $lp) => $lp->getResourceNode()->getResourceLinks()->first()->setVisibility(self::DRAFT)];
    }

    public function testAHiddenExerciseDoesNotStartWhileThePrerequisiteOfTheLessonIsPending(): void
    {
        $this->createExercise(self::DRAFT);
        [$first] = $this->createLesson();
        [$second, $query] = $this->createLesson();
        $em = $this->getEntityManager();
        $em->find(CLp::class, $second)->setPrerequisite($first);
        $em->flush();

        $this->assertRefused($query);

        $em = $this->getEntityManager();
        $em->getRepository(CLpView::class)->findOneBy(['lp' => $first])->setProgress(100);
        $em->flush();
        $this->assertStarts($query);
    }

    public function testAHiddenExerciseStillStartsFromAnOpenLesson(): void
    {
        $this->createExercise(self::DRAFT);
        [, $query] = $this->createLesson();

        $this->assertStarts($query);
        $this->assertRefused('', 403);
    }

    public function testAPublishedExerciseDoesNotDependOnTheLesson(): void
    {
        $this->createExercise(self::PUBLISHED);
        [$lpId, $query] = $this->createLesson();
        $this->getEntityManager()->find(CLp::class, $lpId)->setExpiredOn(new DateTime('-1 day'));
        $this->getEntityManager()->flush();

        $this->assertStarts($query);
    }

    /**
     * The learner does not lose the attempt because the lesson closes while they answer.
     */
    public function testARunningAttemptGoesOnAfterTheLessonCloses(): void
    {
        $this->createExercise(self::DRAFT);
        [$lpId, $query] = $this->createLesson();
        $attemptId = $this->assertStarts($query);
        $this->getEntityManager()->find(CLp::class, $lpId)->setExpiredOn(new DateTime('-1 minute'));
        $this->getEntityManager()->flush();

        [$status, $resumed] = $this->call('POST', '/attempt', $query);
        $this->assertSame(201, $status);
        $this->assertSame($attemptId, $resumed['attemptId']);
        $this->assertTrue($this->call('GET', '', $query)[1]['canStartAttempt'], 'The attempt can be resumed.');
        $this->assertTrue($this->call('GET', '/overview', $query)[1]['canStart'], 'The attempt can be resumed.');
        $this->assertSame(201, $this->call('POST', '/attempt/'.$attemptId.'/finish', $query)[0]);

        $this->assertFalse($this->call('GET', '/attempt/'.$attemptId.'/result', $query)[1]['finalActions']['canTryAgain']);
        $this->assertRefused($query);
    }

    #[DataProvider('sessionLinks')]
    public function testTheVisibilityOfTheSessionWins(int $base, ?int $own, bool $visible): void
    {
        $this->createExercise($base);
        $session = $this->createCurrentSession($own);
        $sid = (int) $session->getId();

        $list = $this->call('GET', null, '', $sid, '/api/exercise/list')[1]['items'];
        $this->assertCount($visible ? 1 : 0, $list, 'The list and the start use the same rule.');

        if ($visible) {
            $this->assertStarts('', $sid);
        } else {
            $this->assertRefused('', 403, $sid);
        }
    }

    #[DataProvider('sessionLinks')]
    public function testTheVisibilityOfTheSessionWinsInTheLegacyPlayer(int $base, ?int $own, bool $visible): void
    {
        $this->createExercise($base);
        $sid = (int) $this->createCurrentSession($own)->getId();
        $this->startLegacySession();
        $exercise = new Exercise((int) $this->course->getId());
        $exercise->read((int) $this->quiz->getIid(), false);

        ChamiloSession::write('sid', $sid);
        $this->assertSame($visible, $exercise->is_visible(0, 0, 0, false)['value']);

        // The page keeps the object in the PHP session, so the answer of one context must not stay for the next one
        ChamiloSession::write('sid', 0);
        $this->assertSame(self::PUBLISHED === $base, $exercise->is_visible(0, 0, 0, false)['value']);
    }

    public static function sessionLinks(): iterable
    {
        yield 'hidden in the session' => [self::PUBLISHED, self::DRAFT, false];

        yield 'published in the session' => [self::DRAFT, self::PUBLISHED, true];

        yield 'no link of its own, published' => [self::PUBLISHED, null, true];

        yield 'no link of its own, hidden' => [self::DRAFT, null, false];
    }

    public function testALessonHiddenInTheSessionDoesNotOpenItsHiddenExercise(): void
    {
        $this->createExercise(self::DRAFT);
        $session = $this->createCurrentSession(null);
        [$lpId, $query] = $this->createLesson($session);
        $this->assertStarts($query, (int) $session->getId());

        $em = $this->getEntityManager();
        $em->createQuery('DELETE FROM '.TrackEExercise::class.' a WHERE a.quiz = :quiz')->execute(['quiz' => $this->quiz->getIid()]);
        $this->addSessionLink($em->find(CLp::class, $lpId), (int) $session->getId(), self::DRAFT);

        $this->assertRefused($query, null, (int) $session->getId());
    }

    public function testATeacherHidesAndShowsTheExerciseInTheSessionOnly(): void
    {
        $this->createExercise(self::PUBLISHED);
        $sid = (int) $this->createCurrentSession(null)->getId();
        $admin = $this->createUser('start_admin', '', '', 'ROLE_ADMIN');
        $toggle = fn (): string => $this->call('POST', null, '', $sid, '/api/exercise/list/action', $admin, [
            'action' => 'toggle_visibility',
            'exerciseId' => (int) $this->quiz->getIid(),
        ])[1]['message'];

        $this->assertSame('Exercise hidden', $toggle());
        $this->assertRefused('', 403, $sid);
        $items = $this->call('GET', null, '', $sid, '/api/exercise/list', $admin)[1]['items'];
        $this->assertSame([false], array_column($items, 'visible'));

        $this->assertSame('Exercise visible', $toggle(), 'What the session hides, the session can show again.');
        $this->assertStarts('', $sid);
    }

    private function assertStarts(string $query, int $sid = 0): int
    {
        $before = $this->countAttempts();
        [$status, $body] = $this->call('POST', '/attempt', $query, $sid);
        $this->assertSame(201, $status);
        $this->assertTrue($body['success']);
        $this->assertSame($before + 1, $this->countAttempts());

        return (int) $body['attemptId'];
    }

    /**
     * @param ?int $readStatus status of the runtime and the overview, when the learner cannot even read them
     */
    private function assertRefused(string $query, ?int $readStatus = null, int $sid = 0): void
    {
        $before = $this->countAttempts();
        $this->assertSame(403, $this->call('POST', '/attempt', $query, $sid)[0]);
        $this->assertSame($before, $this->countAttempts(), 'A refused start leaves no attempt.');

        foreach (['' => 'canStartAttempt', '/overview' => 'canStart'] as $path => $flag) {
            [$status, $body] = $this->call('GET', $path, $query, $sid);
            if (null !== $readStatus) {
                $this->assertSame($readStatus, $status);
            }
            $this->assertFalse($body[$flag] ?? false, 'The page does not offer a start that is refused.');
        }
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function call(string $method, ?string $path, string $query = '', int $sid = 0, ?string $url = null, ?User $user = null, array $json = []): array
    {
        $base = '/overview' === $path
            ? '/api/exercise/overview/'.$this->quiz->getIid()
            : '/api/exercise/runtime/'.$this->quiz->getIid().$path;
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user ?? $this->learner))->request(
            $method,
            ($url ?? $base).'?cid='.$this->course->getId().'&sid='.$sid.$query,
            'POST' === $method ? ['json' => $json] : [],
        );

        return [$response->getStatusCode(), json_decode($response->getContent(false), true) ?? []];
    }

    private function countAttempts(): int
    {
        return $this->getEntityManager()->getRepository(TrackEExercise::class)->count(['quiz' => $this->quiz->getIid()]);
    }

    private function startLegacySession(): void
    {
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $request = Request::create('/main/exercise/exercise_submit.php');
        $request->setSession(new HttpSession(new MockArraySessionStorage()));
        Container::setSession($request->getSession());
        Container::setRequest($request);
        $container->get('request_stack')->push($request);
    }

    private function createExercise(int $visibility): void
    {
        $em = $this->getEntityManager();
        $this->course = $this->createCourse('Start availability');
        $this->learner = $this->createUser('start_learner');
        $this->course->addUserAsStudent($this->learner);
        $em->flush();

        $this->quiz = (new CQuiz())
            ->setTitle('Exam')
            ->setCreator($this->getAdmin())
            ->setParent($this->course)
            ->addCourseLink($this->course, null, null, $visibility)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($this->quiz);

        $question = (new CQuizQuestion())
            ->setQuestion('What is 2 + 2?')
            ->setType(1)
            ->setLevel(1)
            ->setPosition(1)
            ->setExtra('')
            ->setPonderation(10.0)
            ->setCreator($this->getAdmin())
            ->setParent($this->course)
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CQuizQuestionRepository::class)->create($question);
        $em->persist(
            (new CQuizAnswer())
                ->setQuestion($question)
                ->setAnswer('4')
                ->setCorrect(1)
                ->setComment('')
                ->setPonderation(10.0)
                ->setPosition(1)
        );
        $em->persist((new CQuizRelQuestion())->setQuiz($this->quiz)->setQuestion($question)->setQuestionOrder(1));
        $em->flush();
    }

    /**
     * An open session with the learner, where the exercise gets a link of its own when $visibility is given.
     */
    private function createCurrentSession(?int $visibility): Session
    {
        $session = $this->createSession('Start availability')
            ->setVisibility(Session::AVAILABLE)
            ->setAccessStartDate(new DateTime('-1 day'))
            ->setAccessEndDate(new DateTime('+1 day'))
        ;
        $session->addCourse($this->course);
        $session->addUserInSession(Session::STUDENT, $this->learner);
        $session->addUserInCourse(Session::STUDENT, $this->learner, $this->course);
        $this->getEntityManager()->flush();

        if (null !== $visibility) {
            $this->addSessionLink($this->quiz, (int) $session->getId(), $visibility);
        }

        return $session;
    }

    private function addSessionLink(CLp|CQuiz $resource, int $sessionId, int $visibility): void
    {
        $em = $this->getEntityManager();
        $resource = $em->find($resource::class, $resource->getIid());
        $resource->getResourceNode()->addResourceLink(
            (new ResourceLink())
                ->setCourse($em->find(Course::class, $this->course->getId()))
                ->setSession($em->find(Session::class, $sessionId))
                ->setVisibility($visibility)
        );
        $em->flush();
    }

    /**
     * A published lesson of the base course with the exercise, opened by the learner.
     *
     * @return array{0: int, 1: string} its id and the query of the exercise inside it
     */
    private function createLesson(?Session $session = null): array
    {
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $this->course->getId());

        $lp = (new CLp())
            ->setTitle('Lesson with the exam')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);

        $itemRepo = self::getContainer()->get(CLpItemRepository::class);
        $item = (new CLpItem())
            ->setLp($lp)
            ->setParent($itemRepo->getRootItem((int) $lp->getIid()))
            ->setItemType('quiz')
            ->setTitle('Exam')
            ->setPath((string) $this->quiz->getIid())
            ->setRef((string) $this->quiz->getIid())
            ->setDisplayOrder(1)
            ->setPrerequisite('')
        ;
        $itemRepo->create($item);

        $view = (new CLpView())
            ->setUser($em->find(User::class, $this->learner->getId()))
            ->setLp($lp)
            ->setCourse($course)
            ->setSession($session)
            ->setViewCount(1)
            ->setLastItem(0)
        ;
        $itemView = (new CLpItemView())
            ->setItem($item)
            ->setView($view)
            ->setViewCount(1)
            ->setStartTime(0)
            ->setTotalTime(0)
            ->setScore(0.0)
        ;
        $em->persist($view);
        $em->persist($itemView);
        $em->flush();

        return [
            (int) $lp->getIid(),
            '&origin=learnpath&learnpath_id='.$lp->getIid().'&learnpath_item_id='.$item->getIid().'&learnpath_item_view_id='.$itemView->getIid(),
        ];
    }
}
