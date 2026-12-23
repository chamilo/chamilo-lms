<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Chamilo\CoreBundle\Tool\Assignment;
use Doctrine\DBAL\Schema\Schema;

final class Version20261222190000 extends AbstractMigrationChamilo
{
    private const array RESOURCE_TYPES = [
        'student_publications' => 'assignments',
        'student_publications_assignments' => 'assignments_settings',
        'student_publications_comments' => 'assignments_comments',
        'student_publications_corrections' => 'assignments_corrections',
    ];

    private const array SETTINGS = [
        'student_publication_to_take_in_gradebook' => 'assignment_to_take_in_gradebook',
        'block_student_publication_edition' => 'block_assignment_edition',
        'block_student_publication_add_documents' => 'block_assignment_add_documents',
        'block_student_publication_score_edition' => 'block_assignment_score_edition',
        'allow_only_one_student_publication_per_user' => 'allow_only_one_assignment_per_user',
        'allow_my_student_publication_page' => 'allow_my_assignment_page',
    ];

    /**
     * Columns that store the name of a course tool or the type of a learning path item.
     */
    private const array TOOL_COLUMNS = [
        'tool' => 'title',
        'c_tool' => 'title',
        'c_lp_item' => 'item_type',
        'track_e_access' => 'access_tool',
        'track_e_lastaccess' => 'access_tool',
        'track_e_access_complete' => 'tool',
    ];

    /**
     * Settings whose value lists tools.
     */
    private const array TOOL_LIST_SETTINGS = ['active_tools_on_create', 'agenda_colors'];

    public function getDescription(): string
    {
        return 'Rename the stored names of the assignments tool, its resource types and its settings from student publication to assignment.';
    }

    public function up(Schema $schema): void
    {
        $this->rename($schema, 'student_publication', 'assignment', self::RESOURCE_TYPES, self::SETTINGS);
    }

    public function postUp(Schema $schema): void
    {
        Assignment::useLegacyNames(false);
    }

    public function down(Schema $schema): void
    {
        $this->rename(
            $schema,
            'assignment',
            'student_publication',
            array_flip(self::RESOURCE_TYPES),
            array_flip(self::SETTINGS)
        );
    }

    public function postDown(Schema $schema): void
    {
        Assignment::useLegacyNames(true);
    }

    /**
     * @param array<string, string> $resourceTypes
     * @param array<string, string> $settings
     */
    private function rename(Schema $schema, string $from, string $to, array $resourceTypes, array $settings): void
    {
        $this->mergeDuplicatedTool($from, $to, $resourceTypes);

        foreach ($resourceTypes as $old => $new) {
            $this->addSql('UPDATE resource_type SET title = :new WHERE title = :old', ['new' => $new, 'old' => $old]);
        }

        foreach (self::TOOL_COLUMNS as $table => $column) {
            if ($schema->hasTable($table)) {
                $this->addSql(\sprintf('UPDATE %1$s SET %2$s = :new WHERE %2$s = :old', $table, $column), ['new' => $to, 'old' => $from]);
            }
        }

        foreach ($settings as $old => $new) {
            // The settings upsert may already have added the new name with its default value: the value chosen by
            // the administrator replaces it.
            $this->addSql(
                'DELETE new_setting FROM settings new_setting
                INNER JOIN settings old_setting
                    ON old_setting.access_url <=> new_setting.access_url
                    AND old_setting.subkey <=> new_setting.subkey
                    AND old_setting.variable = :old
                WHERE new_setting.variable = :new',
                ['new' => $new, 'old' => $old]
            );
            $this->addSql(
                'UPDATE settings SET title = IF(title = :old, :new, title), variable = :new WHERE variable = :old',
                ['new' => $new, 'old' => $old]
            );
            if ($schema->hasTable('settings_options')) {
                $this->addSql('UPDATE settings_options SET variable = :new WHERE variable = :old', ['new' => $new, 'old' => $old]);
            }
        }

        $this->renameInToolLists('settings', 'selected_value', $from, $to);
        if ($schema->hasTable('settings_value_template')) {
            $this->renameInToolLists('settings_value_template', 'json_example', $from, $to);
        }
    }

    /**
     * Nothing should have created the tool with both names. If it happened, everything is kept in the older one.
     *
     * @param array<string, string> $resourceTypes
     */
    private function mergeDuplicatedTool(string $from, string $to, array $resourceTypes): void
    {
        $toolId = $this->connection->fetchOne('SELECT id FROM tool WHERE title = ?', [$from]);
        $duplicatedToolId = $this->connection->fetchOne('SELECT id FROM tool WHERE title = ?', [$to]);
        if (false === $toolId || false === $duplicatedToolId) {
            return;
        }

        foreach ($resourceTypes as $old => $new) {
            $typeId = $this->connection->fetchOne('SELECT id FROM resource_type WHERE title = ? AND tool_id = ?', [$old, $toolId]);
            $duplicatedTypeId = $this->connection->fetchOne('SELECT id FROM resource_type WHERE title = ? AND tool_id = ?', [$new, $duplicatedToolId]);
            if (false === $typeId || false === $duplicatedTypeId) {
                continue;
            }

            $params = ['type' => $typeId, 'duplicated' => $duplicatedTypeId];
            $this->addSql('UPDATE resource_node SET resource_type_id = :type WHERE resource_type_id = :duplicated', $params);
            $this->addSql('UPDATE resource_link SET resource_type_group = :type WHERE resource_type_group = :duplicated', $params);
            $this->addSql('DELETE FROM resource_type WHERE id = ?', [$duplicatedTypeId]);
        }

        $params = ['tool' => $toolId, 'duplicated' => $duplicatedToolId];
        $this->addSql('UPDATE resource_type SET tool_id = :tool WHERE tool_id = :duplicated', $params);
        $this->addSql('UPDATE c_tool SET tool_id = :tool WHERE tool_id = :duplicated', $params);
        $this->addSql('UPDATE tool_resource_right SET tool_id = :tool WHERE tool_id = :duplicated', $params);
        $this->addSql('DELETE FROM tool WHERE id = ?', [$duplicatedToolId]);
    }

    private function renameInToolLists(string $table, string $column, string $from, string $to): void
    {
        foreach (self::TOOL_LIST_SETTINGS as $variable) {
            $rows = $this->connection->fetchAllKeyValue(
                \sprintf('SELECT id, %s FROM %s WHERE variable = ?', $column, $table),
                [$variable]
            );
            foreach ($rows as $id => $value) {
                $newValue = preg_replace('/(?<![\w-])'.$from.'(?![\w-])/', $to, (string) $value);
                if ($newValue !== (string) $value) {
                    $this->addSql(\sprintf('UPDATE %s SET %s = ? WHERE id = ?', $table, $column), [$newValue, $id]);
                }
            }
        }
    }
}
