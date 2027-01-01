<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Pins, by source, the per-student authorization of myspace.ajax.php's lp_global_report: the file-wide
 * gate lets every teacher in, so the action must re-check the specific student.
 */
final class SessionGeneralCoachTrackingAccessTest extends TestCase
{
    public function testLpGlobalReportIsScopedToItsOwnStudent(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/myspace.ajax.php');
        foreach ([
            "case 'lp_global_report':",
            '!api_is_platform_admin(true, true)',
            '&& $userId !== (int) api_get_user_id()',
            '&& !Tracking::is_allowed_to_coach_student(api_get_user_id(), $userId)',
        ] as $needle) {
            $this->assertStringContainsString($needle, $source);
        }
    }
}
