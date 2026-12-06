<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Assignment;

use Chamilo\CoreBundle\Service\Assignment\AssignmentSubmissionLimit;
use PHPUnit\Framework\TestCase;

final class AssignmentSubmissionLimitTest extends TestCase
{
    public function testAssignmentLimitIsUsedWhenPlatformDoesNotRequireSingleSubmission(): void
    {
        self::assertSame(0, AssignmentSubmissionLimit::effectiveLimit(0, false));
        self::assertSame(3, AssignmentSubmissionLimit::effectiveLimit(3, false));
    }

    public function testGlobalSingleSubmissionSettingCannotBeRelaxedByAssignment(): void
    {
        self::assertSame(1, AssignmentSubmissionLimit::effectiveLimit(0, true));
        self::assertSame(1, AssignmentSubmissionLimit::effectiveLimit(3, true));
    }
}
