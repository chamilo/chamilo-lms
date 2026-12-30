<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\CourseGroup;

use Chamilo\CourseBundle\Entity\CGroup;

/**
 * What a group and its category have in common: the category gives its own to its groups.
 *
 * The tool states are the CGroup::TOOL_* constants.
 */
final readonly class CourseGroupSettings
{
    public function __construct(
        public int $docState = CGroup::TOOL_PUBLIC,
        public int $workState = CGroup::TOOL_PUBLIC,
        public int $calendarState = CGroup::TOOL_PUBLIC,
        public int $announcementsState = CGroup::TOOL_PUBLIC,
        public int $forumState = CGroup::TOOL_PUBLIC,
        public int $wikiState = CGroup::TOOL_PUBLIC,
        public int $chatState = CGroup::TOOL_PUBLIC,
        public bool $selfRegistrationAllowed = false,
        public bool $selfUnregistrationAllowed = false,
        public int $maxStudent = 8,
        public int $documentAccess = 0,
    ) {}
}
