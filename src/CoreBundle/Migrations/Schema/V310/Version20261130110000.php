<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * The classes (usergroups) subscribed to a learning path are now links of the path's resource node
 * (resource_link.usergroup_id) instead of rows of c_lp_rel_usergroup (created by V200/Version20190110182615).
 * This copies the rows, skipping the ones already linked, so it can run twice.
 *
 * It only uses SQL, never the ORM or the CLpRelUserGroup class (removed together with this migration's
 * introduction), so it does not depend on the current entity mapping and no other migration is hindered by it:
 * V200/Version20190110182615 creates the table with plain SQL as well. The old table is left untouched.
 */
final class Version20261130110000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Copy the class subscriptions of learning paths (c_lp_rel_usergroup) to resource_link';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('c_lp_rel_usergroup') || !$schema->hasTable('resource_link')) {
            return;
        }

        $this->addSql(self::copySql());
    }

    public function down(Schema $schema): void
    {
        // The copied links cannot be told apart from the ones created afterwards.
    }

    public static function copySql(): string
    {
        return 'INSERT INTO resource_link (
                resource_node_id, c_id, session_id, usergroup_id, visibility, display_order,
                resource_type_group, created_at, updated_at
            )
            SELECT
                c.resource_node_id,
                r.c_id,
                r.session_id,
                r.usergroup_id,
                2,
                0,
                COALESCE(
                    (SELECT MIN(base.resource_type_group) FROM resource_link base WHERE base.resource_node_id = c.resource_node_id),
                    rn.resource_type_id
                ),
                COALESCE(r.created_at, NOW()),
                COALESCE(r.created_at, NOW())
            FROM c_lp_rel_usergroup r
            INNER JOIN c_lp c ON c.iid = r.lp_id
            INNER JOIN resource_node rn ON rn.id = c.resource_node_id
            WHERE r.usergroup_id IS NOT NULL
              AND r.c_id IS NOT NULL
              AND NOT EXISTS (
                SELECT 1 FROM resource_link existing
                WHERE existing.resource_node_id = c.resource_node_id
                  AND existing.c_id = r.c_id
                  AND existing.usergroup_id = r.usergroup_id
                  AND (existing.session_id <=> r.session_id)
              )
            GROUP BY c.resource_node_id, r.c_id, r.session_id, r.usergroup_id';
    }
}
