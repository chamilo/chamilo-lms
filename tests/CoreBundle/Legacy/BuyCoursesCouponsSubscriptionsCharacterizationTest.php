<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Coupons are redeemed by their code only.
 */
final class BuyCoursesCouponsSubscriptionsCharacterizationTest extends TestCase
{
    private const SRC = __DIR__.'/../../../public/plugin/BuyCourses/src/';

    public function testTheCouponIdIsNeverTakenFromTheRequest(): void
    {
        foreach (['process.php', 'service_process.php', 'subscription_process.php'] as $page) {
            $source = (string) file_get_contents(self::SRC.$page);
            $this->assertStringNotContainsString('$formValues[\'c\']', $source, $page);
            $this->assertStringContainsString('Session::read($couponSessionKey)', $source, $page);
        }
    }

    public function testASubscriptionIsSoldAtThePriceOfItsOwnDuration(): void
    {
        $source = (string) file_get_contents(self::SRC.'buy_course_plugin.class.php');

        $this->assertStringContainsString('$item = $this->getDataSubscription($productType, $productId, $duration);', $source);
        $this->assertStringContainsString("strtotime('+'.((int) \$item['duration']).' days')", $source);
    }
}
