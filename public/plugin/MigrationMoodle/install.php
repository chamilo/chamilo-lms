<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\ExtraField;

$plugin = MigrationMoodlePlugin::create();

try {
    createMoodlePasswordExtraField();
    createPluginTables();
} catch (Exception $exception) {
    $message = sprintf(
        $plugin->get_lang('InstallError'),
        $exception->getMessage()
    );

    echo Display::return_message($message, 'error');
}

function createMoodlePasswordExtraField(): void
{
    $em = Database::getManager();

    $extraField = $em
        ->getRepository(ExtraField::class)
        ->findOneBy([
            'variable' => 'moodle_password',
            'extraFieldType' => ExtraField::USER_FIELD_TYPE,
        ]);

    if ($extraField) {
        return;
    }

    $plugin = MigrationMoodlePlugin::create();

    UserManager::create_extra_field(
        'moodle_password',
        ExtraField::FIELD_TYPE_TEXT,
        $plugin->get_lang('MoodlePassword'),
        ''
    );
}

/**
 * Create database tables for this plugin.
 */
function createPluginTables(): void
{
    MigrationMoodlePlugin::create()->installInternalTables();
}
