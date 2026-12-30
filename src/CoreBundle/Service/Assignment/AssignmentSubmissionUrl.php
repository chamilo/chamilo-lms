<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Assignment;

/**
 * Address of the page of an assignment with one of its submissions open.
 */
final class AssignmentSubmissionUrl
{
    public static function create(
        int $courseNodeId,
        int $assignmentId,
        int $submissionId,
        int $courseId,
        int $sessionId = 0,
        int $groupId = 0,
    ): string {
        return '/resources/assignment/'.$courseNodeId.'/submission/'.$assignmentId.'?'.http_build_query([
            'cid' => $courseId,
            'sid' => $sessionId,
            'gid' => $groupId,
            'submission' => $submissionId,
        ]);
    }
}
