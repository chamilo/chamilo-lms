<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Coupons are redeemed by their code only, and their usage limit is enforced when the sale is registered.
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

    public function testTheUsageLimitIsEnforcedWhenTheSaleIsRegistered(): void
    {
        $source = (string) file_get_contents(self::SRC.'buy_course_plugin.class.php');

        $this->assertSame(2, substr_count($source, '$this->getCoupon($couponId, $item[\'product_type\'], $item[\'product_id\'], true)'));
        $this->assertStringContainsString('$this->getCouponService($couponId, $serviceId, true)', $source);
        $this->assertStringContainsString("->andWhere('times_applied = 0 OR delivered < times_applied')", $source);
        $this->assertStringContainsString('self::isCouponExhausted($coupon)', $source);
    }

    public function testTheCouponSlotIsClaimedBeforeTheDiscountIsGranted(): void
    {
        $source = (string) file_get_contents(self::SRC.'buy_course_plugin.class.php');

        $this->assertSame(3, substr_count($source, '$coupon = $this->claimCouponForSale($coupon);'));

        foreach (['process.php', 'service_process.php', 'subscription_process.php'] as $page) {
            $script = (string) file_get_contents(self::SRC.$page);
            $this->assertStringContainsString('$plugin->getLastAppliedCouponId()', $script, $page);
            $this->assertStringNotContainsString('updateCouponDelivered(', $script, $page);
        }
    }

    public function testASubscriptionIsSoldAtThePriceOfItsOwnDuration(): void
    {
        $source = (string) file_get_contents(self::SRC.'buy_course_plugin.class.php');

        $this->assertStringContainsString('$item = $this->getDataSubscription($productType, $productId, $duration);', $source);
        $this->assertStringContainsString('->modify(\'+\'.((int) $item[\'duration\']).\' days\')', $source);
    }
}
