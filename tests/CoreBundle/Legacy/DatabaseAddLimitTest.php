<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Database;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Database::addLimit() replaces the hand-written "LIMIT offset, count" of the paged legacy lists: it must page
 * exactly like it (offset first, count rows, a count of 0 means no row).
 */
final class DatabaseAddLimitTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
    }

    private function page(int $count, int $offset = 0): array
    {
        $sql = 'SELECT n FROM (SELECT 1 AS n UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5) t ORDER BY n';

        return array_map('intval', Database::query(Database::addLimit($sql, $count, $offset))->fetchFirstColumn());
    }

    public function testCountRowsAfterTheOffset(): void
    {
        $this->assertSame([2, 3], $this->page(2, 1));
        $this->assertSame([5], $this->page(3, 4));
        $this->assertSame([1, 2], $this->page(2));
    }

    public function testOffsetBeyondTheEndAndZeroCountReturnNothing(): void
    {
        $this->assertSame([], $this->page(2, 5));
        $this->assertSame([], $this->page(0, 1));
        $this->assertSame([], $this->page(0));
    }

    public function testNegativeValuesAreTreatedAsZeroNotAsSqlErrors(): void
    {
        $this->assertSame([1, 2], $this->page(2, -3));
        $this->assertSame([], $this->page(-1, 1));
    }
}
