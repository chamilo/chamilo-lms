<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;

final class Version20261215143000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Add a per-theme switch that stops custom.css from being loaded';
    }

    public function up(Schema $schema): void
    {
        $this->changeColumn($schema, true);
    }

    public function down(Schema $schema): void
    {
        $this->changeColumn($schema, false);
    }

    private function changeColumn(Schema $schema, bool $add): void
    {
        if (!$schema->hasTable('color_theme')) {
            return;
        }

        $table = $schema->getTable('color_theme');
        $exists = $table->hasColumn('custom_css_disabled');
        if ($add === $exists) {
            return;
        }

        $column = $add
            ? new Column('custom_css_disabled', Type::getType(Types::BOOLEAN), [
                'notnull' => true,
                'default' => false,
            ])
            : $table->getColumn('custom_css_disabled');

        $diff = $add
            ? new TableDiff('color_theme', ['custom_css_disabled' => $column])
            : new TableDiff('color_theme', [], [], ['custom_css_disabled' => $column]);

        foreach ($this->connection->getDatabasePlatform()->getAlterTableSQL($diff) as $sql) {
            $this->addSql($sql);
        }
    }
}
