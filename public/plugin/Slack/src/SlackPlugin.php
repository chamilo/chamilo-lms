<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

use Chamilo\PluginBundle\Slack\SlackClient;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends course notifications to Slack, through an incoming webhook or a bot token.
 *
 * Course-wide events (announcements, assignments, forum posts, deadline reminders) go to one channel.
 * Personal events (grades, unfinished-course reminders) go to the learner as a direct message, which
 * needs the bot token. Nothing in here depends on a paid Slack plan.
 */
class SlackPlugin extends Plugin
{
    public const SETTING_WEBHOOK_URL = 'webhook_url';
    public const SETTING_BOT_TOKEN = 'bot_token';
    public const SETTING_CHANNEL = 'channel';
    public const SETTING_NOTIFY_ANNOUNCEMENTS = 'notify_announcements';
    public const SETTING_NOTIFY_ASSIGNMENTS = 'notify_assignments';
    public const SETTING_NOTIFY_FORUM_POSTS = 'notify_forum_posts';
    public const SETTING_NOTIFY_GRADES = 'notify_grades';
    public const SETTING_REMIND_DEADLINES = 'remind_deadlines';
    public const SETTING_DEADLINE_DAYS = 'deadline_days';
    public const SETTING_REMIND_UNFINISHED_COURSES = 'remind_unfinished_courses';
    public const SETTING_INACTIVITY_DAYS = 'inactivity_days';
    // Only settable from config/plugin.yaml, never from the form: Slack's Web API base URL (e.g. for
    // GovSlack) and whether endpoints outside Slack's own hosts are accepted (local testing only).
    public const SETTING_API_BASE_URL = 'api_base_url';
    public const SETTING_ALLOW_CUSTOM_ENDPOINTS = 'allow_custom_endpoints';

    /**
     * Course setting (c_course_setting) holding the channel of one course. See SlackCourseSettings.
     */
    public const COURSE_SETTING_CHANNEL = 'slack_channel';

    public const DEFAULT_DEADLINE_DAYS = 2;
    public const DEFAULT_INACTIVITY_DAYS = 7;

    protected function __construct()
    {
        parent::__construct(
            '1.0',
            'BeezNest',
            [
                self::SETTING_WEBHOOK_URL => ['type' => 'text', 'confidential' => true],
                self::SETTING_BOT_TOKEN => ['type' => 'text', 'confidential' => true],
                self::SETTING_CHANNEL => 'text',
                self::SETTING_NOTIFY_ANNOUNCEMENTS => 'boolean',
                self::SETTING_NOTIFY_ASSIGNMENTS => 'boolean',
                self::SETTING_NOTIFY_FORUM_POSTS => 'boolean',
                self::SETTING_NOTIFY_GRADES => 'boolean',
                self::SETTING_REMIND_DEADLINES => 'boolean',
                self::SETTING_DEADLINE_DAYS => 'text',
                self::SETTING_REMIND_UNFINISHED_COURSES => 'boolean',
                self::SETTING_INACTIVITY_DAYS => 'text',
            ]
        );
    }

    public static function create(): self
    {
        static $result = null;

        return $result ?: $result = new self();
    }

    public function getWebhookUrl(): string
    {
        return trim((string) $this->get(self::SETTING_WEBHOOK_URL));
    }

    public function getBotToken(): string
    {
        return trim((string) $this->get(self::SETTING_BOT_TOKEN));
    }

    public function getChannel(): string
    {
        return trim((string) $this->get(self::SETTING_CHANNEL));
    }

    public function getApiBaseUrl(): string
    {
        $url = trim((string) $this->get(self::SETTING_API_BASE_URL));

        return '' === $url ? 'https://slack.com/api' : rtrim($url, '/');
    }

    public function allowsCustomEndpoints(): bool
    {
        return $this->isTrue(self::SETTING_ALLOW_CUSTOM_ENDPOINTS);
    }

    /**
     * Whether course-wide messages can be delivered: a webhook, or a bot token with a channel.
     * $courseChannel is the channel set on the course, which takes the place of the platform one.
     */
    public function canPostToChannel(string $courseChannel = ''): bool
    {
        $channel = '' !== $courseChannel ? $courseChannel : $this->getChannel();

        return '' !== $this->getWebhookUrl() || ('' !== $this->getBotToken() && '' !== $channel);
    }

    /**
     * Whether some course could receive course-wide messages: with a bot token, a course may bring
     * its own channel even when the platform has none.
     */
    public function canPostToAnyChannel(): bool
    {
        return '' !== $this->getWebhookUrl() || '' !== $this->getBotToken();
    }

    /**
     * Whether direct messages can be delivered. Webhooks cannot send them.
     */
    public function canSendDirectMessages(): bool
    {
        return '' !== $this->getBotToken();
    }

    public function isTrue(string $setting): bool
    {
        $value = $this->get($setting);

        return true === $value || 'true' === $value || '1' === $value || 1 === $value;
    }

    /**
     * A positive number of days from a text setting, or the default.
     */
    public function getDays(string $setting, int $default): int
    {
        $value = filter_var($this->get($setting), \FILTER_VALIDATE_INT);

        return false === $value || $value < 1 || $value > 365 ? $default : $value;
    }

    public function getSettingsForm(): FormValidator
    {
        $form = parent::getSettingsForm();
        // get_info() builds this form for the admin menu and the plugin list as well.
        // Only the configure page renders and validates it, and only that page has the legacy session.
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        if ('configure_plugin.php' !== $script && !str_contains($uri, 'configure_plugin.php')) {
            return $form;
        }

        // The shared plugin form does not call protect(), so validate() would accept a cross-site POST.
        $form->protect();

        // The webhook URL and the bot token are secrets. Show an empty password field and keep
        // the stored value when the administrator leaves it blank.
        foreach ([self::SETTING_WEBHOOK_URL, self::SETTING_BOT_TOKEN] as $name) {
            $current = trim((string) $this->get($name));
            $form->setDefaults([$name => '']);
            $element = $form->getElement($name);
            $element->setValue('');
            $element->setAttribute('type', 'password');
            $element->setAttribute('autocomplete', 'new-password');
            $element->setAttribute('value', '');
            if ('' !== $current) {
                $element->setAttribute('placeholder', $this->get_lang('SecretKept'));
                $form->applyFilter($name, static function (mixed $value) use ($current): string {
                    $value = trim((string) $value);

                    return '' === $value ? $current : $value;
                });
            }
        }

        return $form;
    }

    public function createClient(HttpClientInterface $httpClient, LoggerInterface $logger): SlackClient
    {
        return new SlackClient(
            $httpClient,
            $logger,
            $this->getWebhookUrl(),
            $this->getBotToken(),
            $this->getChannel(),
            $this->getApiBaseUrl(),
            $this->allowsCustomEndpoints(),
        );
    }

    /**
     * The platform's long date format in the platform time zone, with a plain UTC fallback.
     */
    public function formatDate(DateTimeInterface|string $date): string
    {
        // The legacy helper takes a string, or a DateTime but not a DateTimeImmutable: give it UTC text.
        $date = is_string($date) ? new DateTimeImmutable($date, new DateTimeZone('UTC')) : DateTimeImmutable::createFromInterface($date);
        $date = $date->setTimezone(new DateTimeZone('UTC'));

        $formatted = trim((string) api_convert_and_format_date($date->format('Y-m-d H:i:s'), DATE_TIME_FORMAT_LONG));
        if ('' !== $formatted) {
            return $formatted;
        }

        return $date->format('Y-m-d H:i').' UTC';
    }

    public function install(): void {}

    public function uninstall(): void {}
}
