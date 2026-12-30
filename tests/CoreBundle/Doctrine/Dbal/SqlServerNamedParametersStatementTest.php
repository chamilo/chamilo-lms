<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Dbal\SqlServerNamedParametersStatement;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;

/**
 * The driver of SQL Server takes a named parameter once: ":courseId" used twice in a query of the legacy code is bound
 * to both of its positions.
 */
final class SqlServerNamedParametersStatementTest extends TestCase
{
    public function testAValueBoundByNameIsBoundToEveryPositionOfTheName(): void
    {
        $bound = [];
        $statement = new SqlServerNamedParametersStatement($this->recordingStatement($bound), ['courseId', 'sid', 'courseId']);

        $statement->bindValue(':courseId', 7, ParameterType::INTEGER);
        $statement->bindValue('sid', 0, ParameterType::INTEGER);
        $statement->execute();

        self::assertSame([1 => 7, 2 => 0, 3 => 7], $bound);
    }

    public function testTheValuesGivenToExecuteAreBoundByNameToo(): void
    {
        $bound = [];
        $statement = new SqlServerNamedParametersStatement($this->recordingStatement($bound), ['a', 'a']);

        $statement->execute(['a' => 'x']);

        self::assertSame([1 => 'x', 2 => 'x'], $bound);
    }

    /**
     * @param array<int|string, mixed> $bound
     */
    private function recordingStatement(array &$bound): Statement
    {
        return new class($bound) implements Statement {
            /**
             * @param array<int|string, mixed> $bound
             */
            public function __construct(
                private array &$bound
            ) {}

            public function bindValue($param, $value, $type = ParameterType::STRING)
            {
                $this->bound[$param] = $value;

                return true;
            }

            public function bindParam($param, &$variable, $type = ParameterType::STRING, $length = null)
            {
                $this->bound[$param] = $variable;

                return true;
            }

            public function execute($params = null): Result
            {
                return new class implements Result {
                    public function fetchNumeric()
                    {
                        return false;
                    }

                    public function fetchAssociative()
                    {
                        return false;
                    }

                    public function fetchOne()
                    {
                        return false;
                    }

                    public function fetchAllNumeric(): array
                    {
                        return [];
                    }

                    public function fetchAllAssociative(): array
                    {
                        return [];
                    }

                    public function fetchFirstColumn(): array
                    {
                        return [];
                    }

                    public function rowCount(): int
                    {
                        return 0;
                    }

                    public function columnCount(): int
                    {
                        return 0;
                    }

                    public function free(): void {}
                };
            }
        };
    }
}
