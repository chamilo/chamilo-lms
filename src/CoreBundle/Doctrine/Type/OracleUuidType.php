<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Uuid;

/**
 * The "uuid" type as a CHAR(36) holding the RFC 4122 text, for Oracle (beta) only (PlatformAwareConnectionFactory
 * registers it when the connection is Oracle; the other platforms keep Symfony's type).
 *
 * Symfony's type stores the 16 bytes in a RAW(16) column on a platform without a native GUID type, but the OCI8
 * driver binds the bytes as a character parameter and Oracle then reads it as hexadecimal text (ORA-01465).
 */
final class OracleUuidType extends Type
{
    public const NAME = 'uuid';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getStringTypeDeclarationSQL(['length' => 36, 'fixed' => true] + $column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value instanceof AbstractUid) {
            return $value->toRfc4122();
        }
        if (null === $value || '' === $value) {
            return null;
        }
        if (!\is_string($value) || !Uuid::isValid($value)) {
            throw ConversionException::conversionFailedInvalidType($value, self::NAME, ['null', 'string', AbstractUid::class]);
        }

        return Uuid::fromString($value)->toRfc4122();
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?Uuid
    {
        if ($value instanceof Uuid || null === $value || '' === $value) {
            return $value instanceof Uuid ? $value : null;
        }
        if (!\is_string($value) || !Uuid::isValid(trim($value))) {
            throw ConversionException::conversionFailedFormat((string) $value, self::NAME, 'a UUID');
        }

        return Uuid::fromString(trim($value));
    }

    public function requiresSQLCommentHint(AbstractPlatform $platform): bool
    {
        return true;
    }
}
