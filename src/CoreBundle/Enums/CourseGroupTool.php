<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Enums;

use Chamilo\CourseBundle\Entity\CGroup;

/**
 * The course tools a group has its own state for, keyed by the tool title (Tool::getTitle()).
 */
enum CourseGroupTool: string
{
    case FORUM = 'forum';
    case DOCUMENTS = 'document';
    case CALENDAR = 'agenda';
    case ANNOUNCEMENTS = 'announcement';
    case WORK = 'student_publication';
    case WIKI = 'wiki';
    case CHAT = 'chat';

    /**
     * One of the CGroup::TOOL_* states.
     */
    public function stateIn(CGroup $group): int
    {
        return match ($this) {
            self::FORUM => $group->getForumState(),
            self::DOCUMENTS => $group->getDocState(),
            self::CALENDAR => $group->getCalendarState(),
            self::ANNOUNCEMENTS => $group->getAnnouncementsState(),
            self::WORK => $group->getWorkState(),
            self::WIKI => $group->getWikiState(),
            self::CHAT => $group->getChatState(),
        };
    }
}
