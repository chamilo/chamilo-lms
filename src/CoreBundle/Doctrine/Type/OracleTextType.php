<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\TextType;

/**
 * The type of the text columns of the entities, for Oracle (beta) only: see OracleStringType.
 */
final class OracleTextType extends TextType
{
    public const NAME = 'oracle_text';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): mixed
    {
        return null === $value ? '' : parent::convertToPHPValue($value, $platform);
    }
}
