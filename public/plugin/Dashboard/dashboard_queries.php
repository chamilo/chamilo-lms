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
 * Condition keeping the rows of one access URL only, or null when the table cannot be attached to an access URL.
 */
function dashboard_access_url_condition(string $table, int $accessUrlId): ?string
{
    $inCourseOfUrl = 'resource_node_id IN (SELECT rl.resource_node_id FROM resource_link rl'
        .' INNER JOIN access_url_rel_course urc ON urc.c_id = rl.c_id WHERE urc.access_url_id = '.$accessUrlId.')';

    return match ($table) {
        'user' => 'id IN (SELECT user_id FROM access_url_rel_user WHERE access_url_id = '.$accessUrlId.')',
        'course' => 'id IN (SELECT c_id FROM access_url_rel_course WHERE access_url_id = '.$accessUrlId.')',
        'session' => 'id IN (SELECT session_id FROM access_url_rel_session WHERE access_url_id = '.$accessUrlId.')',
        'c_lp', 'c_quiz', 'resource_file' => $inCourseOfUrl,
        default => null,
    };
}

/**
 * @param string   $where       A developer-written condition (never user input), e.g. "active = 1"
 * @param int|null $accessUrlId Count the rows of this access URL only; null on a single-URL platform
 */
function dashboard_count_table(Connection $connection, string $table, string $where = '', ?int $accessUrlId = null): int
{
    if (!dashboard_table_exists($connection, $table)) {
        return 0;
    }

    try {
        $sql = 'SELECT COUNT(*) FROM '.$connection->quoteIdentifier($table);
        if (null !== $accessUrlId) {
            $urlCondition = dashboard_access_url_condition($table, $accessUrlId);

            if (null === $urlCondition) {
                return 0;
            }

            $where = '' === $where ? $urlCondition : '('.$where.') AND '.$urlCondition;
        }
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
 * @param string[] $columns     Column names (developer-written)
 * @param int|null $accessUrlId List the rows of this access URL only; null on a single-URL platform
 */
function dashboard_fetch_rows(Connection $connection, string $table, array $columns, string $orderColumn, int $limit = 5, ?int $accessUrlId = null): array
{
    if (!dashboard_table_exists($connection, $table)) {
        return [];
    }

    try {
        $queryBuilder = $connection->createQueryBuilder();

        if (null !== $accessUrlId) {
            $urlCondition = dashboard_access_url_condition($table, $accessUrlId);

            if (null === $urlCondition) {
                return [];
            }

            $queryBuilder->where($urlCondition);
        }

        return $queryBuilder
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
