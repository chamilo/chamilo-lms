<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Dbal\OracleMiddleware;
use Chamilo\CoreBundle\Doctrine\Dbal\OracleResult;
use Doctrine\DBAL\Cache\ArrayResult;
use Doctrine\DBAL\Driver\AbstractOracleDriver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Exception;
use PHPUnit\Framework\TestCase;

/**
 * What the Oracle (beta) connection does for the code written against MySQL: it names the sequence of the table of
 * the last INSERT when the legacy code asks for the last id without naming one (Database::insert_id()), and it hands
 * the columns of a raw result over in lower case.
 */
final class OracleConnectionTest extends TestCase
{
    public function testTheSessionComparesTextWithoutTheCaseAndTheAccentsButNotWithABinarySort(): void
    {
        $sql = OracleMiddleware::SESSION_SQL;

        $this->assertStringContainsString('NLS_COMP = LINGUISTIC', $sql, 'Comparisons ignore the case like utf8mb4_unicode_ci.');
        $this->assertStringContainsString('NLS_SORT = GENERIC_BASELETTER', $sql);
        $this->assertStringNotContainsString('GENERIC_M', $sql, 'A GENERIC_M sort ignores the spaces and the punctuation: \'a b\' = \'ab\'.');
        $this->assertStringNotContainsString('WEST_EUROPEAN', $sql, 'A WEST_EUROPEAN sort orders the letters before the digits, unlike MySQL.');
        $this->assertStringNotContainsString(
            'NLS_SORT = BINARY',
            $sql,
            'With a BINARY_AI or BINARY_CI sort, Oracle returns no row for "x LIKE :bound OR EXISTS (correlated subquery)".'
        );
    }

    public function testLastInsertIdWithoutANameReadsTheSequenceOfTheLastInsertedTable(): void
    {
        [$connection, $fake] = $this->connection();

        $connection->exec('INSERT INTO c_document (iid, title) VALUES (1, \'x\')');

        self::assertSame(7, $connection->lastInsertId());
        self::assertSame('SELECT C_DOCUMENT_SEQ.CURRVAL FROM DUAL', $fake->asked);
    }

    public function testAPreparedInsertIsRememberedToo(): void
    {
        [$connection, $fake] = $this->connection();

        $connection->prepare('insert into user (username) values (?)');

        $connection->lastInsertId();
        self::assertSame('SELECT USER_SEQ.CURRVAL FROM DUAL', $fake->asked, 'The table that is reserved on Oracle is rewritten, its sequence is not.');
    }

    public function testQuotingAlwaysQuotesAndOnlyDoublesTheQuote(): void
    {
        [$connection] = $this->connection();

        // Database::escape_string() strips the first and the last character of what quote() returns.
        self::assertSame("'988'", $connection->quote(988), 'The OCI8 driver leaves an integer unquoted.');
        self::assertSame("'12.5'", $connection->quote(12.5));
        self::assertSame("'it''s'", $connection->quote("it's"));
        self::assertSame("'a\\b'", $connection->quote('a\b'), 'A backslash is not an escape on Oracle.');
    }

    public function testANamedSequenceIsLeftAlone(): void
    {
        [$connection, $fake] = $this->connection();
        $connection->exec('INSERT INTO c_document (iid) VALUES (1)');

        $connection->lastInsertId('C_FORUM_SEQ');

        self::assertSame('SELECT C_FORUM_SEQ.CURRVAL FROM DUAL', $fake->asked, 'The ORM names its own sequence.');
    }

    public function testNothingWasInsertedSoTheDriverIsAskedAsItWas(): void
    {
        [$connection, $fake] = $this->connection();

        $connection->lastInsertId();

        self::assertNull($fake->asked);
    }

    public function testATableWithoutSequenceAnswersZeroAsMySqlDoes(): void
    {
        [$connection, $fake] = $this->connection();
        $fake->fail = true;
        $connection->exec('INSERT INTO c_quiz_rel_question (question_id) VALUES (1)');

        self::assertSame('0', $connection->lastInsertId());
    }

    public function testAnErrorThatIsNotAMissingSequenceIsNotHidden(): void
    {
        [$connection, $fake] = $this->connection();
        $connection->exec('INSERT INTO c_document (iid) VALUES (1)');
        $fake->crash = true;

        $this->expectException(Exception::class);

        $connection->lastInsertId();
    }

    public function testTheColumnsOfARawResultAreGivenInLowerCase(): void
    {
        self::assertSame(
            ['id' => 1, 'file_size' => 20, 'session_id' => 0],
            OracleResult::fold(['ID' => 1, 'FILE_SIZE' => 20, 'SESSION_ID' => 0])
        );
    }

    public function testTheAliasesOfTheOrmAreLeftAsTheOrmWritesThem(): void
    {
        $row = ['ID_0' => 1, 'TITLE_1' => 'a', 'SCLR_12' => 3, 'DCTRN_COUNT' => 5, 'DCTRN_MINROWNUM' => 2, 'FIELD_VALUE_14' => 'b'];

        self::assertSame($row, OracleResult::fold($row));
    }

    public function testAQuotedMixedCaseAliasIsLeftAlone(): void
    {
        self::assertSame(['userName' => 'a', 'id' => 1], OracleResult::fold(['userName' => 'a', 'ID' => 1]));
    }

    public function testTheResultOfAStatementIsFolded(): void
    {
        $inner = new class implements Result {
            public function fetchNumeric()
            {
                return false;
            }

            public function fetchAssociative()
            {
                return ['TITLE' => 'a', 'ID_0' => 1];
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
                return [['TITLE' => 'a'], ['TITLE' => 'b']];
            }

            public function fetchFirstColumn(): array
            {
                return [];
            }

            public function rowCount(): int
            {
                return 2;
            }

            public function columnCount(): int
            {
                return 1;
            }

            public function free(): void {}
        };

        $result = new OracleResult($inner);

        self::assertSame(['title' => 'a', 'ID_0' => 1], $result->fetchAssociative());
        self::assertSame([['title' => 'a'], ['title' => 'b']], $result->fetchAllAssociative());
    }

    public function testAWholeNumberColumnIsGivenAsAnIntAndAnyOtherIsLeftAsItIs(): void
    {
        $inner = new class implements Result {
            public function fetchNumeric()
            {
                return false;
            }

            public function fetchAssociative()
            {
                return ['C_ID' => '12', 'CODE' => '007', 'TITLE' => '2026', 'ID_0' => '5', 'PRICE' => '12'];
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
                return [['C_ID' => '12', 'CODE' => '007', 'TITLE' => null]];
            }

            public function fetchFirstColumn(): array
            {
                return [];
            }

            public function rowCount(): int
            {
                return 1;
            }

            public function columnCount(): int
            {
                return 5;
            }

            public function free(): void {}
        };

        // Oracle describes C_ID and ID_0 as NUMBER with scale 0; CODE and TITLE are text, PRICE has decimals.
        $result = new OracleResult($inner, ['C_ID' => true, 'ID_0' => true]);

        // The digits of a text stay a string ('007' would lose its zeros); the alias of the ORM is converted as well.
        self::assertSame(['c_id' => 12, 'code' => '007', 'title' => '2026', 'ID_0' => 5, 'price' => '12'], $result->fetchAssociative());
        self::assertSame([['c_id' => 12, 'code' => '007', 'title' => null]], $result->fetchAllAssociative());
    }

    /**
     * @return array{0: Connection, 1: object}
     */
    private function connection(): array
    {
        $fake = new class {
            public ?string $asked = null;

            public bool $fail = false;

            public bool $crash = false;
        };

        $driver = new class($fake) extends AbstractOracleDriver {
            public function __construct(
                private readonly object $fake
            ) {}

            public function connect(array $params): Connection
            {
                $fake = $this->fake;

                return new class($fake) implements Connection {
                    public function __construct(
                        private readonly object $fake
                    ) {}

                    public function prepare(string $sql): Statement
                    {
                        return new class implements Statement {
                            public function bindValue($param, $value, $type = 2)
                            {
                                return true;
                            }

                            public function bindParam($param, &$variable, $type = 2, $length = null)
                            {
                                return true;
                            }

                            public function execute($params = null): Result
                            {
                                throw new Exception('not executed here');
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        if (!str_contains($sql, '.CURRVAL')) {
                            // The lookup of the columns of the schema when the connection opens.
                            throw new Exception('not executed here');
                        }
                        $this->fake->asked = $sql;
                        if ($this->fake->crash) {
                            throw new Exception('connection lost');
                        }
                        if ($this->fake->fail) {
                            throw new class('ORA-02289: sequence does not exist') extends Exception implements DriverException {
                                public function getSQLState()
                                {
                                    return null;
                                }
                            };
                        }

                        return new ArrayResult([['CURRVAL' => '7']]);
                    }

                    public function quote($value, $type = 2)
                    {
                        return "'".$value."'";
                    }

                    public function exec(string $sql): int
                    {
                        return 1;
                    }

                    public function lastInsertId($name = null)
                    {
                        $this->fake->asked = $name;

                        return false;
                    }

                    public function beginTransaction()
                    {
                        return true;
                    }

                    public function commit()
                    {
                        return true;
                    }

                    public function rollBack()
                    {
                        return true;
                    }
                };
            }
        };

        return [(new OracleMiddleware())->wrap($driver)->connect([]), $fake];
    }
}
