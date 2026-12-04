<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\StudentSuccess;

use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeZone;

use const FILTER_VALIDATE_INT;

final readonly class LearnerSelfServiceSettings
{
    public function __construct(
        private SettingsManager $settings
    ) {}

    public function resolve(): array
    {
        $get = fn (string $key): mixed => $this->settings->getSetting('ai_helpers.student_success_self_service_'.$key, true);
        $int = static function (mixed $raw, int $default, int $min, int $max): int {
            $value = filter_var($raw, FILTER_VALIDATE_INT);

            return false === $value ? $default : max($min, min($max, $value));
        };
        $period = $get('period');
        $mode = $get('young_learner_mode');
        $timezone = (string) $this->settings->getSetting('platform.timezone_value', true);
        if (!\in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            $timezone = 'UTC';
        }

        return [
            'max' => $int($get('max_requests'), 3, 0, 1000),
            'period' => \in_array($period, ['day', 'week', 'month'], true) ? $period : 'week',
            'cooldown' => $int($get('cooldown_minutes'), 60, 0, 525600),
            'budget' => $int($get('monthly_token_budget'), 0, 0, 999999999),
            'mode' => \in_array($mode, ['auto', 'always', 'never'], true) ? $mode : 'auto',
            'age' => $int($get('young_learner_age'), 16, 1, 18),
            'share' => 'true' === (string) $get('share_with_teachers'),
            'retention' => $int($get('retention_days'), 365, 0, 36500),
            'zone' => new DateTimeZone($timezone),
        ];
    }

    public static function noticeVersion(array $settings): string
    {
        return 'aggregate-1-'.($settings['share'] ? 'shared' : 'private').'-'.$settings['retention'];
    }
}
