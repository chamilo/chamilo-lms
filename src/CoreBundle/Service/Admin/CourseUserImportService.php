<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CourseUserLimitHelper;
use Chamilo\CoreBundle\Service\Enrollment\CourseSubscriptionWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class CourseUserImportService
{
    private const int MAX_PLAN_ROWS = 10000;

    public function __construct(
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private SettingsManager $settingsManager,
        private CourseUserLimitHelper $courseUserLimitHelper,
        private CourseSubscriptionWriter $courseSubscriptions,
        private CidReqHelper $cidReqHelper,
    ) {}

    /**
     * Build a read-only, deterministic plan using canonical database identifiers.
     */
    public function plan(array $records, int $portal, bool $subscribe, bool $unsubscribe): array
    {
        $rows = [];
        $errors = [];
        foreach ($records as $index => $record) {
            if ([] === array_filter($record, static fn (string $value): bool => '' !== trim($value))) {
                continue;
            }
            $row = ['line' => $index + 2, 'user' => trim($record['UserName']), 'course' => trim($record['CourseCode']), 'role' => trim($record['Status'])];
            if ('' === $row['user'] || '' === $row['course'] || \strlen($row['user']) > 255 || \strlen($row['course']) > 40 || !\in_array($row['role'], ['1', '5'], true)) {
                $errors[] = $row + ['status' => 'error', 'message' => 'UserName, CourseCode and a valid Status (1 or 5) are required.'];

                continue;
            }
            $rows[] = $row;
        }
        if ([] !== $errors) {
            return ['validated' => false, 'results' => $errors];
        }
        if ([] === $rows) {
            throw new InvalidArgumentException('The import file contains no enrollment records.');
        }
        $users = $this->em->createQueryBuilder()->select('DISTINCT u.id, u.username')
            ->from(User::class, 'u')->innerJoin(AccessUrlRelUser::class, 'up', 'WITH', 'up.user = u AND up.url = :portal')
            ->where('u.username IN (:names) AND u.id <> 2 AND u.active <> :deleted AND u.status NOT IN (:excluded)')
            ->setParameter('names', array_values(array_unique(array_column($rows, 'user'))))->setParameter('portal', $portal)
            ->setParameter('deleted', User::SOFT_DELETED)->setParameter('excluded', [User::ANONYMOUS, User::ROLE_FALLBACK, DRH])
            ->getQuery()->getArrayResult()
        ;
        $courses = $this->em->createQueryBuilder()->select('DISTINCT c.id, c.code')
            ->from(Course::class, 'c')->innerJoin(AccessUrlRelCourse::class, 'cp', 'WITH', 'cp.course = c AND cp.url = :portal')
            ->where('c.code IN (:codes) AND c.deletedAt IS NULL')
            ->setParameter('codes', array_values(array_unique(array_column($rows, 'course'))))->setParameter('portal', $portal)
            ->getQuery()->getArrayResult()
        ;
        $users = array_column($users, 'id', 'username');
        $courses = array_column($courses, 'id', 'code');
        $desired = [];
        $userNames = [];
        foreach ($rows as $row) {
            $userId = (int) ($users[$row['user']] ?? 0);
            $courseId = (int) ($courses[$row['course']] ?? 0);
            if (!$userId || !$courseId) {
                $errors[] = $row + ['status' => 'error', 'message' => 'Invalid user or course selection.'];

                continue;
            }
            $key = $userId.':'.$courseId;
            if (isset($desired[$key])) {
                $errors[] = $row + ['status' => 'error', 'message' => 'Duplicate or conflicting enrollment record.'];

                continue;
            }
            $desired[$key] = $row + ['userId' => $userId, 'courseId' => $courseId, 'relationId' => null];
            $userNames[$userId] = $row['user'];
        }
        if ([] !== $errors) {
            return ['validated' => false, 'results' => $errors];
        }
        $qb = $this->em->createQueryBuilder()->select('r.id, r.status, r.relationType, c.id AS courseId, c.code, IDENTITY(r.user) AS userId')
            ->from(CourseRelUser::class, 'r')->innerJoin('r.course', 'c')
            ->innerJoin(AccessUrlRelCourse::class, 'cp', 'WITH', 'cp.course = c AND cp.url = :portal')
            ->where('r.user IN (:users) AND c.deletedAt IS NULL')
            ->setParameter('users', array_keys($userNames))->setParameter('portal', $portal)
            ->orderBy('r.id', 'ASC')
        ;
        if (!$unsubscribe) {
            $qb->andWhere('c.id IN (:courses)')->setParameter('courses', array_values($courses));
        }
        $memberships = $qb->setMaxResults(self::MAX_PLAN_ROWS + 1)->getQuery()->getArrayResult();
        if (\count($memberships) > self::MAX_PLAN_ROWS) {
            throw new InvalidArgumentException('Too many course relations. Split the file into smaller batches.');
        }
        $existing = [];
        foreach ($memberships as $membership) {
            $existing[$membership['userId'].':'.$membership['courseId']][] = $membership;
        }
        $results = [];
        $plannedStudents = [];
        $blocked = [];
        foreach ($desired as $key => $row) {
            $relations = $existing[$key] ?? [];
            if ([] !== $relations) {
                $row['relationId'] = (int) $relations[0]['id'];
                $row['role'] = (string) $relations[0]['status'];
                if (1 !== \count($relations) || 0 !== (int) $relations[0]['relationType'] || !\in_array((int) $relations[0]['status'], [CourseRelUser::TEACHER, CourseRelUser::STUDENT], true)) {
                    $blocked[$row['userId']] = true;
                    $results[] = $row + ['status' => 'skipped', 'message' => 'Special or duplicate course relations are protected.'];
                } else {
                    $results[] = $row + ['status' => 'existing', 'message' => 'Existing course role is preserved.'];
                }

                continue;
            }
            if (!$subscribe) {
                $results[] = $row + ['status' => 'skipped', 'message' => 'Enrollment is disabled.'];

                continue;
            }
            $courseId = $row['courseId'];
            $userId = $row['userId'];
            if (STUDENT === (int) $row['role']) {
                $candidates = [...($plannedStudents[$courseId] ?? []), $userId];
                if ($this->courseUserLimitHelper->wouldExceed($courseId, $candidates)) {
                    $results[] = $row + ['status' => 'skipped', 'message' => 'Course enrollment limit reached.'];
                    $blocked[$userId] = true;

                    continue;
                }
                $plannedStudents[$courseId] = $candidates;
            }
            $results[] = $row + ['status' => 'add', 'message' => ''];
        }
        if ($unsubscribe) {
            foreach ($existing as $key => $relations) {
                if (isset($desired[$key])) {
                    continue;
                }
                $relation = $relations[0];
                $userId = (int) $relation['userId'];
                $courseId = (int) $relation['courseId'];
                $row = ['line' => null, 'user' => $userNames[$userId], 'course' => $relation['code'], 'role' => (string) $relation['status'], 'userId' => $userId, 'courseId' => $courseId, 'relationId' => (int) $relation['id']];
                $reason = isset($blocked[$userId]) ? 'Removal skipped because a requested enrollment is blocked.' : $this->removalProtection($userId, $courseId, $portal, $relations);
                $results[] = $row + ['status' => null === $reason ? 'remove' : 'skipped', 'message' => $reason ?? ''];
            }
        }
        if (\count($results) > self::MAX_PLAN_ROWS) {
            throw new InvalidArgumentException('Too many course relations. Split the file into smaller batches.');
        }

        return ['validated' => true, 'results' => $results];
    }

    /**
     * Execute only the reviewed actions. Stop after a failure; the legacy lifecycle is not atomic.
     */
    public function apply(array $rows, int $portal): array
    {
        $results = [];
        $stopped = false;
        foreach ($rows as $row) {
            if (!\in_array($row['status'], ['add', 'remove'], true)) {
                $results[] = $row;

                continue;
            }
            if ($stopped) {
                $row['status'] = 'skipped';
                $row['message'] = 'Not processed. Check the course list before retrying.';
                $results[] = $row;

                continue;
            }
            $userId = $row['userId'];
            $courseId = $row['courseId'];

            try {
                // Other enrollment entrypoints do not participate in the bulk lock.
                $this->assertPairScope($row, $portal);
                $relations = $this->em->createQueryBuilder()->select('r.id, r.status, r.relationType')->from(CourseRelUser::class, 'r')
                    ->where('r.user = :user AND r.course = :course')->setParameter('user', $userId)->setParameter('course', $courseId)
                    ->getQuery()->getArrayResult()
                ;
                if ('add' === $row['status']) {
                    if ([] !== $relations || (STUDENT === (int) $row['role'] && $this->courseUserLimitHelper->wouldExceed($courseId, [$userId]))) {
                        throw new InvalidArgumentException('Enrollment state changed. Preview the file again.');
                    }
                    $result = $this->courseSubscriptions->subscribe($userId, $courseId, (int) $row['role']);
                    if (!$result->done) {
                        $row['status'] = 'error';
                        $row['message'] = $result->message;
                        $stopped = true;
                    } else {
                        $row['status'] = 'enrolled';
                        $row['message'] = '';
                    }
                } else {
                    if (null !== $this->removalProtection($userId, $courseId, $portal, $relations) || (int) $relations[0]['id'] !== $row['relationId'] || (string) $relations[0]['status'] !== $row['role']) {
                        throw new InvalidArgumentException('Enrollment state changed. Preview the file again.');
                    }
                    $course = $this->em->find(Course::class, $courseId);
                    if (null === $course) {
                        throw new InvalidArgumentException('Enrollment failed. Check the course list before retrying.');
                    }
                    $this->courseSubscriptions->unsubscribe([$userId], $course);
                    $row['status'] = 'removed';
                    $row['message'] = '';
                }
            } catch (Throwable $exception) {
                $this->logger->error('Course user CSV import stopped.', ['exception' => $exception, 'courseId' => $courseId, 'userId' => $userId]);
                $row['status'] = 'error';
                $row['message'] = 'Enrollment failed. Check the course list before retrying.';
                $stopped = true;
            }
            $results[] = $row;
        }

        return $results;
    }

    private function assertPairScope(array $row, int $portal): void
    {
        $user = $this->em->createQueryBuilder()->select('COUNT(up.id)')->from(AccessUrlRelUser::class, 'up')->innerJoin('up.user', 'u')
            ->where('u.id = :id AND u.username = :name AND up.url = :portal AND u.active <> :deleted AND u.status NOT IN (:excluded)')
            ->setParameter('id', $row['userId'])->setParameter('name', $row['user'])->setParameter('portal', $portal)
            ->setParameter('deleted', User::SOFT_DELETED)->setParameter('excluded', [User::ANONYMOUS, User::ROLE_FALLBACK, DRH])->getQuery()->getSingleScalarResult()
        ;
        $course = $this->em->createQueryBuilder()->select('COUNT(cp.id)')->from(AccessUrlRelCourse::class, 'cp')->innerJoin('cp.course', 'c')
            ->where('c.id = :id AND c.code = :code AND cp.url = :portal AND c.deletedAt IS NULL')
            ->setParameter('id', $row['courseId'])->setParameter('code', $row['course'])->setParameter('portal', $portal)->getQuery()->getSingleScalarResult()
        ;
        if (!(int) $user || !(int) $course || 0 !== (int) $this->cidReqHelper->getSessionId()) {
            throw new InvalidArgumentException('Invalid user or course selection.');
        }
    }

    private function removalProtection(int $userId, int $courseId, int $portal, array $relations): ?string
    {
        if (1 !== \count($relations) || 0 !== (int) $relations[0]['relationType'] || !\in_array((int) $relations[0]['status'], [CourseRelUser::TEACHER, CourseRelUser::STUDENT], true)) {
            return 'Special or duplicate course relations are protected.';
        }
        if ('true' === $this->settingsManager->getSetting('catalog.course_subscription_in_user_s_session', true)) {
            // The legacy unsubscribe can remove the course from an entire accessible session.
            return 'Removal is disabled while course subscription in user sessions is enabled.';
        }
        $otherPortals = $this->em->createQueryBuilder()->select('COUNT(cp.id)')->from(AccessUrlRelCourse::class, 'cp')
            ->where('cp.course = :course AND cp.url <> :portal')->setParameter('course', $courseId)->setParameter('portal', $portal)->getQuery()->getSingleScalarResult()
        ;
        if ((int) $otherPortals > 0) {
            return 'Courses shared with another portal are protected from removal.';
        }
        $sessions = $this->em->createQueryBuilder()->select('COUNT(s.id)')->from(SessionRelCourseRelUser::class, 's')
            ->where('s.user = :user AND s.course = :course')->setParameter('user', $userId)->setParameter('course', $courseId)->getQuery()->getSingleScalarResult()
        ;
        if ((int) $sessions > 0) {
            return 'Session or group memberships are protected from removal.';
        }
        // These legacy group relations are removed by CourseSubscriptionWriter even when no session is selected.
        foreach ([CGroupRelUser::class, CGroupRelTutor::class] as $entity) {
            $groups = $this->em->createQueryBuilder()->select('COUNT(g.iid)')->from($entity, 'g')
                ->where('g.user = :user AND g.cId = :course')->setParameter('user', $userId)->setParameter('course', $courseId)->getQuery()->getSingleScalarResult()
            ;
            if ((int) $groups > 0) {
                return 'Session or group memberships are protected from removal.';
            }
        }

        return null;
    }
}
