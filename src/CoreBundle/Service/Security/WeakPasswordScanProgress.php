<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Security;

use const PHP_INT_MAX;

final class WeakPasswordScanProgress
{
    /**
     * @return list<int>|null null indicates an invalid filter, not an unfiltered scan
     */
    public static function parseFilter(string $value): ?array
    {
        $value = trim($value);
        if ('' === $value) {
            return [];
        }
        if (\strlen($value) > 50000 || !preg_match('/^\d+(?:[,;\s]+\d+)*$/D', $value)) {
            return null;
        }
        $ids = [];
        $maximum = (string) PHP_INT_MAX;
        foreach (preg_split('/[,;\s]+/', $value) ?: [] as $item) {
            $item = ltrim($item, '0');
            if ('' === $item || \strlen($item) > \strlen($maximum) || (\strlen($item) === \strlen($maximum) && strcmp($item, $maximum) > 0)) {
                return null;
            }
            $ids[(int) $item] = (int) $item;
            if (\count($ids) > 5000) {
                return null;
            }
        }

        return array_values($ids);
    }

    /**
     * @param int[] $scannedIds
     *
     * @return array{cursor: int, count: int, total: int, finished: bool}
     */
    public static function advance(int $total, int $count, int $cursor, int $maxId, bool $finished, array $scannedIds): array
    {
        if (!$finished) {
            foreach ($scannedIds as $id) {
                $cursor = max($cursor, $id);
            }
            $count += \count($scannedIds);
        }
        $finished = $finished || [] === $scannedIds || $cursor >= $maxId;

        return ['cursor' => $cursor, 'count' => $count, 'total' => $finished ? $count : max($total, $count), 'finished' => $finished];
    }
}
