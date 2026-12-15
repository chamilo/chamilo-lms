<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;
use Chamilo\PluginBundle\MigrationMoodle\Traits\LearnPathTrait;

/**
 * Class CourseModulesLessonLoader.
 *
 * Loader for create and Chamilo learning path section coming from a Moodle course module.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class CourseModulesLessonLoader implements LoaderInterface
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
            $this->getRootItem($lpId),
            0,
            'dir',
            0,
            $incomingData['title'],
            ''
        );

        return $itemId;
    }
}
