<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Doctrine\DBAL\Connection;

/**
 * Small database helpers of the administration dashboard page (admin.php), kept apart so they can be tested.
 * Identifiers are quoted through the connection, so the queries do not depend on the database system.
 */
function dashboard_table_exists(Connection $connection, string $table): bool
{
    try {
        return $connection->createSchemaManager()->tablesExist([$table]);
    } catch (Throwable $exception) {
        error_log('[Dashboard] Unable to check table '.$table.': '.$exception->getMessage());

        return false;
    }
}

/**
 * @param string $where A developer-written condition (never user input), e.g. "active = 1"
 */
function dashboard_count_table(Connection $connection, string $table, string $where = ''): int
{
    if (!dashboard_table_exists($connection, $table)) {
        return 0;
    }

    try {
        $sql = 'SELECT COUNT(*) FROM '.$connection->quoteIdentifier($table);
        if ('' !== $where) {
            $sql .= ' WHERE '.$where;
        }

        return (int) $connection->fetchOne($sql);
    } catch (Throwable $exception) {
        error_log('[Dashboard] Unable to count '.$table.': '.$exception->getMessage());

        return 0;
    }
}

/**
 * @param string[] $columns Column names (developer-written)
 */
function dashboard_fetch_rows(Connection $connection, string $table, array $columns, string $orderColumn, int $limit = 5): array
{
    if (!dashboard_table_exists($connection, $table)) {
        return [];
    }

    try {
        return $connection->createQueryBuilder()
            ->select(...array_map(static fn (string $column): string => $connection->quoteIdentifier($column), $columns))
            ->from($connection->quoteIdentifier($table))
            ->orderBy($connection->quoteIdentifier($orderColumn), 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative()
        ;
    } catch (Throwable $exception) {
        error_log('[Dashboard] Unable to fetch rows from '.$table.': '.$exception->getMessage());

        return [];
    }
}
