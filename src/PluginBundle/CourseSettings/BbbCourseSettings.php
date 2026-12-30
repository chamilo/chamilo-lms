<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\CourseSettings;

use BbbPlugin;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\State\CourseSettings\AbstractCourseSettingsPlugin;

/**
 * The course settings of the BigBlueButton plugin, as the legacy course settings page offered them.
 */
final class BbbCourseSettings extends AbstractCourseSettingsPlugin
{
    private const LABELS = [
        'big_blue_button_record_and_store' => 'Record and store sessions',
        'bbb_enable_conference_in_groups' => 'Allow conference in groups',
        'bbb_force_record_generation' => 'Force record generation at the end of the meeting',
        'big_blue_button_students_start_conference_in_groups' => 'Allow students to start conference in their groups.',
    ];

    protected function pluginName(): string
    {
        return 'Bbb';
    }

    public function getIntegrationKey(): string
    {
        return 'bbb';
    }

    public function getSection(Course $course, ?Session $session, array $values): ?array
    {
        $plugin = $this->legacyPlugin();
        if (null === $plugin) {
            return null;
        }

        // Each field is offered when the plugin's own rule allows it; none when the course settings are locked.
        $fields = [];
        foreach (self::LABELS as $key => $label) {
            if ($plugin->validateCourseSetting($key)) {
                $fields[] = $this->field($key, $label, 'checkbox');
            }
        }

        if ([] === $fields) {
            return null;
        }

        return $this->section('bbb', 'Videoconference', 'camera', $fields, collapsed: true);
    }

    public function getValues(Course $course, ?Session $session): array
    {
        if (!$this->getIntegration($course, $session)['enabled']) {
            return [];
        }

        $plugin = $this->legacyPlugin();
        if (null === $plugin) {
            return [];
        }

        // A course without its own row follows the plugin's global value at runtime: show that value,
        // so that saving the form does not switch such a course to "off".
        $defaults = $plugin->getCourseDefaultFields();
        $values = [];
        foreach ($this->getSection($course, $session, [])['fields'] ?? [] as $field) {
            $key = (string) $field['key'];
            $default = BbbPlugin::isCourseFlagEnabled($plugin->get($defaults[$key] ?? $key));
            $values[$key] = BbbPlugin::isCourseFlagEnabled($this->pluginStore->get($course, $key, $default));
        }

        return $values;
    }

    private function legacyPlugin(): ?BbbPlugin
    {
        $plugin = $this->pluginHelper->loadLegacyPlugin($this->pluginName());

        return $plugin instanceof BbbPlugin ? $plugin : null;
    }
}
