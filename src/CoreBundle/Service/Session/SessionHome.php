<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Session;

use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseTimeSpentHelper;
use Chamilo\CoreBundle\Helpers\TrackingStatsHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\LearningPath\LearningPathCollectionProvider;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use DateTime;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * What a user finds in a session: the courses, the learning paths, the tests with his results, and his statistics.
 * It is the content of the former main/session/index.php.
 *
 * @phpstan-type Attempt array{id: int, courseId: int, quizId: int, userId: int, score: float, maxScore: float}
 */
final readonly class SessionHome
{
    /**
     * The tests whose score the learner must not see (or not until the last attempt).
     *
     * @see CQuiz::getResultsDisabled()
     */
    private const array HIDDEN_RESULTS = [1, 5];

    /**
     * The tests that count in the chart: the ones that show the score.
     */
    private const array CHART_RESULTS = [0, 2];

    public function __construct(
        private EntityManagerInterface $em,
        private AccessUrlHelper $accessUrlHelper,
        private SettingsManager $settingsManager,
        private RouterInterface $router,
        private CQuizRepository $quizRepository,
        private CLpRepository $learningPathRepository,
        private LearningPathCollectionProvider $learningPaths,
        private TrackingStatsHelper $trackingStats,
        private CourseTimeSpentHelper $timeSpent,
    ) {}

    /**
     * The courses of the session that the user can enter, in their order.
     *
     * @return Course[]
     */
    public function getCourses(Session $session, User $user, bool $all): array
    {
        $courses = [];
        foreach ($session->getCourses() as $relation) {
            $courses[] = [$relation->getPosition(), $relation->getCourse()];
        }
        usort($courses, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $courses = array_column($courses, 1);

        if ($all || $session->hasUserAsGeneralCoach($user)) {
            return $courses;
        }

        $subscribed = $this->getSubscribedCourseIds($session, $user);

        return array_values(array_filter(
            $courses,
            static fn (Course $course): bool => \in_array($course->getId(), $subscribed, true)
        ));
    }

    /**
     * @return int[]
     */
    public function getSubscribedCourseIds(Session $session, User $user): array
    {
        return array_map('intval', $this->em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(relation.course)')
            ->from(SessionRelCourseRelUser::class, 'relation')
            ->where('relation.session = :session')
            ->andWhere('relation.user = :user')
            ->setParameter('session', $session->getId())
            ->setParameter('user', $user->getId())
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * The sessions of the current access URL whose general tutor is the user, to go from one to another.
     *
     * @return array<int, array{id: int, title: string}>
     */
    public function getTutoredSessions(User $user): array
    {
        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'title' => (string) $row['title']],
            $this->em->createQueryBuilder()
                ->select('DISTINCT session.id, session.title')
                ->from(Session::class, 'session')
                ->innerJoin(SessionRelUser::class, 'relation', 'WITH', 'relation.session = session')
                ->innerJoin(AccessUrlRelSession::class, 'access', 'WITH', 'access.session = session')
                ->where('relation.user = :user')
                ->andWhere('relation.relationType = :type')
                ->andWhere('access.url = :url')
                ->setParameter('user', $user->getId())
                ->setParameter('type', Session::GENERAL_COACH)
                ->setParameter('url', $this->accessUrlHelper->getCurrentId())
                ->orderBy('session.title', 'ASC')
                ->getQuery()
                ->getArrayResult()
        );
    }

    /**
     * @param Course[] $courses
     *
     * @return array<string, mixed>
     */
    public function getContent(Session $session, User $user, array $courses): array
    {
        $attempts = $this->getAttempts($session);
        $participants = $this->getParticipantIds($session);
        $lastVisits = $this->getLastVisits($session, $user);
        $subscribed = $this->getSubscribedCourseIds($session, $user);
        $now = new DateTime();

        $courseRows = $learningPathRows = $newTests = $testRows = $statistics = $chart = [];
        foreach ($courses as $course) {
            $courseId = (int) $course->getId();
            $quizzes = $this->getQuizzes($course, $session);
            $learningPaths = $this->getLearningPathRows($course, $session, $user, $lastVisits[$courseId] ?? null);
            array_push($learningPathRows, ...$learningPaths);

            $courseRows[] = [
                'id' => $courseId,
                'title' => $course->getTitle(),
                'url' => $this->getCourseUrl($course, $session),
                'tests' => \count($quizzes),
                'learningPaths' => \count($learningPaths),
                // The first learning path that changed after the last visit of the user.
                'news' => array_values(array_filter(array_column($learningPaths, 'news')))[0] ?? null,
            ];

            $available = $answered = 0;
            foreach ($quizzes as $quiz) {
                $quizAttempts = array_values(array_filter(
                    $attempts,
                    static fn (array $attempt): bool => $attempt['courseId'] === $courseId && $attempt['quizId'] === (int) $quiz->getIid()
                ));
                $own = array_values(array_filter($quizAttempts, static fn (array $attempt): bool => $attempt['userId'] === $user->getId()));

                $rows = $this->getTestRows($quiz, $course, $session, $own, $quizAttempts, $participants, $now);
                if ([] === $own) {
                    array_push($newTests, ...$rows);
                } else {
                    array_push($testRows, ...$rows);
                }

                if (($quiz->getStartTime() ?? $now) <= $now && ($quiz->getEndTime() ?? $now) >= $now) {
                    ++$available;
                    $answered += [] === $own ? 0 : 1;
                }
                if (\in_array($courseId, $subscribed, true) && \in_array((int) $quiz->getResultsDisabled(), self::CHART_RESULTS, true)) {
                    $chart[] = $this->getChartPoint($quiz, $course, $own, $quizAttempts, \count($participants));
                }
            }

            if (\in_array($courseId, $subscribed, true)) {
                $courseAttempts = array_filter($attempts, static fn (array $attempt): bool => $attempt['courseId'] === $courseId);
                $statistics[] = [
                    'id' => $courseId,
                    'title' => $course->getTitle(),
                    'url' => $this->getCourseUrl($course, $session),
                    'tests' => $available,
                    'newTests' => $available - $answered,
                    'myAverage' => $this->getAverage(array_filter($courseAttempts, static fn (array $attempt): bool => $attempt['userId'] === $user->getId())),
                    'average' => $this->getAverage($courseAttempts),
                    'time' => $this->timeSpent->getRecordedSeconds((int) $user->getId(), $courseId, (int) $session->getId()),
                    'progress' => $this->trackingStats->getUserVisibleLpProgress((int) $user->getId(), $course, $session) ?? 0.0,
                    'score' => $this->trackingStats->getUserLpScore((int) $user->getId(), $course, $session),
                    'lastVisit' => $this->toIso($lastVisits[$courseId] ?? null),
                ];
            }
        }

        usort($testRows, static fn (array $a, array $b): int => ($a['date'] ?? '') <=> ($b['date'] ?? ''));
        usort($chart, static fn (array $a, array $b): int => ($a['date'] ?? '') <=> ($b['date'] ?? ''));

        return [
            'courses' => $courseRows,
            'learningPaths' => $learningPathRows,
            'exercises' => [...$newTests, ...$testRows],
            'statistics' => $statistics,
            'chart' => $chart,
        ];
    }

    public function getCourseUrl(Course $course, Session $session): string
    {
        return '/course/'.$course->getId().'/home?sid='.$session->getId().'&gid=0';
    }

    /**
     * The tabs that the platform hides, by their position: 0 what is left to do, 1 courses, 2 learning paths,
     * 3 tests, 4 statistics.
     *
     * @return int[]
     */
    public function getHiddenTabs(): array
    {
        $setting = $this->settingsManager->getSetting('session.hide_tab_list', true);
        if (\is_string($setting)) {
            // An array in JSON, or the numbers alone.
            preg_match_all('/\d+/', $setting, $matches);
            $setting = $matches[0];
        }

        return \is_array($setting) ? array_values(array_map('intval', $setting)) : [];
    }

    /**
     * The columns of the statistics that the platform hides, when it says which ones to show.
     *
     * @return string[]
     */
    public function getHiddenStatisticsColumns(): array
    {
        $setting = $this->settingsManager->getSetting('session.tracking_columns', true);
        $setting = \is_string($setting) ? json_decode($setting, true) : $setting;
        $columns = \is_array($setting) ? ($setting['course_session'] ?? null) : null;
        if (!\is_array($columns) || [] === $columns) {
            return [];
        }

        return array_values(array_filter(
            ['course_title', 'published_exercises', 'new_exercises', 'my_average', 'average_exercise_result', 'time_spent', 'lp_progress', 'score', 'best_score', 'last_connection', 'details'],
            static fn (string $column): bool => empty($columns[$column])
        ));
    }

    /**
     * @return CQuiz[]
     */
    private function getQuizzes(Course $course, Session $session): array
    {
        return $this->quizRepository->getResourcesByCourse($course, $session)
            ->andWhere('links.deletedAt IS NULL')
            ->andWhere('links.endVisibilityAt IS NULL')
            ->andWhere('links.visibility = '.ResourceLink::VISIBILITY_PUBLISHED)
            ->orderBy('resource.title', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * The finished attempts of the session, out of the learning paths.
     *
     * @return Attempt[]
     */
    private function getAttempts(Session $session): array
    {
        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'courseId' => (int) $row['courseId'],
                'quizId' => (int) $row['quizId'],
                'userId' => (int) $row['userId'],
                'score' => (float) $row['score'],
                'maxScore' => (float) $row['maxScore'],
            ],
            $this->em->createQueryBuilder()
                ->select('e.exeId AS id', 'IDENTITY(e.course) AS courseId', 'IDENTITY(e.quiz) AS quizId', 'IDENTITY(e.user) AS userId', 'e.score', 'e.maxScore')
                ->from(TrackEExercise::class, 'e')
                ->where("e.status = ''")
                ->andWhere('e.session = :session')
                ->andWhere('e.origLpId = 0')
                ->andWhere('e.origLpItemId = 0')
                ->orderBy('e.exeId', 'ASC')
                ->setParameter('session', $session->getId())
                ->getQuery()
                ->getArrayResult()
        );
    }

    /**
     * @return int[]
     */
    private function getParticipantIds(Session $session): array
    {
        return array_map('intval', $this->em->createQueryBuilder()
            ->select('DISTINCT IDENTITY(relation.user)')
            ->from(SessionRelUser::class, 'relation')
            ->innerJoin('relation.user', 'user')
            ->where('relation.session = :session')
            ->andWhere('user.active <> :deleted')
            ->setParameter('session', $session->getId())
            ->setParameter('deleted', User::SOFT_DELETED)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * @return array<int, DateTime>
     */
    private function getLastVisits(Session $session, User $user): array
    {
        return array_map(
            static fn (string $date): DateTime => new DateTime($date),
            array_filter($this->em->getConnection()->fetchAllKeyValue(
                'SELECT c_id, MAX(logout_course_date) FROM track_e_course_access WHERE user_id = ? AND session_id = ? GROUP BY c_id',
                [$user->getId(), $session->getId()]
            ))
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getLearningPathRows(Course $course, Session $session, User $user, ?DateTime $lastVisit): array
    {
        $now = new DateTime();
        $learningPaths = array_filter(
            $this->learningPaths->getForCompletion($course, $session, $user),
            static fn (CLp $learningPath): bool => ($learningPath->getPublishedOn() ?? $now) <= $now
                && ($learningPath->getExpiredOn() ?? $now) >= $now
        );
        $progress = $this->learningPathRepository->lastProgressForUser($learningPaths, $user, $session);

        $rows = [];
        foreach ($learningPaths as $learningPath) {
            $node = $learningPath->getResourceNode();
            $created = $node?->getCreatedAt();
            $updated = $node?->getUpdatedAt();
            $changed = max($created, $updated);
            // Creating one saves it more than once, in the same seconds.
            $isUpdated = null !== $created && null !== $updated && $updated->getTimestamp() - $created->getTimestamp() > 60;
            $rows[] = [
                'id' => (int) $learningPath->getIid(),
                'title' => $learningPath->getTitle(),
                'date' => $this->toIso($learningPath->getPublishedOn()),
                'courseId' => (int) $course->getId(),
                'courseTitle' => $course->getTitle(),
                'courseUrl' => $this->getCourseUrl($course, $session),
                'url' => $this->learningPathRepository->getLink($learningPath, $this->router, [
                    'cid' => $course->getId(),
                    'sid' => $session->getId(),
                    'gid' => 0,
                ]),
                'progress' => $progress[(int) $learningPath->getIid()] ?? 0,
                'news' => null !== $changed && (null === $lastVisit || $lastVisit < $changed)
                    ? ['updated' => $isUpdated, 'date' => $this->toIso($changed)]
                    : null,
            ];
        }

        return $rows;
    }

    /**
     * One row for each attempt of the user or, without any, one for the test if it has started.
     *
     * @param Attempt[] $own
     * @param Attempt[] $all
     * @param int[]     $participants
     *
     * @return array<int, array<string, mixed>>
     */
    private function getTestRows(CQuiz $quiz, Course $course, Session $session, array $own, array $all, array $participants, DateTime $now): array
    {
        $context = ['cid' => $course->getId(), 'sid' => $session->getId(), 'gid' => 0];
        $row = [
            'key' => 'test-'.$quiz->getIid(),
            'attempted' => false,
            'date' => $this->toIso($quiz->getStartTime()),
            'courseTitle' => $course->getTitle(),
            'title' => $quiz->getTitle(),
            'url' => $this->quizRepository->getLink($quiz, $this->router, $context),
            'attempt' => null,
            'result' => null,
            'best' => null,
            'position' => null,
        ];
        if ([] === $own) {
            return ($quiz->getStartTime() ?? $now) > $now ? [] : [$row];
        }

        $hidden = \in_array((int) $quiz->getResultsDisabled(), self::HIDDEN_RESULTS, true);
        $best = $this->getBest($all);
        $rows = [];
        foreach ($own as $index => $attempt) {
            $rows[] = array_replace($row, [
                'key' => 'attempt-'.$attempt['id'],
                'attempted' => true,
                'url' => '/resources/exercise/'.$course->getResourceNode()?->getId().'/'.$quiz->getIid().'/result/'.$attempt['id'].'?'.http_build_query($context),
                'attempt' => $index + 1,
                'result' => $hidden ? null : ['score' => $attempt['score'], 'maxScore' => $attempt['maxScore']],
                'best' => $hidden || null === $best ? null : ['score' => $best['score'], 'maxScore' => $best['maxScore']],
                'position' => $hidden ? null : $this->getPosition($attempt, $all, $participants),
            ]);
        }

        return $rows;
    }

    /**
     * The place of an attempt among the best ones of all the users of the session. The first who got a score goes
     * before the others with the same one.
     *
     * @param Attempt   $attempt
     * @param Attempt[] $all
     * @param int[]     $participants
     */
    private function getPosition(array $attempt, array $all, array $participants): ?string
    {
        if ([] === $participants) {
            return null;
        }

        $score = $this->getRatio($attempt);
        $position = 1;
        foreach ($participants as $userId) {
            $best = $this->getBest(array_filter($all, static fn (array $other): bool => $other['userId'] === $userId));
            if (null === $best) {
                continue;
            }
            $ratio = $this->getRatio($best);
            if ($ratio > $score || ($ratio === $score && $best['id'] < $attempt['id'])) {
                ++$position;
            }
        }

        return $position.'/'.\count($participants);
    }

    /**
     * @param Attempt[] $own
     * @param Attempt[] $all
     *
     * @return array<string, mixed>
     */
    private function getChartPoint(CQuiz $quiz, Course $course, array $own, array $all, int $participants): array
    {
        $byUser = [];
        foreach ($all as $attempt) {
            $byUser[$attempt['userId']][] = $attempt;
        }
        $total = 0.0;
        foreach ($byUser as $attempts) {
            $best = $this->getBest($attempts);
            $total += null === $best ? 0.0 : $this->getRatio($best);
        }
        $best = $this->getBest($own);

        return [
            'label' => $course->getTitle().' - '.$quiz->getTitle(),
            'date' => $this->toIso($quiz->getStartTime()),
            'mine' => null === $best ? 0.0 : round(100 * $this->getRatio($best), 1),
            'average' => $participants > 0 ? round(100 * $total / $participants, 1) : 0.0,
        ];
    }

    /**
     * @param Attempt[] $attempts
     *
     * @return Attempt|null
     */
    private function getBest(array $attempts): ?array
    {
        $best = null;
        foreach ($attempts as $attempt) {
            if ($attempt['maxScore'] > 0 && (null === $best || $this->getRatio($attempt) > $this->getRatio($best))) {
                $best = $attempt;
            }
        }

        return $best;
    }

    /**
     * @param Attempt $attempt
     */
    private function getRatio(array $attempt): float
    {
        return $attempt['maxScore'] > 0 ? $attempt['score'] / $attempt['maxScore'] : 0.0;
    }

    /**
     * @param Attempt[] $attempts
     */
    private function getAverage(array $attempts): ?float
    {
        return [] === $attempts ? null : round(100 * array_sum(array_map($this->getRatio(...), $attempts)) / \count($attempts), 1);
    }

    private function toIso(?DateTimeInterface $date): ?string
    {
        return $date?->format(DateTimeInterface::ATOM);
    }
}
