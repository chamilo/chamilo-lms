<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;

/**
 * Gives every access URL without a parent the URL 1 (the administration URL of the multi-URL) as
 * parent, then rebuilds the nested set of the tree (lft, rgt, lvl, tree_root) from the parents.
 */
final class Version20261229100000 extends AbstractMigrationChamilo
{
    private const int ADMIN_URL_ID = 1;

    public function getDescription(): string
    {
        return 'Set the URL 1 as parent of the access URLs without a parent, and rebuild their tree.';
    }

    public function up(Schema $schema): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->tablesExist(['access_url'])) {
            return;
        }

        $columns = $schemaManager->introspectTable('access_url')->getColumns();
        foreach (['parent_id', 'lft', 'rgt', 'lvl', 'tree_root'] as $column) {
            if (!isset($columns[$column])) {
                return;
            }
        }

        /** @var array<int, array{id: int|string, parent_id: int|string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT id, parent_id FROM access_url ORDER BY id');

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        if (!\in_array(self::ADMIN_URL_ID, $ids, true)) {
            return;
        }

        $childrenByParent = [];
        $orphanCount = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (self::ADMIN_URL_ID === $id) {
                continue;
            }

            $parentId = null === $row['parent_id'] ? null : (int) $row['parent_id'];
            if (null === $parentId) {
                $parentId = self::ADMIN_URL_ID;
                $orphanCount++;
            }

            $childrenByParent[$parentId][] = $id;
        }

        if (0 === $orphanCount) {
            return;
        }

        $this->addSql(
            'UPDATE access_url SET parent_id = :parent WHERE parent_id IS NULL AND id <> :parent',
            ['parent' => self::ADMIN_URL_ID]
        );

        // Walk the tree from the URL 1, depth first, numbering each URL on the way down (lft) and
        // on the way back up (rgt), which is what the Gedmo nested set of AccessUrl expects.
        $counter = 1;
        $positions = [];
        $stack = [[self::ADMIN_URL_ID, 0, false]];
        while ($stack) {
            [$id, $level, $visited] = array_pop($stack);
            if ($visited) {
                $positions[$id]['rgt'] = $counter++;

                continue;
            }

            $positions[$id] = ['lft' => $counter++, 'lvl' => $level];
            $stack[] = [$id, $level, true];
            foreach (array_reverse($childrenByParent[$id] ?? []) as $childId) {
                $stack[] = [$childId, $level + 1, false];
            }
        }

        // A URL left out here would only be one whose parents loop on each other: keep it as it is.
        foreach ($positions as $id => $position) {
            $this->addSql(
                'UPDATE access_url SET lft = :lft, rgt = :rgt, lvl = :lvl, tree_root = :root WHERE id = :id',
                [
                    'lft' => $position['lft'],
                    'rgt' => $position['rgt'],
                    'lvl' => $position['lvl'],
                    'root' => self::ADMIN_URL_ID,
                    'id' => $id,
                ]
            );
        }
    }

    public function down(Schema $schema): void {}
}
