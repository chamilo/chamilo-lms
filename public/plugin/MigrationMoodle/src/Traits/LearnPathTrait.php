<?php

declare(strict_types=1);
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Traits;

use Chamilo\CourseBundle\Entity\CLpItem;
use Database;
use Exception;
use learnpath;

/**
 * Trait LearnPathTrait.
 *
 * What the loaders need to work with the legacy learnpath class: it takes the CLp entity (not a course code and an
 * id), and its items hang from the root item of the learning path (a parent id of 0 does not exist).
 */
trait LearnPathTrait
{
    /**
     * The migration runs without a logged in user: the admin is the user of the learning path.
     */
    protected function getLearnPath(int $lpId, array $courseInfo): learnpath
    {
        $entity = api_get_lp_entity($lpId);

        if (!$entity) {
            throw new Exception("Learning path ($lpId) not found.");
        }

        return new learnpath($entity, $courseInfo, 1);
    }

    /**
     * @throws Exception
     */
    protected function getRootItem(int $lpId): CLpItem
    {
        $rootItem = Database::getManager()
            ->createQuery('SELECT lpi FROM '.CLpItem::class.' lpi WHERE lpi.lp = :lpId AND lpi.itemType = :type')
            ->setParameter('lpId', $lpId)
            ->setParameter('type', 'root')
            ->setMaxResults(1)
            ->getOneOrNullResult()
        ;

        if (!$rootItem) {
            throw new Exception("Root item not found for learning path ($lpId).");
        }

        return $rootItem;
    }

    /**
     * The item with the given id, or the root item of the learning path when the id is empty.
     *
     * @param int|string|null $itemId
     *
     * @throws Exception
     */
    protected function getParentItem(int $lpId, $itemId): CLpItem
    {
        if (empty($itemId)) {
            return $this->getRootItem($lpId);
        }

        $item = Database::getManager()->find(CLpItem::class, (int) $itemId);

        if (!$item) {
            throw new Exception("Learning path item ($itemId) not found.");
        }

        return $item;
    }
}
