<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Dbal\BufferedRowCountResult;
use Doctrine\DBAL\Driver\Result;
use PHPUnit\Framework\TestCase;

/**
 * Database::num_rows() and course_exists() read the row count of a SELECT, which MySQL gives and the drivers of SQL
 * Server (-1) and Oracle (the rows fetched so far) do not.
 */
final class BufferedRowCountResultTest extends TestCase
{
    public function testTheRowCountOfASelectIsTheNumberOfRowsAndTheRowsCanStillBeFetched(): void
    {
        $result = new BufferedRowCountResult($this->driverResult([['id' => 1], ['id' => 2], ['id' => 3]], -1, 1));

        self::assertSame(3, $result->rowCount());
        self::assertSame(3, $result->rowCount(), 'Asking twice does not read the rows twice.');
        self::assertSame(['id' => 1], $result->fetchAssociative());
        self::assertSame([[2], [3]], $result->fetchAllNumeric());
    }

    public function testTheRowsFetchedBeforeTheCountAreCounted(): void
    {
        $result = new BufferedRowCountResult($this->driverResult([['id' => 1], ['id' => 2], ['id' => 3]], -1, 1));

        self::assertSame(['id' => 1], $result->fetchAssociative());
        self::assertSame(3, $result->rowCount());
        self::assertSame([2, 3], $result->fetchFirstColumn());
    }

    public function testAStatementWithoutColumnsKeepsTheCountOfTheDriver(): void
    {
        $result = new BufferedRowCountResult($this->driverResult([], 4, 0));

        self::assertSame(4, $result->rowCount(), 'An UPDATE reports the rows it changed.');
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function driverResult(array $rows, int $rowCount, int $columns): Result
    {
        return new class($rows, $rowCount, $columns) implements Result {
            /**
             * @param list<array<string, mixed>> $rows
             */
            public function __construct(
                private array $rows,
                private readonly int $rowCount,
                private readonly int $columns
            ) {}

            public function fetchNumeric()
            {
                $row = $this->fetchAssociative();

                return false === $row ? false : array_values($row);
            }

            public function fetchAssociative()
            {
                return array_shift($this->rows) ?? false;
            }

            public function fetchOne()
            {
                $row = $this->fetchNumeric();

                return false === $row ? false : $row[0];
            }

            public function fetchAllNumeric(): array
            {
                $all = [];
                while (false !== ($row = $this->fetchNumeric())) {
                    $all[] = $row;
                }

                return $all;
            }

            public function fetchAllAssociative(): array
            {
                $all = $this->rows;
                $this->rows = [];

                return $all;
            }

            public function fetchFirstColumn(): array
            {
                return array_column($this->fetchAllNumeric(), 0);
            }

            public function rowCount(): int
            {
                return $this->rowCount;
            }

            public function columnCount(): int
            {
                return $this->columns;
            }

            public function free(): void
            {
                $this->rows = [];
            }
        };
    }
}
