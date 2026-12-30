<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\SessionSubscription;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The signed link that lets a student boss decide on one request without logging in. It names the
 * request, the boss and the expiry; the workflow only accepts a decision while the request is pending,
 * so the link can be used once.
 */
final class SubscriptionRequestLink
{
    public function __construct(
        private readonly SubscriptionRequestSettings $settings,
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
    ) {}

    public function expiry(): int
    {
        return time() + $this->settings->linkDays() * 86400;
    }

    public function path(int $requestId, int $bossId, int $expires): string
    {
        return '/session-subscription/decide/'.$requestId.'?'.http_build_query([
            'boss' => $bossId,
            'expires' => $expires,
            'signature' => $this->sign($requestId, $bossId, $expires),
        ]);
    }

    public function isValid(int $requestId, int $bossId, int $expires, string $signature): bool
    {
        return $expires >= time() && hash_equals($this->sign($requestId, $bossId, $expires), $signature);
    }

    private function sign(int $requestId, int $bossId, int $expires): string
    {
        return hash_hmac('sha256', 'session_subscription_request|'.$requestId.'|'.$bossId.'|'.$expires, $this->secret);
    }
}
