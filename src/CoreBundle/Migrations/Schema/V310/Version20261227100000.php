<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Removes the session extra fields "image", replaced by the picture of the session, and "session_career",
 * which nothing reads, and explains what "collapsed" does.
 */
final class Version20261227100000 extends AbstractMigrationChamilo
{
    private const int SESSION_ITEM_TYPE = 3;

    private const array REMOVED_FIELDS = ['image', 'session_career'];

    private const array FIELD_TABLES = [
        'extra_field_values',
        'extra_field_options',
        'extra_field_rel_tag',
        'extra_field_saved_search',
        'extra_field_option_rel_field_option',
        'tag',
    ];

    public function getDescription(): string
    {
        return 'Remove the session extra fields "image" and "session_career" and describe "collapsed".';
    }

    public function up(Schema $schema): void
    {
        // A session without a picture of its own keeps the one of the "image" field.
        $this->addSql(
            "UPDATE session s
            INNER JOIN extra_field_values v ON v.item_id = s.id
            INNER JOIN extra_field f ON f.id = v.field_id
            SET s.image_id = v.asset_id
            WHERE f.item_type = ? AND f.variable = 'image' AND s.image_id IS NULL AND v.asset_id IS NOT NULL",
            [self::SESSION_ITEM_TYPE]
        );

        foreach (self::REMOVED_FIELDS as $variable) {
            $field = 'SELECT id FROM extra_field WHERE item_type = ? AND variable = ?';
            foreach (self::FIELD_TABLES as $table) {
                $this->addSql(
                    'DELETE FROM '.$table.' WHERE field_id IN ('.$field.')',
                    [self::SESSION_ITEM_TYPE, $variable]
                );
            }
            $this->addSql(
                'DELETE FROM extra_field WHERE item_type = ? AND variable = ?',
                [self::SESSION_ITEM_TYPE, $variable]
            );
        }

        // Never overwrite a text an administrator has written.
        $this->addSql(
            "UPDATE extra_field SET helper_text = ?
            WHERE item_type = ? AND variable = 'collapsed' AND (helper_text IS NULL OR helper_text = '')",
            ['Show this session folded by default in the classic course list.', self::SESSION_ITEM_TYPE]
        );
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The removed extra fields and their values cannot be restored.');
    }
}
