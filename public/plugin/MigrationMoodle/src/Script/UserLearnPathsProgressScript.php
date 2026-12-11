<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Script;

use Chamilo\CourseBundle\Entity\CLpItemView;

/**
 * Class UserLearnPathsProgressScript.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Script
 */
class UserLearnPathsProgressScript extends BaseScript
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

            $progress = (int) ($completedItems / $itemsInLp[$lpId] * 100);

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
            ->where("lpi.item_type != 'dir'")
            ->andWhere('lp.lp_type = 1')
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
            ->innerJoin('lpv', 'plugin_migrationmoodle_item', 'pmi', 'pmi.loaded_id = lpv.user_id')
            ->innerJoin('pmi', 'plugin_migrationmoodle_task', 'pmt', 'pmi.task_id = pmt.id')
            ->where('lp.lp_type = 1')
            ->andWhere("pmt.name = 'users_task'");

        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            if (!$this->isLoadedUser($row['user_id']) ||
                !$this->isMigratedLearningPath($row['lp_id'])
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
                        AND lp.lpType = 1
                    GROUP BY lpiv.view'
            )
            ->setParameter('status', 'completed')
            ->setParameter('userId', (int) $userId)
            ->setParameter('lpId', (int) $lpId)
            ->setParameter('cId', (int) $cId)
            ->getArrayResult()
        ;

        $row = $result[0] ?? null;

        if (empty($row) || empty($row['c_lpiv'])) {
            return 0;
        }

        return $row['c_lpiv'];
    }
}
