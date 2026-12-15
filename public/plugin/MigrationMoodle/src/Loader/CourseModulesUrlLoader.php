<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;
use Chamilo\PluginBundle\MigrationMoodle\Traits\LearnPathTrait;

/**
 * Class CourseModulesUrlLoader.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class CourseModulesUrlLoader implements LoaderInterface
{
    use LearnPathTrait;

    /**
     * {@inheritdoc}
     */
    public function load(array $incomingData)
    {
        $lpId = (int) $incomingData['lp_id'];
        $lp = $this->getLearnPath($lpId, api_get_course_info($incomingData['c_code']));

        return $lp->add_item(
            $this->getRootItem($lpId),
            0,
            'link',
            0,
            $incomingData['title'],
            ''
        );
    }
}
