<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;

/**
 * Platform-neutral replacement of MySQL's INSERT IGNORE for a row identified by a unique key: a SELECT first, then
 * the INSERT, inside a savepoint when a transaction is active, so that a concurrent insert that wins the race is
 * reported as "already present" instead of breaking the caller's transaction.
 * Same contract as Database::insertIfAbsent() (legacy), but over an explicit connection, so it also works in
 * console commands and services where the legacy static manager is not initialised.
 */
final class InsertIfAbsentHelper
{
    private const SAVEPOINT = 'chamilo_insert_if_absent';

    /**
     * @param array<string, mixed> $values        column => value (DateTimeInterface values are formatted Y-m-d H:i:s)
     * @param list<string>         $uniqueColumns columns (keys of $values) identifying the row
     *
     * @return bool true when the row was inserted, false when it was already present
     */
    public static function insert(Connection $connection, string $table, array $values, array $uniqueColumns): bool
    {
        if ([] === $values || [] === $uniqueColumns) {
            throw new InvalidArgumentException('insert() needs values and unique columns.');
        }
        foreach ([$table, ...array_keys($values)] as $identifier) {
            if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $identifier)) {
                throw new InvalidArgumentException('Invalid SQL identifier given to insert().');
            }
        }
        $hasNullKey = false;
        foreach ($uniqueColumns as $column) {
            if (!\array_key_exists($column, $values)) {
                throw new InvalidArgumentException('Unique column "'.$column.'" is not part of the values.');
            }
            $hasNullKey = $hasNullKey || null === $values[$column];
        }

        if (!$hasNullKey) {
            $select = $connection->createQueryBuilder()
                ->select('1')
                ->from($connection->quoteIdentifier($table))
                ->setMaxResults(1)
            ;
            foreach ($uniqueColumns as $i => $column) {
                $select->andWhere($connection->quoteIdentifier($column).' = :u'.$i)
                    ->setParameter('u'.$i, self::normalize($values[$column]), self::type($values[$column]))
                ;
            }
            if (false !== $select->executeQuery()->fetchOne()) {
                return false;
            }
        }

        $insert = $connection->createQueryBuilder()->insert($connection->quoteIdentifier($table));
        $i = 0;
        foreach ($values as $column => $value) {
            $insert->setValue($connection->quoteIdentifier($column), ':v'.$i)
                ->setParameter('v'.$i, self::normalize($value), self::type($value))
            ;
            ++$i;
        }

        $savepoint = $connection->isTransactionActive();
        if ($savepoint) {
            $connection->createSavepoint(self::SAVEPOINT);
        }

        try {
            $insert->executeStatement();
            if ($savepoint) {
                $connection->releaseSavepoint(self::SAVEPOINT);
            }

            return true;
        } catch (UniqueConstraintViolationException) {
            // A concurrent insert won the race: the row is present.
            if ($savepoint) {
                $connection->rollbackSavepoint(self::SAVEPOINT);
            }

            return false;
        } catch (Exception $exception) {
            if ($savepoint) {
                try {
                    $connection->rollbackSavepoint(self::SAVEPOINT);
                } catch (Exception) {
                }
            }

            throw $exception;
        }
    }

    private static function normalize(mixed $value): mixed
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
    }

    private static function type(mixed $value): int
    {
        return match (true) {
            null === $value => ParameterType::NULL,
            \is_int($value) => ParameterType::INTEGER,
            \is_bool($value) => ParameterType::BOOLEAN,
            default => ParameterType::STRING,
        };
    }
}
