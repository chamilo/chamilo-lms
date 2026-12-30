<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use BuyCoursesPlugin;
use PDO;
use ReflectionMethod;
use RuntimeException;

use const PHP_BINARY;

/**
 * Pins the reads and writes that the BuyCourses recurring cron (process_recurring_subscriptions.php), the PayPal
 * IPN endpoint (paypal_recurring_ipn.php) and the sales export (export_report.php) run through the plugin: which
 * subscription courses and sales they pick, what they write, and how the export filters are bound.
 */
final class BuyCoursesRecurringQueriesTest extends BuyCoursesCharacterizationTestCase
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

    private function subscriptionCourse(int $saleId, int $courseId, string $status, string $context = '{"k":"v"}'): int
    {
        $this->conn->insert('plugin_buycourses_subscription_course', [
            'service_sale_id' => $saleId, 'service_id' => 1, 'course_id' => $courseId, 'user_id' => 1, 'status' => $status,
            'context_json' => $context, 'created_at' => '2029-01-01 00:00:00',
            'closed_at' => '2029-02-01 00:00:00', 'hidden_at' => '2029-03-01 00:00:00', 'deleted_at' => '2029-04-01 00:00:00',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function service(string $name, int $renewable, int $appliesTo = 3): int
    {
        $this->conn->insert('plugin_buycourses_services', [
            'name' => $name, 'description' => '', 'price' => 10, 'duration_days' => 30, 'renewable' => $renewable,
            'applies_to' => $appliesTo, 'owner_id' => 1, 'visibility' => 1, 'video_url' => '', 'image' => '',
            'service_information' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function serviceSale(int $serviceId, string $reference, int $status, int $recurring, string $dateEnd): int
    {
        $this->conn->insert('plugin_buycourses_service_sale', [
            'service_id' => $serviceId, 'reference' => $reference, 'currency_id' => 1, 'price' => 10, 'node_type' => 1, 'node_id' => 1,
            'buyer_id' => 1, 'buy_date' => '2029-01-01 00:00:00', 'date_end' => $dateEnd, 'status' => $status,
            'payment_type' => 1, 'recurring_payment' => $recurring,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return int[]
     */
    private function ids(array $rows): array
    {
        return array_map('intval', array_column($rows, 'id'));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return string[]
     */
    private function sortedReferences(array $rows, string $prefix): array
    {
        $references = array_values(array_filter(
            array_column($rows, 'reference'),
            static fn (string $reference): bool => str_starts_with($reference, $prefix)
        ));
        sort($references);

        return $references;
    }

    public function testActiveSubscriptionCoursesAreOnlyTheActiveOnesOfThatSaleWithALiveCourse(): void
    {
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $this->conn->update('course', ['visibility' => 2], ['id' => 2]);
        $a = $this->subscriptionCourse(710, 2, 'active');
        $this->subscriptionCourse(711, 1, 'active');

        $rows = $this->plugin->getActiveSubscriptionCoursesOfSale(710);

        $this->assertSame([$a], $this->ids($rows), 'only that sale');
        $this->assertSame(['id', 'course_id', 'status', 'context_json', 'current_visibility'], array_keys($rows[0]));
        $this->assertSame(2, (int) $rows[0]['current_visibility'], 'the visibility the course has now');

        $this->conn->update('course', ['deleted_at' => '2025-01-01 00:00:00'], ['id' => 2]);
        $this->assertSame([], $this->ids($this->plugin->getActiveSubscriptionCoursesOfSale(710)), 'a deleted course is left out');

        $this->conn->update('course', ['deleted_at' => null], ['id' => 2]);
        $this->conn->update('plugin_buycourses_subscription_course', ['status' => 'closed'], ['id' => $a]);
        $this->assertSame([], $this->ids($this->plugin->getActiveSubscriptionCoursesOfSale(710)), 'a closed one is left out');
    }

    public function testActiveSubscriptionCoursesLeaveOutTheExcludedIdsAndIgnoreInvalidOnes(): void
    {
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $a = $this->subscriptionCourse(712, 1, 'active');
        $b = $this->subscriptionCourse(712, 2, 'active');

        $this->assertSame([$b], $this->ids($this->plugin->getActiveSubscriptionCoursesOfSale(712, [$a, $a, 0, -4])));
        $this->assertSame([], $this->ids($this->plugin->getActiveSubscriptionCoursesOfSale(712, [$a, $b])));
        $this->assertSame([$a, $b], $this->ids($this->plugin->getActiveSubscriptionCoursesOfSale(712, [0, -1])), 'nothing valid to exclude');
    }

    public function testClosedOrHiddenCoursesAreTheOnesARenewalGivesBack(): void
    {
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $closed = $this->subscriptionCourse(713, 1, 'closed');
        $hidden = $this->subscriptionCourse(713, 2, 'hidden');
        $this->subscriptionCourse(713, 93, 'active');
        $this->subscriptionCourse(714, 94, 'closed');

        $rows = $this->plugin->getClosedOrHiddenSubscriptionCoursesOfSale(713);

        $this->assertSame([$closed, $hidden], $this->ids($rows));
        $this->assertSame(['id', 'course_id', 'status', 'context_json'], array_keys($rows[0]));
    }

    public function testSettingACourseVisibilityTouchesOnlyThatCourse(): void
    {
        $this->conn->update('course', ['visibility' => 2], ['id' => 1]);
        $this->conn->update('course', ['visibility' => 2], ['id' => 2]);

        $this->assertTrue($this->plugin->setCourseVisibility(1, 4));

        $this->assertSame(4, (int) $this->conn->fetchOne('SELECT visibility FROM course WHERE id = 1'));
        $this->assertSame(2, (int) $this->conn->fetchOne('SELECT visibility FROM course WHERE id = 2'));
        $this->assertTrue($this->plugin->setCourseVisibility(1, 4), 'writing the same value is not a failure');
    }

    public function testUpdatingASubscriptionCourseWritesNullsAndQuotesTheContextSafely(): void
    {
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_subscription_course');
        $id = $this->subscriptionCourse(715, 1, 'closed');
        $other = $this->subscriptionCourse(715, 95, 'closed');
        $context = '{"name":"o\'brien \"q\"","path":"a\\\b"}';

        $this->assertTrue($this->plugin->updateSubscriptionCourse($id, [
            'status' => 'active', 'context_json' => $context, 'closed_at' => null, 'hidden_at' => null, 'deleted_at' => null,
            'updated_at' => '2030-05-06 07:08:09', 'last_action' => 'reactivated',
        ]));

        $row = $this->conn->fetchAssociative('SELECT * FROM plugin_buycourses_subscription_course WHERE id = ?', [$id]);
        $this->assertSame(['active', $context, null, null, null, '2030-05-06 07:08:09', 'reactivated'], [
            $row['status'], $row['context_json'], $row['closed_at'], $row['hidden_at'], $row['deleted_at'], $row['updated_at'], $row['last_action'],
        ]);
        $this->assertSame('closed', $this->conn->fetchOne('SELECT status FROM plugin_buycourses_subscription_course WHERE id = ?', [$other]));
    }

    public function testAFailingWriteIsReportedAsFalseInsteadOfThrowing(): void
    {
        $this->assertFalse($this->plugin->updateSubscriptionCourse(1, ['no_such_column' => 1]));
    }

    public function testExpiredRenewableSalesAreTheCompletedOnesEndedBeforeNowInTheGivenRecurringStates(): void
    {
        $renewable = $this->service('W6 renewable', 1);
        $oneOff = $this->service('W6 one-off', 0);
        $completed = BuyCoursesPlugin::SERVICE_STATUS_COMPLETED;
        $this->serviceSale($renewable, 'W6-ENABLED', $completed, 1, '2030-01-01 00:00:00');
        $this->serviceSale($renewable, 'W6-CANCELLED', $completed, 3, '2030-01-01 00:00:00');
        $this->serviceSale($renewable, 'W6-NEVER', $completed, 0, '2030-01-01 00:00:00');
        $this->serviceSale($renewable, 'W6-PENDING', 0, 1, '2030-01-01 00:00:00');
        $this->serviceSale($oneOff, 'W6-ONEOFF', $completed, 1, '2030-01-01 00:00:00');
        $this->serviceSale($renewable, 'W6-STILL-RUNNING', $completed, 1, '2030-01-02 00:00:00');
        $this->serviceSale($renewable, 'W6-ENDS-NOW', $completed, 1, '2030-01-01 12:00:00');

        $rows = $this->plugin->getExpiredRenewableServiceSales('2030-01-01 12:00:00', [1, 3]);

        $this->assertSame(['W6-CANCELLED', 'W6-ENABLED'], $this->sortedReferences($rows, 'W6-'));
        $enabled = array_values(array_filter($rows, static fn (array $row): bool => 'W6-ENABLED' === $row['reference']))[0];
        $this->assertSame('W6 renewable', $enabled['service_name']);
        $this->assertArrayHasKey('subscription_behavior_json', $enabled);
    }

    public function testRunningRecurringSalesAreTheEnabledOnesStillRunningAtNow(): void
    {
        $renewable = $this->service('W6 renewable', 1);
        $completed = BuyCoursesPlugin::SERVICE_STATUS_COMPLETED;
        $this->serviceSale($renewable, 'W6-RUN-A', $completed, 1, '2030-06-01 00:00:00');
        $this->serviceSale($renewable, 'W6-RUN-ON-THE-DAY', $completed, 1, '2030-01-01 12:00:00');
        $this->serviceSale($renewable, 'W6-RUN-ENDED', $completed, 1, '2030-01-01 11:59:59');
        $this->serviceSale($renewable, 'W6-RUN-SUSPENDED', $completed, 2, '2030-06-01 00:00:00');
        $this->serviceSale($renewable, 'W6-RUN-PENDING', 0, 1, '2030-06-01 00:00:00');

        $rows = $this->plugin->getRunningRecurringServiceSales('2030-01-01 12:00:00');

        $this->assertSame(['W6-RUN-A', 'W6-RUN-ON-THE-DAY'], $this->sortedReferences($rows, 'W6-RUN'), 'date_end >= now, enabled, completed');
    }

    public function testSuspendingASaleChangesOnlyItsRecurringState(): void
    {
        $renewable = $this->service('W6 renewable', 1);
        $one = $this->serviceSale($renewable, 'W6-S1', BuyCoursesPlugin::SERVICE_STATUS_COMPLETED, 1, '2030-01-01 00:00:00');
        $two = $this->serviceSale($renewable, 'W6-S2', BuyCoursesPlugin::SERVICE_STATUS_COMPLETED, 1, '2030-01-01 00:00:00');

        $this->assertTrue($this->plugin->setServiceSaleRecurringPayment($one, 2));

        $this->assertSame([2, 1], [
            (int) $this->conn->fetchOne('SELECT recurring_payment FROM plugin_buycourses_service_sale WHERE id = ?', [$one]),
            (int) $this->conn->fetchOne('SELECT recurring_payment FROM plugin_buycourses_service_sale WHERE id = ?', [$two]),
        ]);
    }

    public function testReleasingAnIpnEventLetsItBeRecordedAgainAndKeepsTheOthers(): void
    {
        $this->assertTrue($this->plugin->recordRecurringIpnEvent('txn:W6a', 'I-1', 'T1', 'x', 'completed', '{}', '2030-01-01 00:00:00'));
        $this->assertTrue($this->plugin->recordRecurringIpnEvent('txn:W6b', 'I-1', 'T2', 'x', 'completed', '{}', '2030-01-01 00:00:00'));

        $this->assertTrue($this->plugin->releaseRecurringIpnEvent('txn:W6a'));

        $this->assertSame(0, (int) $this->conn->fetchOne("SELECT COUNT(*) FROM plugin_buycourses_recurring_ipn_log WHERE event_key = 'txn:W6a'"));
        $this->assertSame(1, (int) $this->conn->fetchOne("SELECT COUNT(*) FROM plugin_buycourses_recurring_ipn_log WHERE event_key = 'txn:W6b'"));
        $this->assertTrue($this->plugin->recordRecurringIpnEvent('txn:W6a', 'I-1', 'T1', 'x', 'completed', '{}', '2030-01-01 00:00:00'));
    }

    private function reportFixtures(): void
    {
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_coupon_rel_sale');
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_sale');
        $this->conn->insert('plugin_buycourses_coupon', [
            'code' => 'W6COUPON', 'discount_type' => 1, 'discount_amount' => 5, 'valid_start' => '2029-01-01 00:00:00',
            'valid_end' => '2031-01-01 00:00:00', 'delivered' => 0, 'active' => 1,
        ]);
        $couponId = (int) $this->conn->lastInsertId();
        $sales = [
            ['W6-R1', '2030-02-01 10:00:00', 1, 'Alpha course'],
            ['W6-R2', '2030-03-01 10:00:00', 2, 'Beta course'],
            ['W6-R3', '2030-04-01 10:00:00', 1, 'Gamma course'],
            ['W6-R4', '2030-05-01 10:00:00', 3, "O'Brien \"100%\" course"],
        ];
        foreach ($sales as $i => [$reference, $date, $status, $name]) {
            $this->conn->insert('plugin_buycourses_sale', [
                'currency_id' => 1, 'reference' => $reference, 'date' => $date, 'user_id' => 1, 'product_type' => 1,
                'product_name' => $name, 'product_id' => 1, 'price' => 10 + $i, 'status' => $status, 'payment_type' => 1,
            ]);
            if (1 === $i) {
                $this->conn->insert('plugin_buycourses_coupon_rel_sale', ['coupon_id' => $couponId, 'sale_id' => (int) $this->conn->lastInsertId()]);
            }
        }
    }

    /**
     * @return string[]
     */
    private function reportReferences(string $status, string $search, string $from = '2030-01-01 00:00:00', string $to = '2030-12-31 23:59:59'): array
    {
        $references = array_column($this->plugin->getSalesReportRows('course_session', $from, $to, $status, $search), 'reference');
        sort($references);

        return $references;
    }

    public function testSalesReportFiltersByDateRangeStatusAndSearchAndJoinsBuyerAndCoupon(): void
    {
        $this->reportFixtures();

        $this->assertSame(['W6-R1', 'W6-R2', 'W6-R3', 'W6-R4'], $this->reportReferences('all', ''));
        $this->assertSame(['W6-R2'], $this->reportReferences('all', '', '2030-03-01 10:00:00', '2030-03-01 10:00:00'), 'BETWEEN includes both ends');
        $this->assertSame(['W6-R1', 'W6-R3'], $this->reportReferences('1', ''), 'status filter');
        $this->assertSame(['W6-R2'], $this->reportReferences('all', 'Beta'), 'product name');
        $this->assertSame(['W6-R1'], $this->reportReferences('all', 'lpha'), 'the text is looked for anywhere in the column');
        $this->assertSame(['W6-R2'], $this->reportReferences('all', 'W6COUPON'), 'coupon code');
        $this->assertSame(['W6-R1', 'W6-R2', 'W6-R3', 'W6-R4'], $this->reportReferences('all', 'admin'), 'buyer username');
        $this->assertSame([], $this->reportReferences('2', 'Alpha'), 'filters are ANDed');

        $row = $this->plugin->getSalesReportRows('course_session', '2030-03-01 00:00:00', '2030-03-31 00:00:00', 'all', '')[0];
        $this->assertSame('W6COUPON', $row['coupon_code']);
        $this->assertNull($row['gateway_subscription_id']);
        $this->assertSame(['id', 'reference', 'order_date', 'status', 'price', 'tax_amount', 'discount_amount', 'payment_type', 'product_type',
            'product_name', 'iso_code', 'firstname', 'lastname', 'username', 'email', 'coupon_code', 'gateway_subscription_id'], array_keys($row));
    }

    public function testSalesReportTreatsQuotesInTheSearchAsTextNotAsSql(): void
    {
        $this->reportFixtures();

        $this->assertSame(['W6-R4'], $this->reportReferences('all', "O'Brien \"100%"), 'quotes are part of the text searched');
        $this->assertSame([], $this->reportReferences('all', "x' OR '1'='1"));
        $this->assertSame(['W6-R1', 'W6-R3'], $this->reportReferences("1' OR '1'='1", ''), 'the status is cast to an integer, as before');
    }

    public function testSalesReportReadsServiceAndSubscriptionSalesFromTheirOwnTables(): void
    {
        $service = $this->service('W6 service', 1, 5);
        $saleId = $this->serviceSale($service, 'W6-SVC', 1, 1, '2030-09-01 00:00:00');
        $this->conn->update('plugin_buycourses_service_sale', ['buy_date' => '2030-05-05 05:05:05', 'gateway_subscription_id' => 'sub_W6'], ['id' => $saleId]);
        $this->conn->insert('plugin_buycourses_subscription_rel_sale', [
            'currency_id' => 1, 'reference' => 'W6-SUB', 'date' => '2030-06-06 06:06:06', 'user_id' => 1, 'product_type' => 1,
            'product_name' => 'W6 subscription', 'product_id' => 1, 'price' => 7, 'status' => 1, 'payment_type' => 1,
            'price_without_discount' => 7, 'discount_amount' => 0, 'subscription_end' => '2031-06-06 00:00:00',
        ]);

        $rows = $this->plugin->getSalesReportRows('service', '2030-05-01 00:00:00', '2030-05-31 00:00:00', 'all', 'sub_W6');
        $this->assertSame(['W6-SVC'], array_column($rows, 'reference'), 'the service search also covers the gateway subscription id');
        $this->assertSame(['W6 service', '5', '2030-05-05 05:05:05', 'sub_W6'], [
            $rows[0]['product_name'], (string) $rows[0]['product_type'], $rows[0]['order_date'], $rows[0]['gateway_subscription_id'],
        ]);
        $this->assertSame([], $this->plugin->getSalesReportRows('service', '2030-06-01 00:00:00', '2030-06-30 00:00:00', 'all', ''), 'the service date is buy_date');

        $rows = $this->plugin->getSalesReportRows('subscription', '2030-06-01 00:00:00', '2030-06-30 00:00:00', 'all', 'W6 subscription');
        $this->assertSame(['W6-SUB'], array_column($rows, 'reference'));
        $this->assertNull($rows[0]['gateway_subscription_id']);
    }

    public function testPluginTableEmptinessFollowsTheRows(): void
    {
        $method = new ReflectionMethod(BuyCoursesPlugin::class, 'isPluginTableEmpty');
        $method->setAccessible(true);
        $this->conn->executeStatement('DELETE FROM plugin_buycourses_stripe_account');

        $this->assertTrue($method->invoke($this->plugin, 'plugin_buycourses_stripe_account'));

        $this->conn->insert('plugin_buycourses_stripe_account', ['account_id' => '', 'secret_key' => '', 'endpoint_secret' => '']);

        $this->assertFalse($method->invoke($this->plugin, 'plugin_buycourses_stripe_account'));
    }
}
