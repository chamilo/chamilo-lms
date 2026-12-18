<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\DBAL\Platforms\OraclePlatform;

/**
 * Oracle (beta): DBAL's platform cuts every identifier to 30 characters, the limit of Oracle 12.1 and older. Since
 * 12.2 an identifier can have 128 bytes, and Chamilo supports Oracle 12.2 and newer only: with 30, table names of
 * exactly that length shared their sequence and trigger, and the ORM's long aliases lost their first letter.
 */
final class Oracle12cPlatform extends OraclePlatform
{
    public function getMaxIdentifierLength(): int
    {
        return 128;
    }
}
