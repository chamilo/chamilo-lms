<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use BuyCoursesPlugin;
use Chamilo\CoreBundle\Framework\Container;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

final class BuyCoursesExpiryHelper
{
    private const string TABLE_SETTINGS = 'settings';
    private const string TABLE_COURSE = 'course';
    private const string TABLE_COURSE_REL_USER = 'course_rel_user';
    private const string TABLE_EXTRA_FIELD = 'extra_field';
    private const string TABLE_SERVICES_SALE = 'plugin_buycourses_service_sale';
    private const string TABLE_SERVICE_REL_EXTRA_FIELD = 'plugin_buycourses_service_rel_extra_field';
    private const string TABLE_FROZEN_ENROLLMENT = 'plugin_buycourses_frozen_enrollment';
    private const string TABLE_SUBSCRIPTION_COURSE = 'plugin_buycourses_subscription_course';

    private const int SERVICE_STATUS_COMPLETED = 1;
    private const int COURSE_USER_STATUS_TEACHER = 1;
    private const int COURSE_USER_STATUS_STUDENT = 5;
    private const int COURSE_RELATION_TYPE_HRM = 1;
    private const int COURSE_VISIBILITY_CLOSED = 0;
    private const int COURSE_VISIBILITY_REGISTERED = 1;

    private const string SUBSCRIPTION_COURSE_STATUS_CLOSED = 'closed';
    private const string SUBSCRIPTION_COURSE_STATUS_HIDDEN = 'hidden';
    private const string SUBSCRIPTION_COURSE_STATUS_ACTIVE = 'active';

    private ?bool $buyCoursesAvailable = null;

    /**
     * @param int|null $accessUrlId Access URL whose settings apply; null = the URL of the current request
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly ?int $accessUrlId = null,
    ) {}

    public function processExpiredServiceBenefits(): int
    {
        if (!$this->isBuyCoursesAvailable()) {
            return 0;
        }

        $processedUsers = 0;

        foreach ($this->getExpiredBuyerIds() as $userId) {
            if ($userId <= 0) {
                continue;
            }

            $this->processExpiredCourseCreationForUser($userId);
            $this->processExpiredHostingLimitForUser($userId);

            $processedUsers++;
        }

        return $processedUsers;
    }

    public function isFrozenEnrollment(int $courseId, int $userId): bool
    {
        if ($courseId <= 0 || $userId <= 0) {
            return false;
        }

        if (!$this->isBuyCoursesAvailable()) {
            return false;
        }

        $sql = 'SELECT 1
                FROM '.self::TABLE_FROZEN_ENROLLMENT.'
                WHERE course_id = :courseId
                  AND user_id = :userId
                LIMIT 1';

        $result = $this->connection->fetchOne(
            $sql,
            [
                'courseId' => $courseId,
                'userId' => $userId,
            ]
        );

        return false !== $result && null !== $result;
    }

    private function isBuyCoursesAvailable(): bool
    {
        if (null !== $this->buyCoursesAvailable) {
            return $this->buyCoursesAvailable;
        }

        if (!BuyCoursesPlugin::create()->isEnabled()) {
            return $this->buyCoursesAvailable = false;
        }

        try {
            $schemaManager = $this->connection->createSchemaManager();

            foreach ([
                self::TABLE_SERVICES_SALE,
                self::TABLE_SERVICE_REL_EXTRA_FIELD,
                self::TABLE_FROZEN_ENROLLMENT,
                self::TABLE_SUBSCRIPTION_COURSE,
            ] as $tableName) {
                if (!$schemaManager->tablesExist([$tableName])) {
                    return $this->buyCoursesAvailable = false;
                }
            }
        } catch (Exception) {
            return $this->buyCoursesAvailable = false;
        }

        return $this->buyCoursesAvailable = true;
    }

    private function processExpiredCourseCreationForUser(int $userId): void
    {
        $limit = $this->getEffectiveMaxCoursesLimitForUser($userId);

        if ($limit <= 0) {
            return;
        }

        $courseIds = $this->getManagedCourseIdsByUser($userId);

        if (\count($courseIds) <= $limit) {
            return;
        }

        $excessCourseIds = \array_slice($courseIds, $limit);
        $now = $this->getUtcNow();

        foreach ($excessCourseIds as $courseId) {
            $this->closeCourseAndTrackSubscription((int) $courseId, $now);
        }
    }

    /**
     * Closes a course and, when it was created under a BuyCourses service subscription,
     * records the closure in plugin_buycourses_subscription_course (including its
     * pre-closure visibility) so that a later renewal can find and reverse it.
     *
     * Without this bookkeeping, a course closed here is indistinguishable from one that
     * was never linked to a subscription at all, and nothing (including the recurring
     * subscriptions processor and its reactivateCoursesForSubscriptionSale logic) will
     * ever reopen it again.
     */
    private function closeCourseAndTrackSubscription(int $courseId, string $now): void
    {
        if ($courseId <= 0) {
            return;
        }

        $subscriptionCourse = $this->connection->fetchAssociative(
            'SELECT id, status, context_json
             FROM '.self::TABLE_SUBSCRIPTION_COURSE.'
             WHERE course_id = :courseId',
            ['courseId' => $courseId]
        );

        if (false !== $subscriptionCourse
            && !\in_array($subscriptionCourse['status'], [self::SUBSCRIPTION_COURSE_STATUS_CLOSED, self::SUBSCRIPTION_COURSE_STATUS_HIDDEN], true)
        ) {
            $currentVisibility = (int) $this->connection->fetchOne(
                'SELECT visibility FROM '.self::TABLE_COURSE.' WHERE id = :courseId',
                ['courseId' => $courseId]
            );

            $context = $this->decodeContext($subscriptionCourse['context_json'] ?? null);
            if (!isset($context['previous_visibility']) || (int) $context['previous_visibility'] <= 0) {
                $context['previous_visibility'] = $currentVisibility;
            }
            $context['closed_at'] = $now;
            $context['last_action'] = 'closed';

            $this->connection->update(
                self::TABLE_SUBSCRIPTION_COURSE,
                [
                    'status' => self::SUBSCRIPTION_COURSE_STATUS_CLOSED,
                    'context_json' => json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'closed_at' => $now,
                    'updated_at' => $now,
                    'last_action' => 'closed',
                ],
                ['id' => (int) $subscriptionCourse['id']]
            );
        }

        $this->connection->update(
            self::TABLE_COURSE,
            ['visibility' => self::COURSE_VISIBILITY_CLOSED],
            ['id' => $courseId]
        );
    }

    /**
     * Reopens every course this user had closed via closeCourseAndTrackSubscription(),
     * restoring each course's pre-closure visibility. Meant to be called from the
     * service-sale renewal path (BuyCoursesPlugin::applyServiceBenefitsFromSale()) so
     * that paying again actually restores access, not just the benefit extra-field
     * payload.
     *
     * Only acts on courses tracked in plugin_buycourses_subscription_course; a managed
     * course that was never linked to a BuyCourses subscription is left untouched, same
     * as before this method existed.
     *
     * When $serviceSaleId/$serviceId are given (the sale that just completed and
     * triggered this call), a reactivated row belonging to that same service also gets
     * its service_sale_id repointed to that sale. Without this, the row stays linked
     * forever to the original (now permanently expired) sale it was created under: the
     * recurring subscriptions processor's own expiry sweep (process_recurring_subscriptions.php)
     * re-matches that stale, long-expired sale on every run and re-closes the course, even
     * though the buyer has since paid again and holds a currently active sale for it.
     * Scoped to matching service_id so a renewal of one service never reassigns a course
     * tracked under a different service the same buyer also happens to hold.
     */
    public function reactivateClosedCoursesForUser(int $userId, int $serviceSaleId = 0, int $serviceId = 0): int
    {
        if ($userId <= 0 || !$this->isBuyCoursesAvailable()) {
            return 0;
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, course_id, service_id, context_json
             FROM '.self::TABLE_SUBSCRIPTION_COURSE.'
             WHERE user_id = :userId
               AND status IN (:closed, :hidden)',
            [
                'userId' => $userId,
                'closed' => self::SUBSCRIPTION_COURSE_STATUS_CLOSED,
                'hidden' => self::SUBSCRIPTION_COURSE_STATUS_HIDDEN,
            ]
        );

        if ([] === $rows) {
            return 0;
        }

        $now = $this->getUtcNow();
        $reactivated = 0;

        foreach ($rows as $row) {
            $courseId = (int) ($row['course_id'] ?? 0);

            if ($courseId <= 0) {
                continue;
            }

            $context = $this->decodeContext($row['context_json'] ?? null);
            $previousVisibility = (int) ($context['previous_visibility'] ?? 0);

            if ($previousVisibility <= 0) {
                $previousVisibility = self::COURSE_VISIBILITY_REGISTERED;
            }

            $context['last_action'] = 'reactivated';
            $context['reactivated_at'] = $now;

            $this->connection->update(
                self::TABLE_COURSE,
                ['visibility' => $previousVisibility],
                ['id' => $courseId]
            );

            $updateData = [
                'status' => self::SUBSCRIPTION_COURSE_STATUS_ACTIVE,
                'context_json' => json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'closed_at' => null,
                'hidden_at' => null,
                'updated_at' => $now,
                'last_action' => 'reactivated',
            ];

            if ($serviceSaleId > 0 && $serviceId > 0 && $serviceId === (int) ($row['service_id'] ?? 0)) {
                $updateData['service_sale_id'] = $serviceSaleId;
            }

            $this->connection->update(
                self::TABLE_SUBSCRIPTION_COURSE,
                $updateData,
                ['id' => (int) $row['id']]
            );

            $reactivated++;
        }

        return $reactivated;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeContext(?string $contextJson): array
    {
        if (null === $contextJson || '' === $contextJson) {
            return [];
        }

        $decoded = json_decode($contextJson, true);

        return \is_array($decoded) ? $decoded : [];
    }

    private function processExpiredHostingLimitForUser(int $userId): void
    {
        $courseIds = $this->getManagedCourseIdsByUser($userId);

        foreach ($courseIds as $courseId) {
            $limit = $this->getEffectiveUsersPerCourseLimitForCourse($courseId);
            $this->freezeExcessEnrollmentsForCourse($courseId, $limit);
        }
    }

    /**
     * @return int[]
     */
    private function getExpiredBuyerIds(): array
    {
        $sql = 'SELECT DISTINCT buyer_id
                FROM '.self::TABLE_SERVICES_SALE.'
                WHERE status = :status
                  AND date_end IS NOT NULL
                  AND date_end < :now
                ORDER BY buyer_id ASC';

        $result = $this->connection->executeQuery(
            $sql,
            [
                'status' => self::SERVICE_STATUS_COMPLETED,
                'now' => $this->getUtcNow(),
            ]
        )->fetchFirstColumn();

        return array_values(
            array_filter(
                array_map('intval', $result),
                static fn (int $userId): bool => $userId > 0
            )
        );
    }

    /**
     * @return int[]
     */
    private function getManagedCourseIdsByUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $sql = 'SELECT DISTINCT c_id
                FROM '.self::TABLE_COURSE_REL_USER.'
                WHERE user_id = :userId
                  AND status = :status
                  AND (relation_type IS NULL OR relation_type <> :hrmRelationType)
                ORDER BY c_id ASC';

        $result = $this->connection->executeQuery(
            $sql,
            [
                'userId' => $userId,
                'status' => self::COURSE_USER_STATUS_TEACHER,
                'hrmRelationType' => self::COURSE_RELATION_TYPE_HRM,
            ]
        )->fetchFirstColumn();

        return array_values(
            array_filter(
                array_map('intval', $result),
                static fn (int $courseId): bool => $courseId > 0
            )
        );
    }

    /**
     * @return int[]
     */
    private function getCourseManagerIdsForCourse(int $courseId): array
    {
        if ($courseId <= 0) {
            return [];
        }

        $sql = 'SELECT DISTINCT user_id
                FROM '.self::TABLE_COURSE_REL_USER.'
                WHERE c_id = :courseId
                  AND status = :status
                  AND (relation_type IS NULL OR relation_type <> :hrmRelationType)
                ORDER BY user_id ASC';

        $result = $this->connection->executeQuery(
            $sql,
            [
                'courseId' => $courseId,
                'status' => self::COURSE_USER_STATUS_TEACHER,
                'hrmRelationType' => self::COURSE_RELATION_TYPE_HRM,
            ]
        )->fetchFirstColumn();

        return array_values(
            array_filter(
                array_map('intval', $result),
                static fn (int $userId): bool => $userId > 0
            )
        );
    }

    private function getEffectiveMaxCoursesLimitForUser(int $userId): int
    {
        $serviceLimit = $this->getLatestActiveGrantedValueFromSales($userId, 'buycourses_max_courses');
        if (null !== $serviceLimit && $serviceLimit > 0) {
            return $serviceLimit;
        }

        return $this->getSettingAsPositiveInt(
            'max_courses_per_user',
            'platform.max_courses_per_user'
        );
    }

    private function getEffectiveUsersPerCourseLimitForCourse(int $courseId): int
    {
        $limit = $this->getSettingAsPositiveInt(
            'hosting_limit_users_per_course',
            'platform.hosting_limit_users_per_course'
        );

        foreach ($this->getCourseManagerIdsForCourse($courseId) as $managerId) {
            $serviceLimit = $this->getLatestActiveGrantedValueFromSales($managerId, 'buycourses_hosting_limit');

            if (null !== $serviceLimit && $serviceLimit > $limit) {
                $limit = $serviceLimit;
            }
        }

        return $limit;
    }

    private function getLatestActiveGrantedValueFromSales(int $userId, string $variable): ?int
    {
        if ($userId <= 0 || '' === $variable) {
            return null;
        }

        $sql = 'SELECT rel.granted_value
                FROM '.self::TABLE_SERVICE_REL_EXTRA_FIELD.' rel
                INNER JOIN '.self::TABLE_EXTRA_FIELD.' ef
                    ON ef.id = rel.extra_field_id
                INNER JOIN '.self::TABLE_SERVICES_SALE.' ss
                    ON ss.service_id = rel.service_id
                WHERE ef.variable = :variable
                  AND ss.buyer_id = :userId
                  AND ss.status = :status
                  AND ss.date_end >= :now
                ORDER BY ss.date_end DESC, ss.id DESC
                LIMIT 1';

        $value = $this->connection->fetchOne(
            $sql,
            [
                'variable' => $variable,
                'userId' => $userId,
                'status' => self::SERVICE_STATUS_COMPLETED,
                'now' => $this->getUtcNow(),
            ]
        );

        if (false === $value || null === $value) {
            return null;
        }

        $value = (int) $value;

        return $value > 0 ? $value : null;
    }

    private function clearFrozenEnrollmentsForCourse(int $courseId): void
    {
        if ($courseId <= 0) {
            return;
        }

        $this->connection->delete(
            self::TABLE_FROZEN_ENROLLMENT,
            ['course_id' => $courseId]
        );
    }

    private function freezeExcessEnrollmentsForCourse(int $courseId, int $limit): void
    {
        if ($courseId <= 0) {
            return;
        }

        if ($limit <= 0) {
            $this->clearFrozenEnrollmentsForCourse($courseId);

            return;
        }

        $sql = 'SELECT user_id
                FROM '.self::TABLE_COURSE_REL_USER.'
                WHERE c_id = :courseId
                  AND status = :status
                  AND (relation_type IS NULL OR relation_type <> :hrmRelationType)
                ORDER BY user_id ASC';

        $result = $this->connection->executeQuery(
            $sql,
            [
                'courseId' => $courseId,
                'status' => self::COURSE_USER_STATUS_STUDENT,
                'hrmRelationType' => self::COURSE_RELATION_TYPE_HRM,
            ]
        )->fetchFirstColumn();

        $studentIds = array_values(
            array_filter(
                array_map('intval', $result),
                static fn (int $studentId): bool => $studentId > 0
            )
        );

        $this->clearFrozenEnrollmentsForCourse($courseId);

        if (\count($studentIds) <= $limit) {
            return;
        }

        $excessIds = \array_slice($studentIds, $limit);

        foreach ($excessIds as $studentId) {
            $this->connection->insert(
                self::TABLE_FROZEN_ENROLLMENT,
                [
                    'course_id' => $courseId,
                    'user_id' => $studentId,
                    'frozen_since' => $this->getUtcNow(),
                ]
            );
        }
    }

    private function getSettingAsPositiveInt(string ...$variables): int
    {
        foreach ($variables as $variable) {
            $value = $this->getSettingForCurrentAccessUrl($variable);

            if (null === $value || '' === $value) {
                continue;
            }

            return max(0, (int) $value);
        }

        return 0;
    }

    /**
     * Raw value of a setting for the current access URL, resolved like SettingsManager does for the rest of the
     * platform: the main URL (id 1) row is the base; a sub URL overrides it with its own row only when the main row
     * is neither locked (access_url_locked) nor non-changeable (access_url_changeable = 0).
     */
    private function getSettingForCurrentAccessUrl(string $variable): ?string
    {
        $accessUrlId = $this->accessUrlId
            ?? (null !== Container::$container ? Container::getAccessUrlUtil()->getCurrentId() : 1);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT access_url, selected_value, access_url_locked, access_url_changeable
             FROM '.self::TABLE_SETTINGS.'
             WHERE variable = :variable
               AND access_url IN (1, :accessUrl)',
            [
                'variable' => $variable,
                'accessUrl' => $accessUrlId,
            ]
        );

        $main = null;
        $current = null;
        foreach ($rows as $row) {
            if (1 === (int) $row['access_url']) {
                $main = $row;
            }
            if ($accessUrlId === (int) $row['access_url']) {
                $current = $row;
            }
        }

        if (null !== $current && 1 !== $accessUrlId) {
            $mainAllowsOverride = null === $main
                || (1 !== (int) $main['access_url_locked'] && 0 !== (int) $main['access_url_changeable']);

            if ($mainAllowsOverride) {
                return null === $current['selected_value'] ? null : (string) $current['selected_value'];
            }
        }

        $row = $main ?? $current;

        return null === $row || null === $row['selected_value'] ? null : (string) $row['selected_value'];
    }

    private function getUtcNow(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->format('Y-m-d H:i:s')
        ;
    }
}
