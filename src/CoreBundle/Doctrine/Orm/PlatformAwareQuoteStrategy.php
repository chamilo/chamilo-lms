<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Orm;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\DefaultQuoteStrategy;
use Doctrine\ORM\Mapping\JoinColumnMapping;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;

/**
 * The ORM's default quote strategy, except on Oracle (beta): a name the mapping quotes (the table "user", the column
 * `level`, `stored`...) is written in upper case there. Oracle folds an unquoted identifier to upper case, so "LEVEL" is
 * also what the raw SQL of the legacy code, which writes the name bare, and the unquoted column list of an index mean;
 * a lower case quoted "level" would match none of them.
 *
 * Nothing changes on any other platform.
 */
final class PlatformAwareQuoteStrategy extends DefaultQuoteStrategy
{
    public function getColumnName(string $fieldName, ClassMetadata $class, AbstractPlatform $platform): string
    {
        return self::upperCase(parent::getColumnName($fieldName, $class, $platform), $platform);
    }

    public function getTableName(ClassMetadata $class, AbstractPlatform $platform): string
    {
        return self::upperCase(parent::getTableName($class, $platform), $platform);
    }

    public function getSequenceName(array $definition, ClassMetadata $class, AbstractPlatform $platform): string
    {
        return self::upperCase(parent::getSequenceName($definition, $class, $platform), $platform);
    }

    public function getJoinColumnName(JoinColumnMapping $joinColumn, ClassMetadata $class, AbstractPlatform $platform): string
    {
        return self::upperCase(parent::getJoinColumnName($joinColumn, $class, $platform), $platform);
    }

    public function getReferencedJoinColumnName(JoinColumnMapping $joinColumn, ClassMetadata $class, AbstractPlatform $platform): string
    {
        return self::upperCase(parent::getReferencedJoinColumnName($joinColumn, $class, $platform), $platform);
    }

    public function getJoinTableName(ManyToManyOwningSideMapping $association, ClassMetadata $class, AbstractPlatform $platform): string
    {
        return self::upperCase(parent::getJoinTableName($association, $class, $platform), $platform);
    }

    public function getIdentifierColumnNames(ClassMetadata $class, AbstractPlatform $platform): array
    {
        return array_map(
            static fn (string $name): string => self::upperCase($name, $platform),
            parent::getIdentifierColumnNames($class, $platform),
        );
    }

    private static function upperCase(string $sql, AbstractPlatform $platform): string
    {
        if (!$platform instanceof OraclePlatform || !str_contains($sql, '"')) {
            return $sql;
        }

        return (string) preg_replace_callback('/"([^"]*)"/', static fn (array $match): string => '"'.strtoupper($match[1]).'"', $sql);
    }
}
