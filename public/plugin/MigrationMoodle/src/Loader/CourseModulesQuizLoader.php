<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;
use Chamilo\PluginBundle\MigrationMoodle\Traits\LearnPathTrait;

/**
 * Class CourseModulesQuizLoader.
 *
 * Loader for create a Chamilo learning path item (quiz type) coming from transformed data of Moodle course quiz module.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class CourseModulesQuizLoader implements LoaderInterface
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

        return $lp->add_item(
            $this->getRootItem($lpId),
            0,
            'quiz',
            0,
            $incomingData['title'],
            ''
        );
    }
}
