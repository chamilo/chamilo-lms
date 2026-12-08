<?php

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;

/**
 * Class RoleAssignmentsLoader.
 *
 * Loader to subscribe a Chamilo user in a course according their Moodle role assignment.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class RoleAssignmentsLoader implements LoaderInterface
{
    /**
     * Load the data and return the ID inserted.
     *
     * @return int
     */
    public function load(array $incomingData)
    {
        $courseInfo = api_get_course_info($incomingData['course_code']);

        if (empty($courseInfo)) {
            throw new \Exception("Course ({$incomingData['course_code']}) not found.");
        }

        // The migration must not send an email to each subscribed user, nor leave flash messages in the CLI session.
        $result = \CourseManager::subscribeUser(
            $incomingData['user_id'],
            $courseInfo['real_id'],
            $incomingData['status'],
            0,
            0,
            true,
            ['emails' => false, 'flash' => false]
        );

        return (int) $result;
    }
}
