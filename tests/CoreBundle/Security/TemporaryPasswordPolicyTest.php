<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\TemporaryPasswordPolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class TemporaryPasswordPolicyTest extends TestCase
{
    #[DataProvider('policies')]
    public function testIssuance(string $force, string $hours, bool $expectedMark, ?int $expectedHours): void
    {
        $now = new DateTimeImmutable('2026-12-03T12:00:00+00:00');
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn($now);
        $settings = $this->createStub(SettingsManager::class);
        $settings->method('getSetting')->willReturnMap([
            ['security.force_password_change_after_admin_reset', true, $force],
            ['security.temporary_password_ttl_hours', true, $hours],
        ]);
        $policy = new TemporaryPasswordPolicy($settings, $clock);
        $user = new User();
        $user->markTemporaryPassword(DateTime::createFromImmutable($now->modify('-1 hour')));
        $policy->issue($user);
        self::assertSame($expectedMark, $user->mustChangePassword());
        self::assertSame(null === $expectedHours ? null : $now->getTimestamp() + $expectedHours * 3600, $user->getPasswordTemporaryExpiresAt()?->getTimestamp());
        self::assertFalse($policy->isExpired($user));
    }

    public static function policies(): iterable
    {
        yield 'disabled' => ['false', '0', false, null];

        yield 'force only' => ['true', '0', true, null];

        yield 'expiry only' => ['false', '24', true, 24];

        yield 'force and expiry' => ['true', '168', true, 168];

        yield 'negative' => ['false', '-1', false, null];

        yield 'maximum' => ['true', '999999', true, TemporaryPasswordPolicy::MAX_TTL_HOURS];
    }

    public function testExpiryBoundaryAndClear(): void
    {
        $now = new DateTimeImmutable('2026-12-03T12:00:00+00:00');
        $user = new User();
        self::assertFalse($user->mustChangePassword());
        $user->markTemporaryPassword(DateTime::createFromImmutable($now));
        self::assertFalse(TemporaryPasswordPolicy::expiredAt($user, $now->modify('-1 second')));
        self::assertTrue(TemporaryPasswordPolicy::expiredAt($user, $now));
        self::assertTrue(TemporaryPasswordPolicy::expiredAt($user, $now->modify('+1 second')));
        $user->clearTemporaryPassword();
        self::assertFalse($user->mustChangePassword());
        self::assertNull($user->getPasswordTemporaryExpiresAt());
        self::assertFalse(TemporaryPasswordPolicy::expiredAt($user, $now));
    }
}
