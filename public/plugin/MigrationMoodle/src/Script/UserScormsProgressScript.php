<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Script;

use Chamilo\CourseBundle\Entity\CLpItemView;

/**
 * Class UserScormsProgressScript.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Script
 */
class UserScormsProgressScript extends BaseScript
{
    public function process()
    {
        $itemsInLp = $this->countItemsInLp();

        foreach ($this->getUsersAndLps() as $lpView) {
            $userId = $lpView['user_id'];
            $lpId = $lpView['lp_id'];
            $cId = $lpView['c_id'];
            $lpViewId = $lpView['iid'];

            $completedItems = $this->countCompletedItems($userId, $lpId, $cId);

            if (empty($completedItems) || empty($itemsInLp[$lpId])) {
                continue;
            }

            if ($completedItems > $itemsInLp[$lpId]) {
                $progress = 100;
            } else {
                $progress = (int) ($completedItems / $itemsInLp[$lpId] * 100);
            }

            \Database::getConnection()->update(
                \Database::get_course_table(TABLE_LP_VIEW),
                ['progress' => $progress],
                ['user_id' => (int) $userId, 'lp_id' => (int) $lpId, 'c_id' => (int) $cId, 'iid' => (int) $lpViewId]
            );

            $this->showMessage("Updated: c_lp_view $lpViewId with progress $progress.");
        }
    }

    /**
     * @return array
     */
    private function countItemsInLp()
    {
        $rows = \Database::getConnection()->createQueryBuilder()
            ->select('lpi.lp_id', 'COUNT(lpi.iid) AS c_lpi')
            ->from(\Database::get_course_table(TABLE_LP_ITEM), 'lpi')
            ->innerJoin('lpi', \Database::get_course_table(TABLE_LP_MAIN), 'lp', 'lpi.lp_id = lp.iid')
            ->where("lpi.item_type = 'sco'")
            ->andWhere('lp.lp_type = 2')
            ->groupBy('lpi.lp_id')
            ->executeQuery()
            ->fetchAllAssociative();

        $data = [];

        foreach ($rows as $row) {
            $data[$row['lp_id']] = $row['c_lpi'];
        }

        return $data;
    }

    /**
     * @return \Generator
     */
    private function getUsersAndLps()
    {
        $qb = \Database::getConnection()->createQueryBuilder()
            ->select('lpv.iid', 'lpv.lp_id', 'lpv.user_id', 'lpv.c_id')
            ->from(\Database::get_course_table(TABLE_LP_VIEW), 'lpv')
            ->innerJoin('lpv', \Database::get_course_table(TABLE_LP_MAIN), 'lp', 'lpv.lp_id = lp.iid')
            ->where('lp.lp_type = 2');

        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            if (!$this->isLoadedUser($row['user_id']) ||
                !$this->isMigratedScorm($row['lp_id'])
            ) {
                continue;
            }

            yield $row;
        }
    }

    /**
     * @param int $userId
     * @param int $lpId
     * @param int $cId
     *
     * @return int
     */
    private function countCompletedItems($userId, $lpId, $cId)
    {
        // c_lp_item_view and c_lp have no c_id any more: the course is the one of the learning path view.
        $result = \Database::getManager()
            ->createQuery(
                'SELECT IDENTITY(lpiv.view) AS lp_view_id, COUNT(lpiv.item) AS c_lpiv
                    FROM '.CLpItemView::class.' lpiv
                    INNER JOIN lpiv.view lpv
                    INNER JOIN lpv.lp lp
                    WHERE lpiv.status = :status
                        AND lpv.user = :userId
                        AND lp.iid = :lpId
                        AND lpv.course = :cId
                        AND lp.lpType = 2
                    GROUP BY lpiv.view, lpiv.item'
            )
            ->setParameter('status', 'completed')
            ->setParameter('userId', (int) $userId)
            ->setParameter('lpId', (int) $lpId)
            ->setParameter('cId', (int) $cId)
            ->getArrayResult()
        ;

        $count = 0;

        foreach ($result as $row) {
            $count += (int) $row['c_lpiv'];
        }

        return $count;
    }
}
