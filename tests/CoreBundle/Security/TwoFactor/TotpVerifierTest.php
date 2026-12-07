<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\TwoFactor;

use Chamilo\CoreBundle\Security\TwoFactor\TotpVerifier;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class TotpVerifierTest extends TestCase
{
    // RFC 6238 SHA-1 test secret, encoded in Base32.
    private const string SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testOnlyTheCurrentTimeStepIsAccepted(): void
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@59'));
        $verifier = new TotpVerifier($clock);
        // Six-digit variants of the RFC 6238 vectors at 59 and 1111111109 seconds.
        self::assertTrue($verifier->verifyAgainstSecret(self::SECRET, '287082'));
        self::assertTrue($verifier->verifyAgainstSecret(self::SECRET, 287082));
        self::assertFalse($verifier->verifyAgainstSecret(self::SECRET, '287083'));
        self::assertFalse($verifier->verifyAgainstSecret(self::SECRET, '081804'));

        $nextClock = $this->createMock(ClockInterface::class);
        $nextClock->method('now')->willReturn(new DateTimeImmutable('@60'));
        self::assertFalse((new TotpVerifier($nextClock))->verifyAgainstSecret(self::SECRET, '287082'));
    }

    public function testMatchingStepReturnsTheAcceptedPeriodForReplayProtection(): void
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@60'));
        $verifier = new TotpVerifier($clock);
        self::assertSame(30, $verifier->matchingStep(self::SECRET, '287082'));
        self::assertNull($verifier->matchingStep(self::SECRET, '123'));
    }

    public function testLeadingZeroCodeRemainsValid(): void
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@1111111109'));
        $verifier = new TotpVerifier($clock);
        self::assertTrue($verifier->verifyAgainstSecret(self::SECRET, '081804'));
        self::assertFalse($verifier->verifyAgainstSecret(self::SECRET, 81804));
    }

    public function testMalformedInputFailsClosed(): void
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@59'));
        $verifier = new TotpVerifier($clock);
        foreach ([null, '', '28708', '2870820', '28708a', ' 287082', ['287082'], true, 287082.0] as $code) {
            self::assertFalse($verifier->verifyAgainstSecret(self::SECRET, $code));
        }
        foreach ([null, '', 'not-a-valid-base32-secret!'] as $secret) {
            self::assertFalse($verifier->verifyAgainstSecret($secret, '287082'));
        }
    }
}
