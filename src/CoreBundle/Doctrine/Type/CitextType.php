<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\Type;

/**
 * Case-insensitive text for PostgreSQL (beta): the CITEXT type of the citext extension.
 *
 * MySQL/MariaDB compare with utf8mb4_unicode_ci, so "Admin" equals "admin" in "=", in LIKE and in a UNIQUE index.
 * PostgreSQL is case-sensitive everywhere, which would let "Admin" and "admin" be two accounts. PortableSchemaListener
 * gives this type to the identity columns (username, email, course code...); the entities keep "string", so the ORM
 * hydrates and binds them as before. Elsewhere it declares the plain string column.
 *
 * It is not accent-insensitive, unlike utf8mb4_unicode_ci ("é" is not "e").
 */
final class CitextType extends StringType
{
    public const NAME = 'citext';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        if ($platform instanceof PostgreSQLPlatform) {
            return 'CITEXT';
        }

        return parent::getSQLDeclaration($column, $platform);
    }

    /**
     * Registers the type (once) so that the schema tool can build it and read it back from the database.
     */
    public static function register(): void
    {
        if (!Type::hasType(self::NAME)) {
            Type::addType(self::NAME, self::class);
        }
    }
}
