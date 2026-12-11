<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;
use Chamilo\PluginBundle\MigrationMoodle\Traits\LearnPathTrait;

/**
 * Class LessonPagesLoader.
 *
 * Loader for create a HTML document with the transformed data coming from a Moodle lesson page.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class LessonPagesDocumentLoader implements LoaderInterface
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
        $courseInfo = api_get_course_info_by_id($incomingData['c_id']);

        $lp = $this->getLearnPath((int) $incomingData['lp_id'], $courseInfo);

        $folder = $lp->generate_lp_folder($courseInfo, '', self::CREATOR_ID);

        $docId = $lp->create_document(
            $courseInfo,
            $incomingData['item_content'],
            $incomingData['item_title'],
            'html',
            $folder ? (int) $folder->getIid() : 0,
            self::CREATOR_ID
        );

        \Database::getConnection()->update(
            \Database::get_course_table(TABLE_LP_ITEM),
            ['path' => (string) $docId],
            ['iid' => (int) $incomingData['item_id']]
        );

        return $docId;
    }
}
