<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\Tests\ChamiloTestTrait;
use Chamilo\Tests\CoreBundle\Legacy\BuyCoursesCharacterizationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use ReflectionMethod;

/**
 * The hosting limit of a course comes from the JSON context of its active BuyCourses subscription, whose sale is
 * completed and not expired.
 */
final class CourseHelperHostingLimitsTest extends BuyCoursesCharacterizationTestCase
{
    use ChamiloTestTrait;

    private function sale(string $end, int $status = 1): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO plugin_buycourses_service_sale (service_id, reference, currency_id, price, node_type, node_id, buyer_id, buy_date, date_end, status, payment_type) VALUES (1, 'hl', 1, 1, 1, 1, 1, '2020-01-01 00:00:00', ?, ?, 1)",
            [$end, $status]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function subscription(int $sale, int $course, ?string $context, string $status = 'active'): void
    {
        $this->conn()->executeStatement(
            "INSERT INTO plugin_buycourses_subscription_course (service_sale_id, service_id, course_id, user_id, status, context_json, created_at) VALUES (?, 1, ?, 1, ?, ?, '2020-01-01 00:00:00')",
            [$sale, $course, $status, $context]
        );
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function limits(array $courseIds): array
    {
        $helper = self::getContainer()->get(CourseHelper::class);

        return (new ReflectionMethod($helper, 'getBuyCoursesHostingLimitsByCourseIds'))->invoke($helper, $courseIds);
    }

    public function testLimitsComeFromTheJsonContextOfActiveSubscriptionsOfRunningSales(): void
    {
        self::bootKernel();
        $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $future = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+10 days')->format('Y-m-d H:i:s');
        $past = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d H:i:s');

        $this->subscription($this->sale($future), 991101, '{"hosting_limit":25,"other":{"a":1}}');
        $this->subscription($this->sale($future), 991102, '{"hosting_limit":"40"}');
        $this->subscription($this->sale($future), 991103, '{"no_limit":true}');
        $this->subscription($this->sale($future), 991104, null);
        $this->subscription($this->sale($future), 991105, 'not json');
        $this->subscription($this->sale($past), 991106, '{"hosting_limit":7}');            // expired sale
        $this->subscription($this->sale($future, 0), 991107, '{"hosting_limit":7}');        // sale not completed
        $this->subscription($this->sale($future), 991108, '{"hosting_limit":7}', 'deleted'); // subscription not active
        $this->subscription($this->sale($future), 991109, '{"hosting_limit":0}');
        $this->subscription($this->sale($future), 991110, '{"hosting_limit":[5]}');

        $limits = $this->limits([991101, 991102, 991103, 991104, 991105, 991106, 991107, 991108, 991109, 991110, 991199]);

        ksort($limits);
        $this->assertSame([991101 => 25, 991102 => 40], $limits);
        $this->assertSame([], $this->limits([]));
        $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }
}
