<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * The course user import and export links of the session summary lead to the Vue Users tool of the course in that
 * session; main/user/user_import.php is retired. main/user/user_export.php stays: it is the only export of the users
 * of a whole session (the Users tool works on one course).
 */
final class ResumeSessionCourseUsersLinksTest extends TestCase
{
    public function testTheRetiredImportPageIsGoneAndNothingLinksToIt(): void
    {
        $root = __DIR__.'/../../../';
        $this->assertFileDoesNotExist($root.'public/main/user/user_import.php');

        $source = (string) file_get_contents($root.'public/main/session/resume_session.php');
        $this->assertStringNotContainsString('user/user_import.php', $source);
        $this->assertStringContainsString("CourseManager::getCourseUsersUrl((int) \$courseId, (int) \$sessionId, 'import')", $source);
    }

    public function testTheCourseExportLinkOpensTheUsersToolAndTheSessionExportKeepsItsPage(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/session/resume_session.php');

        $this->assertStringNotContainsString('course_session=', $source);
        $this->assertStringContainsString('CourseManager::getCourseUsersUrl((int) $courseId, (int) $sessionId),', $source);
        $this->assertStringContainsString('user/user_export.php?file_type=csv&session=$sessionId', $source);
    }
}
