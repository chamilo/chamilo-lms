<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CoreBundle\Helpers\GridFilterApplier;
use Chamilo\CoreBundle\Helpers\GridOrder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * jqGrid search semantics of getWhereClause() (model.ajax.php), with bound values and a column allowlist.
 */
final class GridFilterApplierTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE u (id INTEGER, name TEXT)');
        foreach ([[1, 'anna'], [2, 'banana'], [3, 'ann'], [4, 'nana']] as $r) {
            $this->connection->insert('u', ['id' => $r[0], 'name' => $r[1]]);
        }
    }

    /**
     * @param int[] $expected
     */
    #[DataProvider('cases')]
    public function testOperator(string $field, string $operator, string $value, array $expected): void
    {
        $qb = $this->connection->createQueryBuilder()->select('id')->from('u')->orderBy('id');
        GridFilterApplier::apply($qb, new GridFilter($field, $operator, $value), ['id', 'name']);

        $this->assertSame($expected, array_map('intval', $qb->executeQuery()->fetchFirstColumn()));
    }

    /**
     * @return array<string, array{string, string, string, int[]}>
     */
    public static function cases(): array
    {
        return [
            'eq' => ['id', 'eq', '2', [2]],
            'ne' => ['id', 'ne', '2', [1, 3, 4]],
            'lt' => ['id', 'lt', '2', [1]],
            'le' => ['id', 'le', '2', [1, 2]],
            'gt' => ['id', 'gt', '3', [4]],
            'ge' => ['id', 'ge', '3', [3, 4]],
            'bw' => ['name', 'bw', 'ann', [1, 3]],
            'bn' => ['name', 'bn', 'ann', [2, 4]],
            'ew' => ['name', 'ew', 'ana', [2, 4]],
            'en' => ['name', 'en', 'ana', [1, 3]],
            'cn' => ['name', 'cn', 'nan', [2, 4]],
            'nc' => ['name', 'nc', 'nan', [1, 3]],
            'in' => ['name', 'in', 'ann', [1, 3]],
            'ni' => ['name', 'ni', 'ann', [2, 4]],
        ];
    }

    public function testPredicateUsesAMappedColumnAndBoundValue(): void
    {
        $qb = $this->connection->createQueryBuilder()->select('id')->from('u', 'x');
        $sql = GridFilterApplier::predicate($qb, new GridFilter('title', 'cn', "a' OR 1=1"), ['title' => 'x.name'], 'p');

        $this->assertSame('x.name LIKE :p', $sql);
        $this->assertSame("%a' OR 1=1%", $qb->getParameter('p'));
    }

    public function testEmptyFieldIsIgnoredLikeTheLegacyFunction(): void
    {
        $qb = $this->connection->createQueryBuilder()->select('id')->from('u');
        GridFilterApplier::apply($qb, new GridFilter('', 'eq', '1'), ['id']);

        $this->assertCount(4, $qb->executeQuery()->fetchFirstColumn());
    }

    public function testColumnOutsideTheAllowlistThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $qb = $this->connection->createQueryBuilder()->select('id')->from('u');
        GridFilterApplier::apply($qb, new GridFilter('password', 'eq', 'x'), ['id', 'name']);
    }

    public function testUnknownOperatorThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new GridFilter('id', 'eq; --', '1');
    }

    public function testOrder(): void
    {
        $qb = $this->connection->createQueryBuilder()->select('id')->from('u');
        (new GridOrder('name', 'desc', ['name' => 'name']))->apply($qb);

        $this->assertSame([4, 2, 1, 3], array_map('intval', $qb->executeQuery()->fetchFirstColumn()));
    }

    public function testOrderRejectsUnknownColumnAndDirection(): void
    {
        try {
            new GridOrder('secret', 'asc', ['name']);
            $this->fail('column accepted');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(InvalidArgumentException::class);
        new GridOrder('name', 'asc; DROP', ['name']);
    }

    private function predicateOn(AbstractPlatform $platform, string $operator): string
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);

        return (string) GridFilterApplier::predicate(new QueryBuilder($connection), new GridFilter('status', $operator, '1'), ['status' => 's.status']);
    }

    public function testPostgreSqlCastsTheColumnOfALikeRuleToTextAndMySqlKeepsItAsIs(): void
    {
        $this->assertSame('CAST(s.status AS TEXT) LIKE :grid_filter', $this->predicateOn(new PostgreSQLPlatform(), 'cn'));
        $this->assertSame('CAST(s.status AS TEXT) NOT LIKE :grid_filter', $this->predicateOn(new PostgreSQLPlatform(), 'nc'));
        $this->assertSame('s.status = :grid_filter', $this->predicateOn(new PostgreSQLPlatform(), 'eq'));
        $this->assertSame('s.status LIKE :grid_filter', $this->predicateOn(new MySQLPlatform(), 'cn'));
    }
}
