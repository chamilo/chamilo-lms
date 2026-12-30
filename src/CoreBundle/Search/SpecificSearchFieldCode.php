<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Search;

final class SpecificSearchFieldCode
{
    /**
     * @param list<string> $usedCodes
     */
    public static function allocate(string $name, array $usedCodes): ?string
    {
        $allowed = str_split('ABDEFGHIJKLMNPQRSTUVWXY');
        $used = array_map('strtoupper', $usedCodes);
        $preferred = strtoupper(substr(trim($name), 0, 1));
        if (\in_array($preferred, $allowed, true) && !\in_array($preferred, $used, true)) {
            return $preferred;
        }

        foreach ($allowed as $code) {
            if (!\in_array($code, $used, true)) {
                return $code;
            }
        }

        return null;
    }
}
