<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Category;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Repository\CLpRepository;
use DateTime;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use LearnpathList;
use Symfony\Bundle\SecurityBundle\Security;

use const PATHINFO_FILENAME;
use const PHP_ROUND_HALF_UP;

/**
 * Helper for progress/grade/certificate aggregated statistics,
 * reusable from API Platform controllers.
 */
class TrackingStatsHelper
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly CidReqHelper $cidReqHelper,
        private readonly CourseRepository $courseRepo,
        private readonly SessionRepository $sessionRepo,
        private readonly CLpRepository $lpRepo,
        private readonly SettingsManager $settingsManager,
    ) {}

    /**
     * Average learning path progress (0..100) for a user within a course/session.
     * Uses CLpRepository to fetch course LPs and their latest user progress.
     *
     * @return array{avg: float, count: int}
     */
    public function getUserAvgLpProgress(User $user, Course $course, ?Session $session): array
    {
        // Load all LPs for the course (optionally scoped by session); "published" filter kept by default.
        $qb = $this->lpRepo->findAllByCourse($course, $session);
        $lps = $qb->getQuery()->getResult();

        if (!$lps) {
            return ['avg' => 0.0, 'count' => 0];
        }

        // Get the latest progress per LP for this user.
        // Repository is expected to return a map for all LP ids (missing progress -> 0).
        $progressMap = $this->lpRepo->lastProgressForUser($lps, $user, $session);
        $count = \count($progressMap);
        if (0 === $count) {
            return ['avg' => 0.0, 'count' => 0];
        }

        // Arithmetic mean across LPs (LPs without any view count as 0%).
        $sum = 0.0;
        foreach ($progressMap as $pct) {
            $sum += (float) $pct;
        }

        $avg = round($sum / $count, 2, PHP_ROUND_HALF_UP);

        return ['avg' => $avg, 'count' => $count];
    }

    /**
     * Certificates of a user within a course/session.
     *
     * @return array<int, array{id:int,title:string,issuedAt:string,downloadUrl:?string}>
     */
    public function getUserCertificates(User $user, Course $course, ?Session $session): array
    {
        // Locate the Gradebook Category that ties this course/session.
        $category = $this->em->getRepository(GradebookCategory::class)->findOneBy([
            'course' => $course,
            'session' => $session,
        ]);

        // If there is no category, there cannot be a course/session certificate.
        if (!$category) {
            return [];
        }

        // Read gradebook_certificate rows (DBAL keeps it simple even if there's no Doctrine entity).
        // Expected columns: id, user_id, cat_id, created_at, path_certificate.
        $conn = $this->em->getConnection();
        $rows = $conn->fetchAllAssociative(
            'SELECT id, created_at, path_certificate
             FROM gradebook_certificate
             WHERE user_id = :uid AND cat_id = :cat
             ORDER BY created_at DESC',
            ['uid' => $user->getId(), 'cat' => $category->getId()],
            ['uid' => ParameterType::INTEGER, 'cat' => ParameterType::INTEGER]
        );

        // Build a public-ish URL if possible (fallback to null if you serve via a controller).
        $title = $category->getTitle() ?? 'Course certificate';

        $out = [];
        foreach ($rows as $r) {
            $issuedAt = !empty($r['created_at'])
                ? (new DateTime($r['created_at']))->format('c')
                : (new DateTime())->format('c');

            $downloadUrl = $this->buildCertificateUrlFromPath($r['path_certificate'] ?? null);

            $out[] = [
                'id' => (int) $r['id'],
                'title' => $title,
                'issuedAt' => $issuedAt,
                'downloadUrl' => $downloadUrl,
            ];
        }

        return $out;
    }

    /**
     * Build a public URL from a stored certificate path (legacy-compatible).
     * Return null if you prefer serving it through a Symfony controller.
     */
    private function buildCertificateUrlFromPath(?string $path): ?string
    {
        // Expected legacy format: "<hash>.html" placed under a public "certificates/" path.
        if (!$path) {
            return null;
        }

        $hash = pathinfo($path, PATHINFO_FILENAME);
        if (!$hash) {
            return null;
        }

        // If you have a Symfony route, replace the line below with $router->generate(...).
        return '/certificates/'.$hash.'.html';
    }

    /**
     * Global gradebook score for a user within a course/session.
     *
     * Uses the same dynamic calculation as the legacy gradebook flat view
     * (Category::calc_score), which aggregates scores from exercises, quizzes,
     * LPs and manual evaluations via gradebook_link — not just gradebook_result rows.
     *
     * @return array{score: float, max: float, percentage: float, min: float}
     */
    public function getUserGradebookGlobal(User $user, Course $course, ?Session $session): array
    {
        $empty = ['score' => 0.0, 'max' => 0.0, 'percentage' => 0.0, 'min' => 0.0];

        $gradebookCategory = $this->em->getRepository(GradebookCategory::class)->findOneBy([
            'course' => $course,
            'session' => $session,
        ]);

        if (!$gradebookCategory) {
            return $empty;
        }

        $min = (float) ($gradebookCategory->getCertifMinScore() ?? 0);

        $catArr = Category::load((int) $gradebookCategory->getId());
        $catObj = $catArr[0] ?? null;

        if (!$catObj instanceof Category) {
            return array_merge($empty, ['min' => $min]);
        }

        $score = $catObj->calc_score($user->getId());

        if (!\is_array($score) || !isset($score[0], $score[1]) || (float) $score[1] <= 0.0) {
            return array_merge($empty, ['min' => $min]);
        }

        $num = (float) $score[0];
        $den = (float) $score[1];
        $pct = ($num / $den) * 100.0;

        return [
            'score' => round($num, 2, PHP_ROUND_HALF_UP),
            'max' => round($den, 2, PHP_ROUND_HALF_UP),
            'percentage' => round($pct, 2, PHP_ROUND_HALF_UP),
            'min' => $min,
        ];
    }

    /**
     * Average grade (0..100) across all participants for a course/session.
     *
     * @return array{avg: float, participants: int}
     */
    public function getCourseAverageScore(Course $course, ?Session $session): array
    {
        $participants = $this->getStudentParticipants($course, $session);
        $n = \count($participants);
        if (0 === $n) {
            return ['avg' => 0.0, 'participants' => 0];
        }

        $sumPct = 0.0;
        foreach ($participants as $user) {
            // Per-user: average score for tests/SCOs inside LPs of this course/session.
            $sumPct += $this->getUserAvgExerciseScore($user, $course, $session);
        }

        return ['avg' => round($sumPct / $n, 2, PHP_ROUND_HALF_UP), 'participants' => $n];
    }

    /**
     * User's average score (0..100) across LP tests/SCOs in a course/session.
     */
    private function getUserAvgExerciseScore(User $user, Course $course, ?Session $session): float
    {
        return $this->getUserLpScore((int) $user->getId(), $course, $session) ?? 0.0;
    }

    /**
     * Average progress (0..100) of a learner in the learning paths that he can see, or in some of them. The ones that
     * he has not started count as 0.
     *
     * Not the same as getUserAvgLpProgress(), which counts all the learning paths of the course.
     *
     * @param int[] $lpIds all those that he can see by default
     *
     * @return float|null null when the course has no learning paths
     */
    public function getUserVisibleLpProgress(int $userId, Course $course, ?Session $session, array $lpIds = []): ?float
    {
        $total = $this->getLpProgressTotal($userId, $course, $session, $lpIds);
        if (null === $total) {
            return null;
        }
        [$sum, $count] = $total;

        return round($count > 0 ? $sum / $count : 0, 1);
    }

    /**
     * Sum of the progresses in the learning paths, and the number of learning paths to divide it by. With several
     * learners the progresses of all of them are summed: divide it by the number of learners too.
     *
     * @param int|int[] $userIds
     * @param int[]     $lpIds   by default, those that the learner can see or, with several learners, those that any of
     *                           them has started
     *
     * @return array{float|int, int}|null null when the course has no learning paths
     */
    public function getLpProgressTotal(array|int $userIds, Course $course, ?Session $session, array $lpIds = []): ?array
    {
        $courseLpIds = array_keys($this->getCourseLpUseMaxScore($course, $session));
        if ([] === $userIds || 0 === $userIds || [] === $courseLpIds) {
            return null;
        }
        if ([] === $lpIds && \is_int($userIds)) {
            $lpIds = 'true' === $this->settingsManager->getSetting('lp.student_follow_page_include_not_subscribed_lp_students', true)
                ? $courseLpIds
                : $this->getVisibleLpIds($userIds, $course, $session);
        }

        $progresses = [];
        foreach ($this->getLatestLpViews((array) $userIds, $courseLpIds, $session) as $view) {
            $progresses[(int) $view['lp_id']][] = $view['progress'];
        }
        $lpIds = [] === $lpIds ? array_keys($progresses) : $lpIds;
        $sum = 0;
        foreach ($lpIds as $lpId) {
            $sum += array_sum($progresses[(int) $lpId] ?? []);
        }

        return [$sum, \count($lpIds)];
    }

    /**
     * Average score (0..100) of a learner in the tests and SCOs of the learning paths.
     *
     * @param int[] $lpIds           all those of the course by default
     * @param bool  $isLatestAttempt true for the score of the latest attempt of each item, false for the best one
     *
     * @return float|null null when there is nothing with a score
     */
    public function getUserLpScore(
        int $userId,
        Course $course,
        ?Session $session,
        array $lpIds = [],
        bool $isLatestAttempt = false
    ): ?float {
        $total = $this->getLpScoreTotal($userId, $course, $session, $lpIds, $isLatestAttempt);

        return null === $total || 0 === $total[1] ? null : round($total[0] / $total[1], 2);
    }

    /**
     * Sum of the scores (0..100) in the learning paths, and the number of learning paths with tests or SCOs. With
     * several learners the scores of all of them are summed: divide it by the number of learners too.
     *
     * @param int|int[] $userIds
     * @param int[]     $lpIds
     *
     * @return array{float|int, int}|null null when there are no learning paths
     */
    public function getLpScoreTotal(
        array|int $userIds,
        Course $course,
        ?Session $session,
        array $lpIds = [],
        bool $isLatestAttempt = false
    ): ?array {
        if ([] === $userIds || 0 === $userIds) {
            return null;
        }
        $useMaxScore = [] === $lpIds
            ? $this->getCourseLpUseMaxScore($course, $session)
            : $this->em->getConnection()->fetchAllKeyValue(
                'SELECT iid, use_max_score FROM c_lp WHERE iid IN (:lpIds)',
                ['lpIds' => array_map('intval', $lpIds)],
                ['lpIds' => ArrayParameterType::INTEGER]
            );
        if ([] === $useMaxScore) {
            return null;
        }

        $sum = 0;
        foreach ($this->getLatestLpViews((array) $userIds, array_keys($useMaxScore), $session) as $view) {
            $sum += $this->getLpViewScore($view, $course, $session, (bool) $useMaxScore[$view['lp_id']], $isLatestAttempt);
        }
        $scoredLps = (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(DISTINCT lp_id) FROM c_lp_item WHERE item_type IN ('quiz', 'sco') AND lp_id IN (:lpIds)",
            ['lpIds' => array_keys($useMaxScore)],
            ['lpIds' => ArrayParameterType::INTEGER]
        );

        return [$sum, $scoredLps];
    }

    /**
     * @return array<int, mixed> by learning path, whether a SCO without a maximum score is over 100
     */
    private function getCourseLpUseMaxScore(Course $course, ?Session $session): array
    {
        $useMaxScore = [];

        /** @var CLp $lp */
        foreach ($this->lpRepo->findAllByCourse($course, $session)->getQuery()->getResult() as $lp) {
            $useMaxScore[(int) $lp->getIid()] = $lp->getUseMaxScore();
        }

        return $useMaxScore;
    }

    /**
     * The rules about who sees a learning path are still in the legacy code. A teacher who reads the report of a
     * learner gets all of them.
     *
     * @return int[]
     */
    private function getVisibleLpIds(int $userId, Course $course, ?Session $session): array
    {
        $list = new LearnpathList($userId, ['real_id' => $course->getId()], (int) $session?->getId(), null, false, null, true);

        return array_keys($list->get_flat_list());
    }

    /**
     * The latest view of each learning path and learner.
     *
     * @param int[] $userIds
     * @param int[] $lpIds
     *
     * @return list<array<string, mixed>>
     */
    private function getLatestLpViews(array $userIds, array $lpIds, ?Session $session): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT iid, lp_id, user_id, progress FROM c_lp_view
             WHERE lp_id IN (:lpIds) AND user_id IN (:userIds) AND '.$this->getSessionCondition($session).'
             ORDER BY view_count DESC, iid ASC',
            ['lpIds' => $lpIds, 'userIds' => array_map('intval', $userIds)] + $this->getSessionParameters($session),
            ['lpIds' => ArrayParameterType::INTEGER, 'userIds' => ArrayParameterType::INTEGER]
        );
        $views = [];
        foreach ($rows as $row) {
            $views[$row['lp_id'].'-'.$row['user_id']] ??= $row;
        }

        return array_values($views);
    }

    /**
     * Average (0..100) of the tests and SCOs that the learner has done in the learning path.
     *
     * @param array<string, mixed> $view
     */
    private function getLpViewScore(
        array $view,
        Course $course,
        ?Session $session,
        bool $useMaxScore,
        bool $isLatestAttempt
    ): float {
        // The attempts of each item, the most recent first.
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT i.iid, i.path, i.item_type, i.max_score, v.iid AS view_id, v.score, v.max_score AS view_max_score
             FROM c_lp_item_view v INNER JOIN c_lp_item i ON i.iid = v.lp_item_id
             WHERE v.lp_view_id = :viewId AND i.item_type IN ('sco', 'quiz')
             ORDER BY v.lp_item_id ASC, v.view_count DESC, v.iid DESC",
            ['viewId' => (int) $view['iid']]
        );
        $attempts = [];
        foreach ($rows as $row) {
            if (0.0 === (float) $row['max_score'] && 'sco' === $row['item_type']) {
                // SCORM 1.2 says that a score is between 0 and 100. Without that option, the SCO tells its maximum.
                $row['max_score'] = $useMaxScore ? 100 : $row['view_max_score'];
            }
            $attempts[$row['iid']][] = $row;
        }

        $sum = 0.0;
        $count = 0;
        foreach ($attempts as $itemAttempts) {
            $item = $isLatestAttempt ? $itemAttempts[0] : $this->getBestAttempt(
                $itemAttempts,
                static fn (array $row): float => (float) $row['max_score'] > 0
                    ? (float) $row['max_score']
                    : (float) $row['view_max_score']
            );
            $maxScore = $item['max_score'];
            if ('sco' === $item['item_type']) {
                $sum += 0.0 === (float) $maxScore ? 0 : $item['score'] / $maxScore;
            } else {
                [$ratio, $maxScore] = $this->getQuizRatio($item, (int) $view['user_id'], $course, $session, $isLatestAttempt);
                $sum += $ratio;
            }
            // Without a maximum score, neither its own nor of the SCO, the item does not count.
            if ($useMaxScore || '' !== (string) $maxScore) {
                ++$count;
            }
        }

        return $count > 0 ? $sum / $count * 100 : 0.0;
    }

    /**
     * Score of a test of a learning path, from 0 to 1, and its maximum score.
     *
     * The maximum score is the one of the questions of the attempt: they can be random.
     *
     * @param array<string, mixed> $item
     *
     * @return array{float|int, mixed}
     */
    private function getQuizRatio(array $item, int $userId, Course $course, ?Session $session, bool $isLatestAttempt): array
    {
        $attempts = $this->em->getConnection()->fetchAllAssociative(
            'SELECT exe_id, score FROM track_e_exercises
             WHERE exe_exo_id = :quizId AND exe_user_id = :userId AND orig_lp_item_id = :itemId
                AND orig_lp_item_view_id = :viewId AND c_id = :courseId AND '.$this->getSessionCondition($session)."
                AND status IN ('', 'completed')
             ORDER BY exe_date DESC, exe_id DESC",
            [
                'quizId' => (int) $item['path'],
                'userId' => $userId,
                'itemId' => (int) $item['iid'],
                'viewId' => (int) $item['view_id'],
                'courseId' => (int) $course->getId(),
            ] + $this->getSessionParameters($session)
        );
        if ([] === $attempts) {
            return [0, $item['max_score']];
        }
        if ($isLatestAttempt) {
            $attempts = [$attempts[0]];
        }

        foreach ($attempts as $index => $attempt) {
            $attempts[$index]['max_score'] = $this->em->getConnection()->fetchOne(
                'SELECT SUM(t.ponderation) FROM (
                    SELECT DISTINCT a.question_id, a.marks, q.ponderation
                    FROM track_e_attempt a INNER JOIN c_quiz_question q ON q.iid = a.question_id
                    WHERE a.exe_id = :attemptId
                 ) t',
                ['attemptId' => (int) $attempt['exe_id']]
            ) ?: $item['max_score'];
        }
        $attempt = $this->getBestAttempt($attempts, static fn (array $row): float => (float) $row['max_score']);
        // The latest score is the one that the learning path keeps.
        $score = $isLatestAttempt ? $item['score'] : $attempt['score'];

        return [
            (float) $attempt['max_score'] > 0 ? $score / $attempt['max_score'] : 0,
            $attempt['max_score'],
        ];
    }

    /**
     * The attempt with the best score over its maximum, the first one of them when they tie.
     *
     * @param non-empty-list<array<string, mixed>>  $attempts
     * @param callable(array<string, mixed>): float $getMaxScore
     *
     * @return array<string, mixed>
     */
    private function getBestAttempt(array $attempts, callable $getMaxScore): array
    {
        $best = $attempts[0];
        $bestRatio = null;
        foreach ($attempts as $attempt) {
            $maxScore = $getMaxScore($attempt);
            $ratio = $maxScore > 0 ? (float) $attempt['score'] / $maxScore : 0.0;
            if (null === $bestRatio || $ratio > $bestRatio) {
                $best = $attempt;
                $bestRatio = $ratio;
            }
        }

        return $best;
    }

    private function getSessionCondition(?Session $session): string
    {
        return null === $session ? '(session_id = 0 OR session_id IS NULL)' : 'session_id = :sessionId';
    }

    /**
     * @return array<string, int>
     */
    private function getSessionParameters(?Session $session): array
    {
        return null === $session ? [] : ['sessionId' => (int) $session->getId()];
    }

    public function getCourseAverageProgress(Course $course, ?Session $session): array
    {
        // Delegates to the fast variant.
        return $this->getCourseAverageProgressFast($course, $session);
    }

    /**
     * Fast average progress (0..100) for a course/session.
     * Counts all LPs in the course (even if the user never opened them),
     * using the latest CLpView per (user, lp).
     *
     * @return array{avg: float, participants: int}
     */
    public function getCourseAverageProgressFast(Course $course, ?Session $session): array
    {
        $participants = $this->getStudentParticipants($course, $session);
        $n = \count($participants);
        if (0 === $n) {
            return ['avg' => 0.0, 'participants' => 0];
        }

        // Make LP query consistent with getUserAvgLpProgress (published filter = true).
        $lps = $this->lpRepo->findAllByCourse($course, $session)
            ->getQuery()
            ->getResult()
        ;

        if (!$lps) {
            return ['avg' => 0.0, 'participants' => $n];
        }

        $lpIds = array_map(static fn ($lp): int => (int) $lp->getIid(), $lps);
        $lpCount = \count($lpIds);

        $qb = $this->em->createQueryBuilder();
        $qb->select('IDENTITY(v.user) AS uid', 'SUM(COALESCE(v.progress, 0)) AS sum_p')
            ->from(CLpView::class, 'v')
            ->where('IDENTITY(v.lp) IN (:lpIds)')
            ->andWhere($session ? 'IDENTITY(v.session) = :sessionId' : 'v.session IS NULL')
            ->andWhere(
                'v.iid = (
                    SELECT MAX(v2.iid) FROM '.CLpView::class.' v2
                    WHERE v2.user = v.user
                    AND v2.lp = v.lp
                    '.($session ? 'AND IDENTITY(v2.session) = :sessionId' : 'AND v2.session IS NULL').'
                )'
            )
            ->groupBy('v.user')
            ->setParameter('lpIds', $lpIds, ArrayParameterType::INTEGER)
        ;

        if ($session) {
            $qb->setParameter('sessionId', (int) $session->getId(), ParameterType::INTEGER);
        }

        $rows = $qb->getQuery()->getArrayResult();
        $sumByUser = [];
        foreach ($rows as $r) {
            $sumByUser[(int) $r['uid']] = (float) $r['sum_p'];
        }

        $totalAvg = 0.0;
        foreach ($participants as $user) {
            $userSum = $sumByUser[$user->getId()] ?? 0.0;
            $userAvg = $lpCount > 0 ? ($userSum / $lpCount) : 0.0;
            $totalAvg += $userAvg;
        }

        return ['avg' => round($totalAvg / $n, 2, PHP_ROUND_HALF_UP), 'participants' => $n];
    }

    /**
     * Returns student users for a course/session.
     *
     * @return User[]
     *
     * @throws Exception
     */
    private function getStudentParticipants(Course $course, ?Session $session): array
    {
        if ($session) {
            return $this->em->createQueryBuilder()
                ->select('DISTINCT u')
                ->from(User::class, 'u')
                ->innerJoin(SessionRelCourseRelUser::class, 'scru', Join::ON, 'scru.user = u')
                ->where('IDENTITY(scru.course) = :courseId')
                ->andWhere('IDENTITY(scru.session) = :sessionId')
                ->andWhere('u.active = :active')
                ->setParameter('courseId', (int) $course->getId(), ParameterType::INTEGER)
                ->setParameter('sessionId', (int) $session->getId(), ParameterType::INTEGER)
                ->setParameter('active', User::ACTIVE, ParameterType::INTEGER)
                ->getQuery()
                ->getResult()
            ;
        }

        $conn = $this->em->getConnection();

        $userIds = $conn->fetchFirstColumn(
            'SELECT DISTINCT user_id
             FROM course_rel_user
             WHERE c_id = :cid
             /* AND status = 0 */',
            ['cid' => (int) $course->getId()],
            ['cid' => ParameterType::INTEGER]
        );

        if (!$userIds) {
            $userIds = $conn->fetchFirstColumn(
                'SELECT DISTINCT user_id
                 FROM session_rel_course_rel_user
                 WHERE c_id = :cid AND (session_id = 0 OR session_id IS NULL)',
                ['cid' => (int) $course->getId()],
                ['cid' => ParameterType::INTEGER]
            );
        }

        if (!$userIds) {
            return [];
        }

        return $this->em->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->where('u.id IN (:ids)')
            ->andWhere('u.active = :active')
            ->setParameter('ids', array_map('intval', $userIds), ArrayParameterType::INTEGER)
            ->setParameter('active', User::ACTIVE, ParameterType::INTEGER)
            ->getQuery()
            ->getResult()
        ;
    }
}
