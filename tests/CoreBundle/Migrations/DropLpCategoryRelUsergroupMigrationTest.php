<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Migrations;

use Chamilo\CoreBundle\Migrations\Schema\V310\Version20261130130000;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The table c_lp_category_rel_usergroup is dropped only when it exists (a fresh install never has it), and by plain SQL.
 */
final class DropLpCategoryRelUsergroupMigrationTest extends TestCase
{
    public function testItDropsTheTableOnlyWhenItExists(): void
    {
        $with = new Schema();
        $with->createTable('c_lp_category_rel_usergroup')->addColumn('id', 'integer');

        $migration = new Version20261130130000($this->createMock(Connection::class), new NullLogger());
        $migration->up($with);
        $this->assertSame(['DROP TABLE c_lp_category_rel_usergroup'], array_map(
            static fn ($query): string => $query->getStatement(),
            $migration->getSql()
        ));

        $without = new Version20261130130000($this->createMock(Connection::class), new NullLogger());
        $without->up(new Schema());
        $this->assertSame([], $without->getSql());
    }
}
