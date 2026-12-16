<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

/**
 * The "string" type for Oracle (beta) only: Oracle stores an empty string as NULL, and the entities declare plain
 * strings, so a NULL read back is the empty string the code wrote (PlatformAwareConnectionFactory registers it).
 */
final class OracleStringType extends StringType
{
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return null === $value ? '' : parent::convertToPHPValue($value, $platform);
    }
}
