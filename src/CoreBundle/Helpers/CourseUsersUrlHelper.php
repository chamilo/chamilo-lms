<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;

/**
 * Addresses of the pages of the users of a course.
 */
final class CourseUsersUrlHelper
{
    /**
     * @param string                    $page  empty for the list of users, or the name of another page: "classes", "import"...
     * @param array<string, int|string> $query parameters to add
     */
    public function getUrl(Course $course, int $sessionId = 0, string $page = '', array $query = []): string
    {
        $query = http_build_query(['cid' => $course->getId()] + ($sessionId > 0 ? ['sid' => $sessionId] : []) + $query);
        if ($course->hasResourceNode()) {
            return api_get_path(WEB_PATH).'resources/course-users/'.$course->getResourceNode()->getId().'/'.$page.'?'.$query;
        }

        return api_get_path(WEB_PATH).'course/'.$course->getId().'/home?'.$query;
    }
}
