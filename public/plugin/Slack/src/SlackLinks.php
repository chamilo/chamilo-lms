<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\Slack;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CGroup;

/**
 * Absolute links back to the Chamilo tools, built from IDs only.
 */
class SlackLinks
{
    public static function course(Course $course, ?Session $session = null): string
    {
        return self::base().'course/'.(int) $course->getId().'/home?'.self::context($course, $session);
    }

    public static function announcements(Course $course, ?Session $session = null): string
    {
        return self::base().'resources/announcement/'.self::courseNodeId($course).'/?'.self::context($course, $session);
    }

    public static function assignment(int $assignmentId, Course $course, ?Session $session = null, ?CGroup $group = null): string
    {
        return self::base().'resources/assignment/'.self::courseNodeId($course).'/submission/'.$assignmentId
            .'?'.self::context($course, $session, $group);
    }

    public static function forumThread(int $forumId, int $threadId, Course $course, ?Session $session = null): string
    {
        return self::base().'resources/forum/'.self::courseNodeId($course).'/forum/'.$forumId.'/thread/'.$threadId
            .'?'.self::context($course, $session);
    }

    private static function base(): string
    {
        $base = (string) api_get_path(WEB_PATH);
        // Outside a web request (cron), fall back to the access URL's own address.
        if (!str_starts_with($base, 'http')) {
            $base = (string) Container::getAccessUrlUtil()->getCurrent()?->getUrl();
        }

        return rtrim($base, '/').'/';
    }

    private static function courseNodeId(Course $course): int
    {
        return (int) $course->getResourceNode()?->getId();
    }

    private static function context(Course $course, ?Session $session, ?CGroup $group = null): string
    {
        return http_build_query([
            'cid' => (int) $course->getId(),
            'sid' => (int) $session?->getId(),
            'gid' => (int) $group?->getIid(),
        ]);
    }
}
