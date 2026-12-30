<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\RowLock;
use Chamilo\CoreBundle\Helpers\TrackingStatsHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

use const COURSE_RELATION_TYPE_RRHH;
use const USER_SOFT_DELETED;

/** A read-only relocation plan, followed by checked updates of the very same rows. */
final class SessionResultsMove
{
    public const int MAX_LEARNERS = 200;
    private const int MAX_ROWS = 10000;

    // Identifiers come exclusively from this allowlist (never from the HTTP request).
    private const array TABLES = [
        'exercises' => ['track_e_exercises', 'exe_id', 'exe_user_id'],
        'courseAccess' => ['track_e_course_access', 'course_access_id', 'user_id'],
        'lastAccess' => ['track_e_lastaccess', 'access_id', 'access_user_id'],
        'learningPaths' => ['c_lp_view', 'iid', 'user_id'],
        'dropbox' => ['c_dropbox_file', 'iid', 'uploader_id'],
    ];
    private const array RELATED = [
        'qualifications' => ['track_e_attempt_qualify', 'id'],
        'confirmations' => ['track_e_exercise_confirmation', 'id'],
        'agenda' => ['resource_link', 'id'],
        'assignments' => ['resource_link', 'id'],
        'dropboxPosts' => ['c_dropbox_post', 'iid'],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlRepository $urls,
        private readonly TrackingStatsHelper $trackingStatsHelper,
    ) {}

    /**
     * Preview does not enroll, dispatch subscription events, instantiate LearnpathList or call the legacy mover.
     * All records are selected by course, source membership and context. The write path re-plans under locks.
     */
    public function plan(Course $course, ?Session $source, Session $destination, AccessUrl $portal, bool $lock = false): array
    {
        $db = $this->em->getConnection();
        $cid = (int) $course->getId();
        $from = (int) $source?->getId();
        $to = (int) $destination->getId();
        $suffix = $lock ? RowLock::forUpdate($db) : '';
        $membershipSql = $from > 0
            ? 'SELECT r.user_id FROM session_rel_course_rel_user r INNER JOIN user u ON u.id = r.user_id WHERE r.c_id = ? AND r.session_id = ? AND r.status = ? AND u.active <> ? ORDER BY r.user_id'
            : 'SELECT r.user_id FROM course_rel_user r INNER JOIN user u ON u.id = r.user_id WHERE r.c_id = ? AND r.relation_type <> ? AND r.status = ? AND u.active <> ? ORDER BY r.user_id';
        $ids = $db->fetchFirstColumn(
            $membershipSql.RowLock::limit($db, self::MAX_LEARNERS + 1, $suffix),
            [$cid, $from > 0 ? $from : COURSE_RELATION_TYPE_RRHH, $from > 0 ? Session::STUDENT : CourseRelUser::STUDENT, USER_SOFT_DELETED]
        );
        if (\count($ids) > self::MAX_LEARNERS) {
            throw new InvalidArgumentException('This operation supports at most 200 learners.');
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        $destinationCourses = array_map('intval', $db->fetchFirstColumn('SELECT c_id FROM session_rel_course WHERE session_id = ? ORDER BY c_id'.$suffix, [$to]));
        if (!\in_array($cid, $destinationCourses, true)) {
            throw new AccessDeniedException();
        }
        $learners = [];
        $enroll = [];
        $records = [];
        $revisionData = [$cid, $from, $to, $portal->getId(), $destinationCourses, $destination->getVisibility(), $destination->getSendSubscriptionNotification(), $destination->getNotifyBoss(), $destination->getDuration(), $destination->getAccessStartDate()?->format('c'), $destination->getAccessEndDate()?->format('c')];
        $rowCount = 0;
        foreach ($ids as $id) {
            $user = $this->em->find(User::class, $id);
            if (!$user instanceof User || !$this->urls->isUrlActiveForUser($portal, $user)) {
                // Do not disclose the identity or statistics of a learner outside this portal.
                throw new AccessDeniedException();
            }
            $sessionRelations = $db->fetchAllAssociative('SELECT * FROM session_rel_user WHERE session_id = ? AND user_id = ? ORDER BY id'.$suffix, [$to, $id]);
            $courseRelations = $db->fetchAllAssociative('SELECT * FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ? ORDER BY id'.$suffix, [$to, $id]);
            $subscribed = \in_array(Session::STUDENT, array_map('intval', array_column($sessionRelations, 'relation_type')), true);
            $courseStudent = false;
            $blockers = [];
            foreach ($courseRelations as $relation) {
                if ((int) $relation['c_id'] === $cid && Session::STUDENT === (int) $relation['status']) {
                    $courseStudent = true;
                }
                if (!$subscribed && Session::STUDENT !== (int) $relation['status']) {
                    $blockers[] = 'A learner has another role in the destination session.';
                }
            }
            if (!$subscribed) {
                if ([] !== $sessionRelations) {
                    $blockers[] = 'A learner has another role in the destination session.';
                }
                if (!$user->isActive()) {
                    $blockers[] = 'Enroll inactive learners manually before moving results.';
                }
                if ($destination->getSendSubscriptionNotification() || $destination->getNotifyBoss()) {
                    $blockers[] = 'Enroll learners first when destination subscription notifications are enabled.';
                }
                $enroll[] = $id;
            } elseif (!$courseStudent) {
                // Do not silently undo an administrator's existing per-course access exclusion.
                $blockers[] = 'A learner is enrolled in the destination session but not in this course.';
            }

            $before = $this->readRows($db, $cid, $id, $from, $suffix);
            $after = $this->readRows($db, $cid, $id, $to, $suffix);
            foreach ([$before, $after] as $side) {
                $rowCount += array_sum(array_map('count', $side));
            }
            if ($rowCount > self::MAX_ROWS) {
                throw new InvalidArgumentException('This operation supports at most 10000 tracking records.');
            }
            $blockers = array_merge($blockers, $this->conflicts($db, $before, $after, $cid, $id, $from, $to, $ids, (int) $portal->getId()));
            $revisionData[] = [$id, $sessionRelations, $courseRelations, $before, $after, $blockers];
            $records[$id] = $before;
            $learners[] = [
                'id' => $id,
                'name' => $user->getFullNameWithUsername(),
                'subscribed' => $subscribed,
                'blockers' => array_values(array_unique($blockers)),
                'source' => $this->summary($before, $course, $source, $id, !$lock),
                'destination' => $this->summary($after, $course, $destination, $id, !$lock),
            ];
        }

        return [
            'revision' => hash('sha256', serialize($revisionData)),
            'learners' => $learners,
            'canMove' => [] !== $learners && !array_filter($learners, static fn (array $learner): bool => [] !== $learner['blockers']),
            'enroll' => $enroll,
            'destinationCourses' => $destinationCourses,
            'records' => $records,
        ];
    }

    private function readRows(Connection $db, int $course, int $user, int $session, string $suffix): array
    {
        $rows = [];
        foreach (self::TABLES as $key => [$table, $id, $owner]) {
            $rows[$key] = $db->fetchAllAssociative(
                "SELECT * FROM $table WHERE c_id = ? AND $owner = ? AND COALESCE(session_id, 0) = ? ORDER BY $id".RowLock::limit($db, self::MAX_ROWS + 1, $suffix),
                [$course, $user, $session]
            );
        }
        foreach (['qualifications' => ['track_e_attempt_qualify', 'exe_id'], 'confirmations' => ['track_e_exercise_confirmation', 'attempt_id']] as $key => [$table, $foreignKey]) {
            $rows[$key] = $db->fetchAllAssociative(
                "SELECT t.* FROM $table t INNER JOIN track_e_exercises e ON e.exe_id = t.$foreignKey WHERE e.c_id = ? AND e.exe_user_id = ? AND COALESCE(e.session_id, 0) = ? ORDER BY t.id".RowLock::limit($db, self::MAX_ROWS + 1, $suffix),
                [$course, $user, $session]
            );
        }
        // Dependent answers and item views retain their foreign keys. Include them in the revision
        // and row locks so a concurrent change invalidates the preview rather than moving stale data.
        $rows['answers'] = $db->fetchAllAssociative(
            'SELECT a.* FROM track_e_attempt a INNER JOIN track_e_exercises e ON e.exe_id = a.exe_id WHERE e.c_id = ? AND e.exe_user_id = ? AND COALESCE(e.session_id, 0) = ? ORDER BY a.id'.RowLock::limit($db, self::MAX_ROWS + 1, $suffix),
            [$course, $user, $session]
        );
        $rows['itemViews'] = $db->fetchAllAssociative(
            'SELECT i.* FROM c_lp_item_view i INNER JOIN c_lp_view v ON v.iid = i.lp_view_id WHERE v.c_id = ? AND v.user_id = ? AND COALESCE(v.session_id, 0) = ? ORDER BY i.iid'.RowLock::limit($db, self::MAX_ROWS + 1, $suffix),
            [$course, $user, $session]
        );
        foreach (['agenda' => ['c_calendar_event', 'rn.creator_id'], 'assignments' => ['c_assignment', 'r.user_id']] as $key => [$table, $owner]) {
            $rows[$key] = $db->fetchAllAssociative(
                "SELECT rl.*, r.iid AS item_id, rn.title AS item_title FROM $table r INNER JOIN resource_node rn ON rn.id = r.resource_node_id INNER JOIN resource_link rl ON rl.resource_node_id = rn.id WHERE rl.c_id = ? AND $owner = ? AND COALESCE(rl.session_id, 0) = ? AND rl.deleted_at IS NULL ORDER BY rl.id".RowLock::limit($db, self::MAX_ROWS + 1, $suffix),
                [$course, $user, $session]
            );
        }
        $rows['dropboxPosts'] = $db->fetchAllAssociative(
            'SELECT p.* FROM c_dropbox_post p INNER JOIN c_dropbox_file f ON f.iid = p.file_id WHERE f.c_id = ? AND f.uploader_id = ? AND COALESCE(f.session_id, 0) = ? ORDER BY p.iid'.RowLock::limit($db, self::MAX_ROWS + 1, $suffix),
            [$course, $user, $session]
        );

        return $rows;
    }

    private function available(Connection $db, string $table, int $id, int $course, int $session): bool
    {
        // All callers supply one of these fixed resource tables. No remapping by title or guessed copied ID.
        if (!\in_array($table, ['c_quiz', 'c_lp', 'c_assignment'], true) || $id <= 0) {
            return false;
        }

        return (bool) $db->fetchOne(
            "SELECT COUNT(*) FROM $table r INNER JOIN resource_link rl ON rl.resource_node_id = r.resource_node_id WHERE r.iid = ? AND rl.c_id = ? AND (COALESCE(rl.session_id, 0) = 0 OR rl.session_id = ?) AND rl.deleted_at IS NULL AND COALESCE(rl.group_id, 0) = 0 AND COALESCE(rl.usergroup_id, 0) = 0 AND COALESCE(rl.user_id, 0) = 0",
            [$id, $course, $session]
        );
    }

    private function conflicts(Connection $db, array $before, array $after, int $course, int $user, int $from, int $to, array $learners, int $portal): array
    {
        $errors = [];
        $quizKeys = [];
        foreach ($after['exercises'] as $row) {
            $quizKeys[$row['exe_exo_id'].':'.$row['orig_lp_id'].':'.$row['orig_lp_item_id']] = true;
        }
        $lpIds = array_map('intval', array_column($after['learningPaths'], 'lp_id'));
        $accessTools = array_column($after['lastAccess'], 'access_tool');
        foreach ($before['exercises'] as $row) {
            if (isset($quizKeys[$row['exe_exo_id'].':'.$row['orig_lp_id'].':'.$row['orig_lp_item_id']])) {
                $errors[] = 'The destination already contains results for the same exercise or learning path.';
            }
            if (!\in_array((string) $row['status'], ['', 'completed'], true)) {
                $errors[] = 'An exercise attempt is not completed.';
            }
            if (!$this->available($db, 'c_quiz', (int) $row['exe_exo_id'], $course, $from) || !$this->available($db, 'c_quiz', (int) $row['exe_exo_id'], $course, $to)) {
                $errors[] = 'An exercise or learning path is not linked to the destination.';
            }
            if ((int) $row['orig_lp_id'] > 0) {
                if (!$this->available($db, 'c_lp', (int) $row['orig_lp_id'], $course, $from)
                    || !$this->available($db, 'c_lp', (int) $row['orig_lp_id'], $course, $to)
                    || !$db->fetchOne('SELECT COUNT(*) FROM c_lp_item WHERE iid = ? AND lp_id = ?', [(int) $row['orig_lp_item_id'], (int) $row['orig_lp_id']])
                ) {
                    $errors[] = 'An exercise or learning path is not linked to the destination.';
                }
            }
            if ((int) $row['orig_lp_item_view_id'] > 0 && !$db->fetchOne(
                'SELECT COUNT(*) FROM c_lp_item_view iv INNER JOIN c_lp_view v ON v.iid = iv.lp_view_id WHERE iv.iid = ? AND v.user_id = ? AND v.c_id = ? AND COALESCE(v.session_id, 0) = ? AND v.lp_id = ? AND iv.lp_item_id = ?',
                [(int) $row['orig_lp_item_view_id'], $user, $course, $from, (int) $row['orig_lp_id'], (int) $row['orig_lp_item_id']]
            )) {
                $errors[] = 'An exercise attempt has inconsistent learning path references.';
            }
        }
        foreach ($before['learningPaths'] as $row) {
            if (\in_array((int) $row['lp_id'], $lpIds, true)) {
                $errors[] = 'The destination already contains results for the same exercise or learning path.';
            }
            if (!$this->available($db, 'c_lp', (int) $row['lp_id'], $course, $from) || !$this->available($db, 'c_lp', (int) $row['lp_id'], $course, $to)) {
                $errors[] = 'An exercise or learning path is not linked to the destination.';
            }
        }
        foreach ($before['lastAccess'] as $row) {
            if (\in_array($row['access_tool'], $accessTools, true)) {
                $errors[] = 'The destination already contains last-access records for the same tool.';
            }
        }
        foreach ($before['answers'] as $row) {
            if ((int) $row['user_id'] !== $user) {
                $errors[] = 'A related record belongs to another context.';
            }
        }
        $views = array_column($before['learningPaths'], null, 'iid');
        foreach ($before['itemViews'] as $row) {
            if (!$db->fetchOne('SELECT COUNT(*) FROM c_lp_item WHERE iid = ? AND lp_id = ?', [(int) $row['lp_item_id'], (int) $views[$row['lp_view_id']]['lp_id']])) {
                $errors[] = 'A related record belongs to another context.';
            }
        }
        foreach ($before['qualifications'] as $row) {
            if ((int) $row['session_id'] !== $from) {
                $errors[] = 'A related record belongs to another context.';
            }
        }
        $exercises = array_column($before['exercises'], null, 'exe_id');
        foreach ($before['confirmations'] as $row) {
            if ((int) $row['quiz_id'] !== (int) $exercises[$row['attempt_id']]['exe_exo_id'] || (int) $row['session_id'] !== $from || (int) $row['course_id'] !== $course || (int) $row['user_id'] !== $user) {
                $errors[] = 'A related record belongs to another context.';
            }
        }

        // Only move an unambiguous learner resource link; do not move group audiences, rights,
        // hierarchy links or a resource already linked in the destination.
        foreach (['agenda', 'assignments'] as $kind) {
            foreach ($before[$kind] as $row) {
                $node = (int) $row['resource_node_id'];
                $link = (int) $row['id'];
                if ((int) $row['group_id'] > 0 || (int) $row['usergroup_id'] > 0 || (int) $row['parent_id'] > 0
                    || ((int) $row['user_id'] > 0 && (int) $row['user_id'] !== $user)
                    || $db->fetchOne('SELECT COUNT(*) FROM resource_right WHERE resource_link_id = ?', [$link])
                    || $db->fetchOne('SELECT COUNT(*) FROM resource_link WHERE (parent_id = ? OR (resource_node_id = ? AND id <> ?)) AND deleted_at IS NULL', [$link, $node, $link])
                    || $db->fetchOne('SELECT COUNT(*) FROM resource_node WHERE parent_id = ?', [$node])
                ) {
                    $errors[] = 'An agenda event or assignment has shared or dependent resources.';
                }
                if ('agenda' === $kind && $db->fetchOne('SELECT COUNT(*) FROM c_calendar_event WHERE iid = ? AND (collective <> 0 OR career_id IS NOT NULL OR promotion_id IS NOT NULL)', [(int) $row['item_id']])) {
                    $errors[] = 'An agenda event or assignment has shared or dependent resources.';
                }
                if ('assignments' === $kind) {
                    $assignment = $db->fetchAssociative('SELECT parent_id, post_group_id, group_category_id, group_category_work_id, document_id, contains_file FROM c_assignment WHERE iid = ?', [(int) $row['item_id']]);
                    if (!$assignment || (int) $assignment['post_group_id'] > 0 || (int) $assignment['group_category_id'] > 0 || (int) $assignment['group_category_work_id'] > 0
                        || (int) $assignment['document_id'] > 0 || (int) $assignment['contains_file'] > 0
                        || $db->fetchOne('SELECT COUNT(*) FROM c_assignment_rel_document WHERE work_id = ?', [(int) $row['item_id']])
                        || !$this->available($db, 'c_assignment', (int) $assignment['parent_id'], $course, $to)
                    ) {
                        $errors[] = 'An assignment requires its original parent and files in the destination.';
                    }
                }
            }
        }
        foreach ($before['dropboxPosts'] as $row) {
            $recipient = (int) $row['dest_user_id'];
            if ((int) $row['c_id'] !== $course || (int) $row['session_id'] !== $from || (int) $row['cat_id'] > 0) {
                $errors[] = 'A Dropbox file has posts in another context or category.';
            }
            if (!$db->fetchOne('SELECT COUNT(*) FROM access_url_rel_user WHERE user_id = ? AND access_url_id = ?', [$recipient, $portal])
                || (!\in_array($recipient, $learners, true) && !$db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ?', [$to, $course, $recipient]))
            ) {
                $errors[] = 'A Dropbox recipient is not enrolled in the destination course.';
            }
        }

        return $errors;
    }

    private function summary(array $rows, Course $course, ?Session $session, int $user, bool $details): array
    {
        $summary = ['counts' => array_map('count', array_intersect_key($rows, self::TABLES + self::RELATED))];
        if (!$details) {
            return $summary;
        }
        $summary['exercises'] = array_map(static fn (array $row): array => [
            'id' => (int) $row['exe_id'], 'quizId' => (int) $row['exe_exo_id'], 'lpId' => (int) $row['orig_lp_id'],
            'date' => $row['exe_date'], 'score' => (float) $row['score'], 'maxScore' => (float) $row['max_score'],
        ], $rows['exercises']);
        $summary['learningPaths'] = [];
        foreach (array_unique(array_map('intval', array_column($rows['learningPaths'], 'lp_id'))) as $lp) {
            $summary['learningPaths'][] = [
                'id' => $lp,
                'score' => $this->trackingStatsHelper->getUserLpScore($user, $course, $session, [$lp]),
                'progress' => $this->trackingStatsHelper->getUserVisibleLpProgress($user, $course, $session, [$lp]),
            ];
        }
        foreach (['agenda', 'assignments'] as $key) {
            $summary[$key] = array_map(static fn (array $row): array => ['id' => (int) $row['item_id'], 'title' => $row['item_title']], $rows[$key]);
        }

        return $summary;
    }

    /**
     * Only called inside the controller transaction after a fresh, conflict-free plan.
     */
    public function move(array $plan, int $from, int $to): array
    {
        $db = $this->em->getConnection();
        $result = [];
        foreach ($plan['records'] as $learner => $groups) {
            $counts = [];
            foreach (self::TABLES + self::RELATED as $key => [$table, $id]) {
                $counts[$key] = 0;
                foreach ($groups[$key] as $row) {
                    $changed = $db->executeStatement("UPDATE $table SET session_id = ? WHERE $id = ? AND COALESCE(session_id, 0) = ?", [$to, (int) $row[$id], $from]);
                    if (1 !== $changed) {
                        throw new RuntimeException('A tracking record changed during relocation.');
                    }
                    ++$counts[$key];
                }
            }
            $result[] = ['id' => $learner, 'counts' => $counts];
        }

        return $result;
    }
}
