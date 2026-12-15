<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;
use Chamilo\PluginBundle\MigrationMoodle\Traits\LearnPathTrait;

/**
 * Class CourseSectionsLoader.
 *
 * Loader for create a Chamilo learning path coming from a Moodle course section.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class CourseSectionsLoader implements LoaderInterface
{
    use LearnPathTrait;

    private const CREATOR_ID = 1;

    /**
     * Load the data and return the ID inserted.
     *
     * @return int
     */
    public function load(array $incomingData)
    {
        $courseInfo = api_get_course_info($incomingData['course_code']);

        $lpEntity = \learnpath::add_lp(
            $incomingData['course_code'],
            $incomingData['name'],
            '',
            'chamilo',
            'manual'
        );

        $lpId = (int) $lpEntity->getIid();

        $incomingData['description'] = trim($incomingData['description']);

        if (!empty($incomingData['description'])) {
            $lp = $this->getLearnPath($lpId, $courseInfo);
            $folder = $lp->generate_lp_folder($courseInfo, '', self::CREATOR_ID);

            $itemTitle = get_lang('Description');

            $documentId = $lp->create_document(
                $courseInfo,
                $incomingData['description'],
                $itemTitle,
                'html',
                $folder ? (int) $folder->getIid() : 0,
                self::CREATOR_ID
            );
            $lp->add_item($this->getRootItem($lpId), 0, 'document', $documentId, $itemTitle, '');
        }

        return $lpId;
    }
}
