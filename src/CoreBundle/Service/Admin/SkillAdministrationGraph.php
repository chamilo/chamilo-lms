<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class SkillAdministrationGraph
{
    public static function lock(EntityManagerInterface $em): void
    {
        // All definition writers must lock the same portal row, even when the skill catalog is empty.
        // Do not use the current portal or a skill that may not exist in older installations.
        // No ORDER BY with a limit here: Oracle (beta) refuses to lock the rows of such a query.
        $anchor = $em->createQueryBuilder()
            ->select('a.id')
            ->from(AccessUrl::class, 'a')
            ->where('a.id = (SELECT MIN(first_url.id) FROM '.AccessUrl::class.' first_url)')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult()
        ;
        if (null === $anchor) {
            throw new ConflictHttpException('The configuration has changed. Please reload the page.');
        }
    }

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
