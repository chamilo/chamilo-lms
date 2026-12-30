<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Schema\PortableSchemaListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractOracleDriver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use SensitiveParameter;
use Throwable;

/**
 * Oracle (beta) only: sets the session up like MySQL's (ISO date formats, "." as decimal separator, comparisons and
 * LIKE that ignore the case and the accents like utf8mb4_unicode_ci) and rewrites the raw SQL of the legacy code,
 * written for MySQL/MariaDB (see SqlServerSqlRewriter), and gives DBAL a platform with Oracle 12.2's identifier length
 * (Oracle12cPlatform). Every other driver is returned as it is.
 */
#[AsMiddleware(priority: 100)]
final class OracleMiddleware implements Middleware
{
    /**
     * NLS_SORT is GENERIC_BASELETTER: it ignores the case and the accents like MySQL's utf8mb4_unicode_ci and orders the
     * digits before the letters ('a1' before 'ab'), which the *WEST_EUROPEAN sorts do not. It keeps the spaces and the
     * punctuation significant when two values are compared ('a b' <> 'ab'), which GENERIC_M_AI and FRENCH_M_AI do not
     * (a username lookup would match another user). Only the order of strings that start with a punctuation mark
     * differs from MySQL. BINARY_AI and BINARY_CI are not used: with NLS_COMP=LINGUISTIC they make Oracle return nothing
     * for "x LIKE :bound OR EXISTS (correlated subquery)", a wrong result without any error (Oracle 26ai Free).
     */
    public const SESSION_SQL = "ALTER SESSION SET NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'"
        ." NLS_TIME_FORMAT = 'HH24:MI:SS'"
        ." NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS'"
        ." NLS_TIMESTAMP_TZ_FORMAT = 'YYYY-MM-DD HH24:MI:SS TZH:TZM'"
        ." NLS_NUMERIC_CHARACTERS = '.,'"
        .' NLS_COMP = LINGUISTIC NLS_SORT = GENERIC_BASELETTER';

    /**
     * The name of the sequence of the identity column of a table (the one the ORM generator asks for as well).
     */
    public static function sequenceOf(string $table): string
    {
        return (new Oracle12cPlatform())->getIdentitySequenceName($table, 'id');
    }

    public function wrap(Driver $driver): Driver
    {
        if (!$driver instanceof AbstractOracleDriver) {
            return $driver;
        }

        return new class($driver) extends AbstractDriverMiddleware {
            public function getDatabasePlatform(): AbstractPlatform
            {
                return new Oracle12cPlatform();
            }

            /**
             * DBAL asks for the platform of the server version it found when it connects.
             *
             * @param mixed $version
             */
            public function createDatabasePlatformForVersion($version): AbstractPlatform
            {
                return new Oracle12cPlatform();
            }

            public function connect(#[SensitiveParameter] array $params): Connection
            {
                $connection = parent::connect($params);
                $connection->exec(OracleMiddleware::SESSION_SQL);

                if (!SqlServerSqlRewriter::hasOracleClobColumns()) {
                    // The columns of the schema, and which are CLOB: the rewriter needs them to leave out what Oracle cannot
                    // group, compare or sort. Without them it keeps the few names it knows, so a lookup that fails must not
                    // stop the connection.
                    try {
                        $tables = [];
                        foreach ($connection->query('SELECT table_name, column_name, data_type FROM user_tab_columns ORDER BY table_name, column_id')->fetchAllNumeric() as [$table, $column, $type]) {
                            $tables[strtolower((string) $table)][] = [(string) $column, 'CLOB' === $type];
                        }
                        SqlServerSqlRewriter::setOracleTableColumns($tables);

                        $emptyAsNull = [];
                        foreach ($connection->query("SELECT table_name, column_name FROM user_col_comments WHERE comments LIKE '".PortableSchemaListener::EMPTY_AS_NULL_MARK."%'")->fetchAllNumeric() as [$table, $column]) {
                            $emptyAsNull[strtolower((string) $table)][] = strtolower((string) $column);
                        }
                        SqlServerSqlRewriter::setOracleEmptyAsNullColumns($emptyAsNull);
                    } catch (Throwable) {
                    }
                }

                return new class($connection) extends AbstractConnectionMiddleware {
                    private ?string $lastInsertTable = null;

                    public function prepare(string $sql): Statement
                    {
                        [$rewritten, $swaps] = SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql);
                        $this->rememberInsert($rewritten);
                        $statement = parent::prepare($rewritten);

                        return new OracleStatement([] === $swaps ? $statement : new SqlServerSwappedStatement($statement, $swaps));
                    }

                    public function query(string $sql): Result
                    {
                        return new BufferedRowCountResult(new OracleResult(parent::query(SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql)[0])));
                    }

                    /**
                     * The OCI8 driver leaves a number unquoted and escapes a backslash, a newline and a NUL with a backslash,
                     * which Oracle does not read as an escape. The legacy code (Database::escape_string()) takes the quotes
                     * off the ends of what this returns: the text is always quoted, and only the quote is doubled.
                     *
                     * @param mixed $value
                     * @param mixed $type
                     */
                    public function quote($value, $type = ParameterType::STRING)
                    {
                        return "'".str_replace("'", "''", (string) $value)."'";
                    }

                    public function exec(string $sql): int
                    {
                        $rewritten = SqlServerSqlRewriter::rewriteForOracleWithSwaps($sql)[0];
                        $this->rememberInsert($rewritten);

                        return parent::exec($rewritten);
                    }

                    /**
                     * The OCI8 driver cannot tell the last id without the name of a sequence, and the legacy code (and
                     * Database::insert_id()) asks for it right after an INSERT: the sequence is the one of the table of
                     * that INSERT. A table without one, or an INSERT that gave its own id, answers 0 as MySQL does.
                     *
                     * @param null|mixed $name
                     */
                    public function lastInsertId($name = null)
                    {
                        if (null !== $name) {
                            return $this->currentValueOf((string) $name);
                        }

                        if (null === $this->lastInsertTable) {
                            return parent::lastInsertId();
                        }

                        try {
                            return $this->currentValueOf(OracleMiddleware::sequenceOf($this->lastInsertTable));
                        } catch (DriverException) {
                            return '0';
                        }
                    }

                    /**
                     * The query of the OCI8 driver: DBAL deprecates lastInsertId() with the name of a sequence.
                     */
                    private function currentValueOf(string $sequence): int
                    {
                        return (int) parent::query('SELECT '.$sequence.'.CURRVAL FROM DUAL')->fetchOne();
                    }

                    private function rememberInsert(string $sql): void
                    {
                        if (1 === preg_match('/\A\s*INSERT\s+INTO\s+"?([A-Za-z_][A-Za-z0-9_$]*)"?/i', $sql, $m)) {
                            $this->lastInsertTable = strtoupper($m[1]);
                        }
                    }
                };
            }
        };
    }
}
