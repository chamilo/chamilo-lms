<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;

/**
 * Class TrackCourseAccessLoader.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class TrackCourseAccessLoader implements LoaderInterface
{
    /**
     * {@inheritdoc}
     */
    public function load(array $incomingData)
    {
        list($userId, $cId, $loginCourseDate, $ip, $sessionId) = array_values($incomingData);

        $sessionLifetime = api_get_configuration_value('session_lifetime');
        // Same default as Event::courseLogout(): the setting may be missing, and a huge one makes the visits last for days.
        if (empty($sessionLifetime) || $sessionLifetime > 86400) {
            $sessionLifetime = 3600;
        }

        /** @var \DateTime $time */
        $time = clone $loginCourseDate;
        $time->modify("-$sessionLifetime seconds");

        $time = $time->format('Y-m-d H:i:s');
        $loginCourseDate = $loginCourseDate->format('Y-m-d H:i:s');

        $tableCourseAccess = \Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);

        $connection = \Database::getConnection();
        $row = $connection->createQueryBuilder()
            ->select('course_access_id')
            ->from($tableCourseAccess)
            ->where('user_id = :user')
            ->andWhere('c_id = :course')
            ->andWhere('session_id = :session')
            ->andWhere('login_course_date > :since')
            ->orderBy('login_course_date', 'DESC')
            ->setMaxResults(1)
            ->setParameter('user', (int) $userId)
            ->setParameter('course', (int) $cId)
            ->setParameter('session', (int) $sessionId)
            ->setParameter('since', $time)
            ->executeQuery()
            ->fetchAssociative();

        if (false !== $row) {
            $connection->executeStatement(
                "UPDATE $tableCourseAccess SET logout_course_date = ?, counter = counter + 1 WHERE course_access_id = ?",
                [$loginCourseDate, (int) $row['course_access_id']]
            );

            return $row['course_access_id'];
        }

        return \Database::insert(
            $tableCourseAccess,
            [
                'c_id' => $cId,
                'user_ip' => $ip,
                'user_id' => $userId,
                'login_course_date' => $loginCourseDate,
                'logout_course_date' => $loginCourseDate,
                'counter' => 1,
                'session_id' => $sessionId,
            ]
        );
    }
}
