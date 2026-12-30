<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PDO;
use RuntimeException;

use const PHP_BINARY;

/**
 * Characterization of the SQL the BuyCourses recurring endpoints (paypal_recurring_ipn.php and
 * process_recurring_subscriptions.php) used to run inline, now in BuyCoursesPlugin: the IPN event log insert
 * (deduplicated by event_key) and the selection of the closed courses that are due to be hidden.
 * Written to pass on the MySQL-only implementation (INSERT IGNORE + ROW_COUNT(), DATE_SUB) and kept for the DBAL one.
 */
final class BuyCoursesRecurringSqlTest extends BuyCoursesCharacterizationTestCase
{
    public static function setUpBeforeClass(): void
    {
        PluginTestDatabase::skipUnlessMySql();
        parent::setUpBeforeClass();
        // The IPN log table is created on demand by the endpoint; DDL cannot run inside the DAMA transaction.
        $pdo = new PDO(
            \sprintf(
                'mysql:host=%s;port=%s;dbname=%s',
                $_SERVER['DATABASE_HOST'] ?? '127.0.0.1',
                $_SERVER['DATABASE_PORT'] ?? '3306',
                ($_SERVER['DATABASE_NAME'] ?? 'chamilo').($_SERVER['DATABASE_TEST_SUFFIX'] ?? '_test').($_SERVER['TEST_TOKEN'] ?? '')
            ),
            $_SERVER['DATABASE_USER'] ?? 'root',
            $_SERVER['DATABASE_PASSWORD'] ?? ''
        );
        if (!$pdo->query("SHOW TABLES LIKE 'plugin_buycourses_recurring_ipn_log'")->fetch()) {
            exec('APP_ENV=test '.escapeshellarg(PHP_BINARY).' -d memory_limit=2G '.escapeshellarg(__DIR__.'/BuyCoursesInstallSchema.php').' 2>&1', $out, $status);
            if (0 !== $status) {
                throw new RuntimeException('BuyCourses schema install failed: '.implode("\n", $out));
            }
        }
    }

    private function record(string $key, string $profile = 'I-P1', string $txn = 'T1', string $type = 'recurring_payment', string $status = 'completed', string $payload = '{"a":1}', string $at = '2030-01-02 03:04:05'): bool
    {
        return $this->plugin->recordRecurringIpnEvent($key, $profile, $txn, $type, $status, $payload, $at);
    }

    public function testFirstDeliveryOfAnEventIsRecordedWithAllItsFields(): void
    {
        $this->assertTrue($this->record('txn:BC1', 'I-P9', 'TX9', 'recurring_payment_failed', 'failed', '{"x":"o\'brien \"q\""}', '2030-05-06 07:08:09'));

        $row = $this->conn->fetchAssociative("SELECT * FROM plugin_buycourses_recurring_ipn_log WHERE event_key = 'txn:BC1'");
        $this->assertSame(['I-P9', 'TX9', 'recurring_payment_failed', 'failed', '{"x":"o\'brien \"q\""}', '2030-05-06 07:08:09'], [
            $row['profile_id'], $row['txn_id'], $row['txn_type'], $row['payment_status'], $row['raw_payload'], $row['processed_at'],
        ]);
    }

    public function testSecondDeliveryOfTheSameEventKeyIsADuplicateAndChangesNothing(): void
    {
        $this->assertTrue($this->record('txn:BC2', 'I-P1', 'T1'));

        $this->assertFalse($this->record('txn:BC2', 'I-OTHER', 'T2', 'other', 'pending', '{}', '2031-01-01 00:00:00'));

        $rows = $this->conn->fetchAllAssociative("SELECT profile_id, txn_id FROM plugin_buycourses_recurring_ipn_log WHERE event_key = 'txn:BC2'");
        $this->assertSame([['profile_id' => 'I-P1', 'txn_id' => 'T1']], $rows, 'the first record is kept');
    }

    public function testDistinctEventKeysAreAllRecordedEvenForTheSameProfile(): void
    {
        $this->assertTrue($this->record('txn:BC3a', 'I-SAME'));
        $this->assertTrue($this->record('txn:BC3b', 'I-SAME'));

        $this->assertSame(2, (int) $this->conn->fetchOne("SELECT COUNT(*) FROM plugin_buycourses_recurring_ipn_log WHERE profile_id = 'I-SAME'"));
    }

    public function testAnEventReleasedForRetryCanBeRecordedAgain(): void
    {
        $this->assertTrue($this->record('txn:BC4'));
        $this->conn->executeStatement("DELETE FROM plugin_buycourses_recurring_ipn_log WHERE event_key = 'txn:BC4'");

        $this->assertTrue($this->record('txn:BC4'));
    }

    private function closedCourse(int $saleId, int $courseId, ?string $closedAt, string $status = 'closed'): int
    {
        $this->conn->insert('plugin_buycourses_subscription_course', [
            'service_sale_id' => $saleId, 'service_id' => 1, 'course_id' => $courseId, 'user_id' => 1, 'status' => $status,
            'context_json' => '{"k":"v"}', 'created_at' => '2029-01-01 00:00:00', 'closed_at' => $closedAt,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function dueIds(int $saleId, string $now, int $days): array
    {
        return array_map('intval', array_column($this->plugin->getClosedSubscriptionCoursesDueForHiding($saleId, $now, $days), 'id'));
    }

    public function testClosedCourseIsDueExactlyWhenClosedForAtLeastTheGracePeriod(): void
    {
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $onTheLimit = $this->closedCourse(901, 1, '2030-01-01 12:00:00');
        $tooRecent = $this->closedCourse(901, 2, '2030-01-01 12:00:01');

        // 10 days before 2030-01-11 12:00:00 is exactly the first closed_at: "<=" includes it.
        $this->assertSame([$onTheLimit], $this->dueIds(901, '2030-01-11 12:00:00', 10));
        $this->assertSame([$onTheLimit, $tooRecent], $this->dueIds(901, '2030-01-11 12:00:01', 10));
        $this->assertSame([], $this->dueIds(901, '2030-01-11 11:59:59', 10));
    }

    public function testGracePeriodArithmeticCrossesMonthAndYearBoundaries(): void
    {
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $id = $this->closedCourse(902, 1, '2029-12-25 00:00:00');

        $this->assertSame([$id], $this->dueIds(902, '2030-01-04 00:00:00', 10));
        $this->assertSame([], $this->dueIds(902, '2030-01-03 23:59:59', 10));
    }

    public function testZeroGracePeriodMakesEveryClosedCourseDueOnceItsClosingMomentPassed(): void
    {
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $id = $this->closedCourse(903, 1, '2030-03-03 03:03:03');

        $this->assertSame([$id], $this->dueIds(903, '2030-03-03 03:03:03', 0));
        $this->assertSame([], $this->dueIds(903, '2030-03-03 03:03:02', 0));
    }

    public function testOnlyClosedCoursesOfThatSaleWithAClosingDateAndALiveCourseAreDue(): void
    {
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $due = $this->closedCourse(904, 1, '2020-01-01 00:00:00');
        $this->closedCourse(905, 2, '2020-01-01 00:00:00');
        $this->assertSame([$due], $this->dueIds(904, '2030-01-01 00:00:00', 1), 'another sale is left out');

        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $this->closedCourse(904, 2, '2020-01-01 00:00:00', 'hidden');
        $this->assertSame([], $this->dueIds(904, '2030-01-01 00:00:00', 1), 'an already hidden one');

        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $this->closedCourse(904, 1, null);
        $this->assertSame([], $this->dueIds(904, '2030-01-01 00:00:00', 1), 'no closing date');

        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $this->closedCourse(904, 2, '2020-01-01 00:00:00');
        $this->conn->update('course', ['deleted_at' => '2025-01-01 00:00:00'], ['id' => 2]);
        $this->assertSame([], $this->dueIds(904, '2030-01-01 00:00:00', 1), 'a deleted course is never hidden');
    }

    public function testDueRowsCarryTheFieldsTheCronNeedsInIdOrder(): void
    {
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $this->conn->update('course', ['visibility' => 2], ['id' => 1]);
        $a = $this->closedCourse(906, 2, '2020-01-01 00:00:00');
        $b = $this->closedCourse(906, 1, '2020-01-01 00:00:00');

        $rows = $this->plugin->getClosedSubscriptionCoursesDueForHiding(906, '2030-01-01 00:00:00', 1);

        $this->assertSame([$a, $b], array_map('intval', array_column($rows, 'id')));
        $this->assertSame(['id', 'course_id', 'closed_at', 'context_json', 'current_visibility'], array_keys($rows[0]));
        $this->assertSame('{"k":"v"}', $rows[0]['context_json']);
        $this->assertSame(2, (int) $rows[1]['current_visibility']);
    }

    public function testTheIdOfTheRecurringTablesTheCronUpdatesByIsTheirPrimaryKey(): void
    {
        // The cron updates these rows with "WHERE id = ?": it needs id to be unique so that no LIMIT 1 is required.
        $sm = $this->conn->createSchemaManager();
        foreach (['plugin_buycourses_subscription_course', 'plugin_buycourses_service_sale', 'course'] as $table) {
            $primary = $sm->introspectTable($table)->getPrimaryKey();
            $this->assertNotNull($primary, $table);
            $this->assertSame(['id'], $primary->getColumns(), $table);
        }
    }
}
