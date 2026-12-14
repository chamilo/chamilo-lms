<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;
use Chamilo\PluginBundle\MigrationMoodle\Traits\FileFinderTrait;

/**
 * Class CourseFilesLoader.
 *
 * Loader to create the files needed for Chamilo course documents coming from the files in Moodle course.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class CourseFilesLoader implements LoaderInterface
{
    use FileFinderTrait;

    /**
     * Load the data and return the ID inserted.
     *
     * @throws \Exception
     *
     * @return int
     */
    public function load(array $incomingData)
    {
        $userId = 1;
        $courseInfo = api_get_course_info_by_id($incomingData['course']);

        $filePath = $this->findFilePath($incomingData['contenthash']);

        // The file is copied: the Moodle data stays as it was.
        $document = \DocumentManager::addDocument(
            $courseInfo,
            null,
            'file',
            $incomingData['filesize'],
            $incomingData['filename'],
            '',
            0,
            null,
            0,
            0,
            $userId,
            false,
            '',
            0,
            $filePath
        );

        if (!$document) {
            throw new \Exception("The file \"{$incomingData['filename']}\" could not be stored in the course.");
        }

        return $document->getIid();
    }
}
