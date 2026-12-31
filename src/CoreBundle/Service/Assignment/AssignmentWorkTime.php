<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Assignment;

use Chamilo\CoreBundle\Service\GlobalReporting\LearnerWorkTime;
use Chamilo\CourseBundle\Entity\CAssignment;

/**
 * With work.considered_working_time, the time that an assignment is worth is added to the time of the learner in the
 * course with the first submission, and removed with the last one.
 */
final readonly class AssignmentWorkTime
{
    public function __construct(
        private LearnerWorkTime $learnerWorkTime,
        private AssignmentSubmissionLimit $submissionLimit,
    ) {}

    public function addWithSubmission(CAssignment $submission): void
    {
        $assignment = $submission->getPublicationParent();
        if (null !== $assignment && 1 === $this->submissionLimit->count($assignment, (int) $submission->getUser()->getId())) {
            $this->change(true, $submission);
        }
    }

    /**
     * To be called before deleting them.
     *
     * @param iterable<CAssignment> $submissions
     */
    public function removeWithSubmissions(iterable $submissions): void
    {
        $groups = [];
        foreach ($submissions as $submission) {
            // The ones already deleted are not counted.
            if ('file' === $submission->getFiletype() && null !== $submission->getPublicationParent() && \in_array($submission->getActive(), [0, 1], true)) {
                $groups[$submission->getPublicationParent()->getIid().'-'.$submission->getUser()->getId()][] = $submission;
            }
        }

        foreach ($groups as $group) {
            $assignment = $group[0]->getPublicationParent();
            if (null !== $assignment && \count($group) >= $this->submissionLimit->count($assignment, (int) $group[0]->getUser()->getId())) {
                $this->change(false, $group[0]);
            }
        }
    }

    private function change(bool $add, CAssignment $submission): void
    {
        $link = $submission->getFirstResourceLink();
        $courseId = (int) $link?->getCourse()?->getId();
        if ($courseId > 0) {
            $this->learnerWorkTime->change(
                $add,
                (int) $submission->getPublicationParent()?->getIid(),
                (int) $submission->getUser()->getId(),
                $courseId,
                (int) $link?->getSession()?->getId(),
            );
        }
    }
}
