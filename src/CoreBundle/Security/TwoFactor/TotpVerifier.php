<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\TwoFactor;

use Exception;
use OTPHP\TOTP;
use Psr\Clock\ClockInterface;
use ValueError;

final class TotpVerifier
{
    public function __construct(
        private readonly ClockInterface $clock,
    ) {}

    /**
     * Verify against the current time step. Replay prevention is a separate stateful operation.
     */
    public function verifyAgainstSecret(?string $secret, mixed $code): bool
    {
        if (null === $secret || '' === $secret || (!\is_string($code) && !\is_int($code))) {
            return false;
        }

        $code = (string) $code;
        if (1 !== preg_match('/^[0-9]{6}$/D', $code)) {
            return false;
        }

        try {
            return TOTP::create($secret, clock: $this->clock)->verify($code);
        } catch (Exception|ValueError) {
            // Invalid stored secrets must fail authentication without disclosing their contents.
            return false;
        }
    }

    /**
     * Return the accepted UTC time step, for atomic replay prevention.
     */
    public function matchingStep(?string $secret, string $code): ?int
    {
        if ('' === (string) $secret || 1 !== preg_match('/^[0-9]{6}$/D', $code)) {
            return null;
        }

        try {
            $totp = TOTP::create($secret, clock: $this->clock);
            $period = $totp->getPeriod();
            $current = intdiv($this->clock->now()->getTimestamp(), $period) * $period;
            foreach ([$current, $current - $period, $current + $period] as $step) {
                if (hash_equals($totp->at($step), $code)) {
                    return $step;
                }
            }
        } catch (Exception|ValueError) {
            return null;
        }

        return null;
    }
}
