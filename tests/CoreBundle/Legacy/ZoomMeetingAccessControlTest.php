<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Deleting a Zoom meeting needs a CSRF token and a meeting of the course, session and group being browsed.
 */
final class ZoomMeetingAccessControlTest extends TestCase
{
    public function testDeletingAMeetingNeedsATokenAndTheRightContext(): void
    {
        $dir = __DIR__.'/../../../public/plugin/Zoom/';
        $source = (string) file_get_contents($dir.'start.php');

        $this->assertStringContainsString("Security::check_token('post')", $source);
        $this->assertStringContainsString('$plugin->meetingMatchesCurrentCourseContext($meeting)', $source);
        $this->assertStringContainsString('name="sec_token" value="{{ sec_token }}"', (string) file_get_contents($dir.'view/start.tpl'));
    }
}
