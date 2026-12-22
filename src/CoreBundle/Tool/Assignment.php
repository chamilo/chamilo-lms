<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Tool;

use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentComment;
use Chamilo\CourseBundle\Entity\CAssignmentCorrection;
use Chamilo\CourseBundle\Entity\CAssignmentSettings;

class Assignment extends AbstractTool implements ToolInterface
{
    private static bool $legacyNames = false;

    /**
     * Only for the migrations: until the database is renamed, the tool and its types keep the names they had before
     * 3.1. Creating them with the current names would duplicate the tool.
     */
    public static function useLegacyNames(bool $legacyNames): void
    {
        self::$legacyNames = $legacyNames;
    }

    public function getTitle(): string
    {
        return self::$legacyNames ? 'student_publication' : 'assignment';
    }

    public function getTitleToShow(): string
    {
        return 'Assignments';
    }

    public function getLink(): string
    {
        return '/resources/assignment/:nodeId';
    }

    public function getIcon(): string
    {
        return 'mdi-inbox-full';
    }

    public function getCategory(): string
    {
        return 'interaction';
    }

    public function getResourceTypes(): ?array
    {
        if (self::$legacyNames) {
            return [
                'student_publications' => CAssignment::class,
                'student_publications_assignments' => CAssignmentSettings::class,
                'student_publications_comments' => CAssignmentComment::class,
                'student_publications_corrections' => CAssignmentCorrection::class,
            ];
        }

        return [
            'assignments' => CAssignment::class,
            'assignments_settings' => CAssignmentSettings::class,
            'assignments_comments' => CAssignmentComment::class,
            'assignments_corrections' => CAssignmentCorrection::class,
        ];
    }
}
