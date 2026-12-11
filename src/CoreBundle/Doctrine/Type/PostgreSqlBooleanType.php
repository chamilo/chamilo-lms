<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Type;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\PhpIntegerMappingType;
use Doctrine\DBAL\Types\Type;

/**
 * The "boolean" type as a 0/1 SMALLINT, for PostgreSQL (beta) only (PlatformAwareConnectionFactory registers it
 * when the connection is PostgreSQL; MySQL/MariaDB and SQLite keep the built-in type).
 *
 * The code compares these columns with 1 and 0 everywhere (DQL "u.active = 1", raw SQL "visible = 1"), which
 * PostgreSQL rejects against a native boolean ("operator does not exist: boolean = integer"). PhpIntegerMappingType
 * makes the schema tool write a column default as a bare number (DEFAULT 1).
 */
final class PostgreSqlBooleanType extends Type implements PhpIntegerMappingType
{
    public function getName(): string
    {
        return 'boolean';
    }

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getSmallIntTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?int
    {
        return null === $value ? null : (int) (bool) $value;
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?bool
    {
        return null === $value ? null : (bool) $value;
    }

    public function getBindingType(): int
    {
        return ParameterType::INTEGER;
    }
}
