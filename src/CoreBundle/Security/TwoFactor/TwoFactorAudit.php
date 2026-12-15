<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\TwoFactor;

use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\EventLoggerHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class TwoFactorAudit
{
    public function __construct(
        private readonly EventLoggerHelper $events,
        private readonly AccessUrlHelper $urls,
        #[Autowire(service: 'limiter.two_factor_block_audit')]
        private readonly RateLimiterFactoryInterface $blocks,
        #[Autowire(service: 'limiter.two_factor_exempt_audit')]
        private readonly RateLimiterFactoryInterface $exemptions,
    ) {}

    public function throttled(string $event, int $target, array $details = []): void
    {
        $limiter = 'user_2fa_exempt_used' === $event ? $this->exemptions : $this->blocks;
        if ($limiter->create((string) $target)->consume()->isAccepted()) {
            $this->record($event, $target, null, $details);
        }
    }

    public function record(string $event, int $target, ?int $actor = null, array $details = []): void
    {
        $this->events->addEvent($event, 'user_id', ['target' => $target, 'actor' => $actor ?? $target, 'url' => $this->urls->getCurrent()?->getId()] + $details, null, $target, 0, 0);
    }
}
