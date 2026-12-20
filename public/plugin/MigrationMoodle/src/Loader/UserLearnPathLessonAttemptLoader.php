<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

/**
 * Class UserLearnPathLessonAttemptLoader.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class UserLearnPathLessonAttemptLoader extends UserLearnPathLessonBranchLoader
{
    /**
     * @throws \Exception
     *
     * @return int
     */
    public function load(array $incomingData)
    {
        $tblLpItemView = \Database::get_course_table(TABLE_LP_ITEM_VIEW);

        $itemViewId = parent::load($incomingData);

        if ((bool) $incomingData['is_correct']) {
            \Database::getConnection()->executeStatement("UPDATE $tblLpItemView SET score = max_score WHERE iid = ?", [(int) $itemViewId]);
        } else {
            \Database::getConnection()->update($tblLpItemView, ['score' => 0], ['iid' => (int) $itemViewId]);
        }

        return $itemViewId;
    }
}
