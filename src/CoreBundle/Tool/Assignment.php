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
    public function getTitle(): string
    {
        return 'student_publication';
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
        return [
            'student_publications' => CAssignment::class,
            'student_publications_assignments' => CAssignmentSettings::class,
            'student_publications_comments' => CAssignmentComment::class,
            'student_publications_corrections' => CAssignmentCorrection::class,
        ];
    }
}
