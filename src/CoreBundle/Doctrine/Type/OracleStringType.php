<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

/**
 * The type of the string columns of the entities, for Oracle (beta) only: Oracle stores an empty string as NULL, and
 * the entities declare plain strings, so a NULL read back is the empty string the code wrote
 * (OracleEntityTypesListener gives it to the fields of the entities).
 *
 * It is not the "string" type itself: the ORM reads the result of IDENTITY(), of the aggregates and of the other
 * functions as "string", and a NULL there has to stay NULL.
 */
final class OracleStringType extends StringType
{
    public const NAME = 'oracle_string';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): mixed
    {
        return null === $value ? '' : parent::convertToPHPValue($value, $platform);
    }
}
