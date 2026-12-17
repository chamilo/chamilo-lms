<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

final class SkillAdministrationGraph
{
    /**
     * @return list<int>
     */
    public static function defaultParentIds(bool $hasRoot, int $parent = 0): array
    {
        if ($parent > 0) {
            return [$parent];
        }

        return $hasRoot ? [1] : [];
    }

    /**
     * A null parent is a top-level relationship, not a reference to a missing skill.
     * Keep historical mixed relationships when the selected parents are unchanged.
     *
     * @param list<int>      $selected
     * @param list<int|null> $existing
     *
     * @return list<int|null>
     */
    public static function parentLinks(array $selected, array $existing, bool $hasRoot, bool $creating): array
    {
        if ([] === $selected) {
            if (!$creating && [] === $existing) {
                return [];
            }

            return \in_array(null, $existing, true) || !$hasRoot ? [null] : [1];
        }

        $previous = array_values(array_filter($existing, static fn (?int $id): bool => null !== $id));
        if (\in_array(null, $existing, true) && [] === array_diff($selected, $previous) && [] === array_diff($previous, $selected)) {
            return [...$selected, null];
        }

        return $selected;
    }

    /**
     * Traverse all parent links, not relation row IDs. The visited set also tolerates historical cycles.
     *
     * @param array<int, list<int>> $children
     *
     * @return list<int>
     */
    public static function descendants(int $id, array $children): array
    {
        $seen = [$id => true];
        $pending = [$id];
        while ([] !== $pending) {
            $parent = array_pop($pending);
            foreach ($children[$parent] ?? [] as $child) {
                if (!isset($seen[$child])) {
                    $seen[$child] = true;
                    $pending[] = $child;
                }
            }
        }
        unset($seen[$id]);

        return array_keys($seen);
    }
}
