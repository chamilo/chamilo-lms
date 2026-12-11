<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;
use Chamilo\PluginBundle\MigrationMoodle\Traits\LearnPathTrait;

/**
 * Class LpDocumentsLoader.
 *
 * Loader to create the items for Chamilo learning paths coming from the list of Moodle lesson pages in a course.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class LessonPagesLoader implements LoaderInterface
{
    use LearnPathTrait;

    /**
     * Load the data and return the ID inserted.
     *
     * @return int
     */
    public function load(array $incomingData)
    {
        $lpId = (int) $incomingData['lp_id'];
        $lp = $this->getLearnPath($lpId, api_get_course_info($incomingData['c_code']));
        $itemId = $lp->add_item(
            $this->getParentItem($lpId, $incomingData['parent']),
            $incomingData['previous'],
            $incomingData['item_type'],
            0,
            $incomingData['title'],
            ''
        );

        return $itemId;
    }
}
