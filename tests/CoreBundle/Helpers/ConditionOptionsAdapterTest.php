<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\ConditionOptionsAdapter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The restricted option format of Database::parse_conditions() must filter the same rows, with every value bound
 * and nothing outside the column allowlist accepted.
 */
final class ConditionOptionsAdapterTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE g (id INTEGER, name TEXT, group_type INTEGER, parent INTEGER NULL)');
        foreach ([[1, 'alpha', 1, null], [2, 'beta', 2, 1], [3, 'alphabet', 1, 1], [4, 'gamma', 3, null]] as $r) {
            $this->connection->insert('g', ['id' => $r[0], 'name' => $r[1], 'group_type' => $r[2], 'parent' => $r[3]]);
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return int[]
     */
    private function ids(array $options): array
    {
        $qb = $this->connection->createQueryBuilder()->select('id')->from('g')->addOrderBy('id');
        (new ConditionOptionsAdapter())->apply($qb, $options, ['id', 'name', 'group_type', 'parent']);

        return array_map('intval', $qb->executeQuery()->fetchFirstColumn());
    }

    public function testEqualityAndAndConnector(): void
    {
        $this->assertSame([1, 3], $this->ids(['where' => ['group_type = ? ' => 1]]));
        $this->assertSame([3], $this->ids(['where' => ['group_type = ? AND parent = ?' => [1, 1]]]));
        $this->assertSame([3], $this->ids(['where' => ['AND group_type = ? and parent = ?' => ['1', '1']]]));
    }

    public function testOrBindsLooserThanAnd(): void
    {
        $this->assertSame([1, 2], $this->ids(['where' => ['name = ? OR group_type = ? AND parent IS NULL' => ['beta', 1]]]));
    }

    public function testComparisonOperators(): void
    {
        $this->assertSame([2], $this->ids(['where' => ['group_type <> ? AND group_type < ?' => [1, 3]]]));
        $this->assertSame([2, 4], $this->ids(['where' => ['group_type >= ?' => 2]]));
    }

    public function testLikeWildcardForms(): void
    {
        $this->assertSame([1, 3], $this->ids(['where' => ['name LIKE ?%' => 'alpha']]));
        $this->assertSame([1, 3], $this->ids(['where' => ["name LIKE '%?%'" => 'alph']]));
        $this->assertSame([2], $this->ids(['where' => ['name LIKE %?' => 'eta']]));
        $this->assertSame([2, 4], $this->ids(['where' => ['name NOT LIKE ?%' => 'alpha']]));
    }

    public function testInWithArrayAndNull(): void
    {
        $this->assertSame([2, 4], $this->ids(['where' => ['id IN (?)' => [2, 4]]]));
        $this->assertSame([1, 4], $this->ids(['where' => ['parent IS NULL' => true]]));
        $this->assertSame([2, 3], $this->ids(['where' => ['parent IS NOT NULL' => true]]));
    }

    public function testInWithOnePlaceholderPerValue(): void
    {
        $this->assertSame([2, 4], $this->ids(['where' => ['id IN (?, ?)' => [2, 4]]]));
        $this->assertSame([1, 3], $this->ids(['where' => ['group_type = ? AND name IN ( ?, ?, ? ) ' => [1, 'alpha', 'alphabet', 'beta']]]));
        $this->assertSame([3], $this->ids(['where' => ['parent = ?' => 1, ' AND name IN (?'.str_repeat(', ?', 1).')' => ['alphabet', 'beta'], 'AND group_type = ?' => 1]]));
        $this->assertSame([2, 3, 4], $this->ids(['where' => ['id IN (?, ?, ?)' => ['2', '3', '4']]]));
    }

    public function testValuesAreBoundNotSpliced(): void
    {
        $qb = $this->connection->createQueryBuilder()->select('id')->from('g');
        (new ConditionOptionsAdapter())->apply($qb, ['where' => ['name = ?' => "x' OR '1'='1"]], ['name']);

        $this->assertStringNotContainsString("'1'='1", $qb->getSQL());
        $this->assertSame([], $qb->executeQuery()->fetchFirstColumn());
    }

    public function testOrderAndLimit(): void
    {
        $qb = $this->connection->createQueryBuilder()->select('id')->from('g');
        (new ConditionOptionsAdapter())->apply($qb, ['order' => 'group_type asc, id', 'limit' => '1,2'], ['id', 'group_type']);

        // group_type asc, id desc (legacy default direction is DESC): 3,1,2,4 -> skip 1, take 2
        $this->assertSame([1, 2], array_map('intval', $qb->executeQuery()->fetchFirstColumn()));
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('rejected')]
    public function testAnythingUnexpectedThrows(array $options): void
    {
        $this->expectException(InvalidArgumentException::class);
        $qb = $this->connection->createQueryBuilder()->select('id')->from('g');
        (new ConditionOptionsAdapter())->apply($qb, $options, ['id', 'name']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function rejected(): array
    {
        return [
            'column outside allowlist' => [['where' => ['password = ?' => 'x']]],
            'unknown operator' => [['where' => ['id BETWEEN ? AND ?' => [1, 2]]]],
            'function call' => [['where' => ['LOWER(name) = ?' => 'x']]],
            'literal instead of placeholder' => [['where' => ['id = 1' => 1]]],
            'too few values' => [['where' => ['id = ? AND name = ?' => 1]]],
            'too many values' => [['where' => ['id = ?' => [1, 2]]]],
            'wildcard with equality' => [['where' => ['name = %?' => 'x']]],
            'IN list with too few values' => [['where' => ['id IN (?, ?)' => [1]]]],
            'IN list with too many values' => [['where' => ['id IN (?, ?)' => [1, 2, 3]]]],
            'IN list with a nested array' => [['where' => ['id IN (?, ?)' => [1, [2]]]]],
            'IN list with a literal' => [['where' => ['id IN (?, 2)' => [1]]]],
            'leading OR connector' => [['where' => ['id = ?' => 1, ' OR id = ?' => 2]]],
            'IN with scalar' => [['where' => ['id IN (?)' => 1]]],
            'order column outside allowlist' => [['order' => 'secret desc']],
            'order injection' => [['order' => 'id; DROP TABLE g']],
            'non numeric limit' => [['limit' => '1; DROP']],
            'unknown option' => [['group' => 'id']],
        ];
    }
}
