<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\SessionSubscription;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Settings\SettingsManager;

final class SubscriptionRequestSettings
{
    public function __construct(
        private readonly SettingsManager $settingsManager
    ) {}

    public function isEnabled(): bool
    {
        return 'true' === $this->get('session_subscription_requests_enabled');
    }

    /**
     * Whether learners must request this session instead of subscribing themselves.
     */
    public function requiresRequest(Session $session): bool
    {
        return $this->isEnabled() && Session::SUBSCRIPTION_REQUEST_OFF !== $session->getSubscriptionRequestMode();
    }

    public function blocksLearnersWithoutBoss(): bool
    {
        return 'block' === $this->get('session_subscription_request_without_boss');
    }

    public function maxSessions(): int
    {
        return max(0, (int) $this->get('session_subscription_request_max_sessions'));
    }

    public function maxHours(): int
    {
        return max(0, (int) $this->get('session_subscription_request_max_hours'));
    }

    public function maxCost(): float
    {
        return max(0.0, (float) $this->get('session_subscription_request_max_cost'));
    }

    /**
     * @return array{int, int} month and day on which the yearly limits start again
     */
    public function yearStart(): array
    {
        if (1 === preg_match('/^(\d{1,2})-(\d{1,2})$/', trim($this->get('session_subscription_request_year_start')), $parts)
            && checkdate((int) $parts[1], (int) $parts[2], 2001)
        ) {
            return [(int) $parts[1], (int) $parts[2]];
        }

        return [1, 1];
    }

    public function requiresInduction(): bool
    {
        return 'true' === $this->get('session_subscription_request_require_induction');
    }

    public function linkDays(): int
    {
        $days = (int) $this->get('session_subscription_request_link_days');

        return $days > 0 ? $days : 14;
    }

    /**
     * Text a learner accepts when requesting the session, empty when there is nothing to accept.
     */
    public function termsFor(Session $session): string
    {
        $terms = trim((string) $session->getSubscriptionTerms());

        return '' !== $terms ? $terms : trim($this->get('session_subscription_request_terms'));
    }

    private function get(string $variable): string
    {
        return (string) $this->settingsManager->getSetting('workflows.'.$variable, true);
    }
}
