<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\SessionConditionHelper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\QueryBuilder as OrmQueryBuilder;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins the three variants of api_get_session_condition(): which rows a session context sees.
 */
final class SessionConditionHelperTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE t (id INTEGER, session_id INTEGER NULL)');
        foreach ([[1, null], [2, 0], [3, 5], [4, 6]] as $row) {
            $this->connection->insert('t', ['id' => $row[0], 'session_id' => $row[1]]);
        }
    }

    public function testPredicateStringsMatchTheLegacyFunction(): void
    {
        $this->assertSame('(session_id = :s OR session_id = 0 OR session_id IS NULL)', SessionConditionHelper::predicate(5, true, 'session_id', 's'));
        $this->assertSame('(x.s = :p OR x.s IS NULL)', SessionConditionHelper::predicate(0, false, 'x.s', 'p'));
        $this->assertSame('session_id = :session_id', SessionConditionHelper::predicate(5));
        // An empty field falls back to session_id, like the legacy function.
        $this->assertSame('session_id = :session_id', SessionConditionHelper::predicate(5, false, ''));
    }

    /**
     * @param int[] $expected
     */
    #[DataProvider('visibleRows')]
    public function testDbalRowsPerSessionContext(int $sessionId, bool $base, array $expected): void
    {
        $qb = $this->connection->createQueryBuilder()->select('id')->from('t')->orderBy('id');
        SessionConditionHelper::applyToDbal($qb, $sessionId, $base);

        $this->assertSame($expected, array_map('intval', $qb->executeQuery()->fetchFirstColumn()));
    }

    /**
     * @return array<string, array{int, bool, int[]}>
     */
    public static function visibleRows(): array
    {
        return [
            'base content, session 5' => [5, true, [1, 2, 3]],
            'base content, no session' => [0, true, [1, 2]],
            'no base content, empty session sees NULL and 0' => [0, false, [1, 2]],
            'no base content, session 5 sees only 5' => [5, false, [3]],
        ];
    }

    public function testOrmBuilderGetsPredicateAndBoundParameter(): void
    {
        $qb = $this->createMock(OrmQueryBuilder::class);
        $qb->expects($this->once())->method('andWhere')->with('(e.session = :sid OR e.session IS NULL)');
        $qb->expects($this->once())->method('setParameter')->with('sid', 0);

        SessionConditionHelper::applyToOrm($qb, 0, false, 'e.session', 'sid');
    }

    public function testFieldNameIsNeverSpliced(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SessionConditionHelper::predicate(1, false, 'session_id; DROP TABLE t');
    }
}
