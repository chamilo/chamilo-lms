<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\CourseSettings;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\State\CourseSettings\AbstractCourseSettingsPlugin;
use SlackPlugin;

/**
 * The Slack channel one course posts its notifications to, instead of the platform one.
 */
final class SlackCourseSettings extends AbstractCourseSettingsPlugin
{
    protected function pluginName(): string
    {
        return 'Slack';
    }

    public function getIntegrationKey(): string
    {
        return 'slack';
    }

    public function getSection(Course $course, ?Session $session, array $values): ?array
    {
        // A webhook always posts to the channel it was created for: without a bot token the field would do nothing.
        $plugin = $this->pluginHelper->loadLegacyPlugin($this->pluginName());
        if (!$plugin instanceof SlackPlugin || '' === $plugin->getBotToken()) {
            return null;
        }

        return $this->section('slack', 'Slack', 'bell', [
            $this->field(
                SlackPlugin::COURSE_SETTING_CHANNEL,
                'Slack channel',
                'text',
                help: 'Channel ID (e.g. C0123456789) for this course\'s notifications. Leave empty to use the platform channel. Invite the Slack app to the channel first.',
            ),
        ], collapsed: true);
    }

    public function saveValues(Course $course, ?Session $session, array $values): void
    {
        if (isset($values[SlackPlugin::COURSE_SETTING_CHANNEL])) {
            $values[SlackPlugin::COURSE_SETTING_CHANNEL] = trim((string) $values[SlackPlugin::COURSE_SETTING_CHANNEL]);
        }

        parent::saveValues($course, $session, $values);
    }
}
