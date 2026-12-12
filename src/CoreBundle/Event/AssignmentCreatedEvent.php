<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Event;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CStudentPublication;

/**
 * Dispatched once a teacher has created a new assignment (not a learner submission).
 */
class AssignmentCreatedEvent extends AbstractEvent
{
    public function getAssignment(): ?CStudentPublication
    {
        return $this->data['assignment'] ?? null;
    }

    public function getCourse(): ?Course
    {
        return $this->data['course'] ?? null;
    }

    public function getSession(): ?Session
    {
        return $this->data['session'] ?? null;
    }

    public function getGroup(): ?CGroup
    {
        return $this->data['group'] ?? null;
    }
}
