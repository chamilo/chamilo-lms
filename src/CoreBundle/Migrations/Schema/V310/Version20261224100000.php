<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\BooleanType;

final class Version20261224100000 extends AbstractMigrationChamilo
{
    private const array COLUMNS = [
        'doc_state',
        'calendar_state',
        'work_state',
        'announcements_state',
        'forum_state',
        'wiki_state',
        'chat_state',
    ];

    public function getDescription(): string
    {
        return 'Store the tool states of the group categories as numbers: a boolean turned the private ones into public.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('c_group_category');
        foreach (self::COLUMNS as $column) {
            if ($table->getColumn($column)->getType() instanceof BooleanType) {
                $this->addSql("ALTER TABLE c_group_category MODIFY $column INT NOT NULL");
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::COLUMNS as $column) {
            $this->addSql("ALTER TABLE c_group_category MODIFY $column TINYINT(1) NOT NULL");
        }
    }
}
