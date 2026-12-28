<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\PluginBundle\Zoom\Meeting;
use ZoomPlugin;

/**
 * ZoomPlugin::userIsConferenceManager() used to grant manager status to ANY coach
 * (api_is_coach(), which reflects the CURRENT session context, not this meeting) or platform
 * admin for EVERY meeting, including personal/global (courseless) ones unrelated to that
 * session. Combined with join_meeting.php/meeting.php/activity.php only filling in cid/sid/gid
 * when the request did not already supply them, a caller could also make a COURSE meeting get
 * checked against a course they themselves control instead of the meeting's own course -
 * joining/managing/deleting a meeting that belongs to a different course entirely.
 *
 * The courseless-meeting branch needs no course/session bootstrap, so it is practical to drive
 * directly below. The context-forcing fix in the three entry points, the removed enumerable
 * find()-by-local-id fallback and the delete CSRF/course-match guard rely on the full legacy
 * cidReq bootstrap (global.inc.php) a kernel test cannot drive without dispatching a real HTTP
 * request, so they are pinned at source level - the same technique
 * GradingElectronicAccessControlTest::testIsAllowedNoLongerFallsBackToGlobalTeacherOrTutorStatus()
 * uses for this kind of guard.
 */
final class ZoomMeetingAccessControlTest extends PluginCharacterizationTestCase
{
    private const JOIN_MEETING_FILE = __DIR__.'/../../../public/plugin/Zoom/join_meeting.php';
    private const MEETING_FILE = __DIR__.'/../../../public/plugin/Zoom/meeting.php';
    private const ACTIVITY_FILE = __DIR__.'/../../../public/plugin/Zoom/activity.php';
    private const START_FILE = __DIR__.'/../../../public/plugin/Zoom/start.php';
    private const PLUGIN_FILE = __DIR__.'/../../../public/plugin/Zoom/lib/ZoomPlugin.php';

    public function testPlatformAdminManagesAnyMeetingRegardlessOfOwnership(): void
    {
        $this->loginAs(1); // fixture admin

        $meeting = new Meeting();

        $this->assertTrue(ZoomPlugin::create()->userIsConferenceManager($meeting));
    }

    public function testOwnerManagesTheirOwnCourselessMeeting(): void
    {
        $ownerId = $this->rawUser('zoom_owner');
        $owner = $this->findUser($ownerId);
        $meeting = (new Meeting())->setUser($owner);

        $this->loginAs($ownerId);

        $this->assertTrue(ZoomPlugin::create()->userIsConferenceManager($meeting));
    }

    public function testPlainUserCannotManageSomeoneElsesCourselessMeeting(): void
    {
        $ownerId = $this->rawUser('zoom_owner2');
        $owner = $this->findUser($ownerId);
        $meeting = (new Meeting())->setUser($owner);

        $otherId = $this->rawUser('zoom_other');
        $this->loginAs($otherId);

        $this->assertFalse(ZoomPlugin::create()->userIsConferenceManager($meeting));
    }

    public function testGlobalMeetingHasNoOwnerSoOnlyAnAdminManagesIt(): void
    {
        $userId = $this->rawUser('zoom_bystander');
        $this->loginAs($userId);

        $meeting = new Meeting(); // no user, no course: isGlobalMeeting()

        $this->assertFalse(ZoomPlugin::create()->userIsConferenceManager($meeting));
    }

    public function testUserIsConferenceManagerNoLongerGrantsCourselessAccessViaTheGenericCoachCheck(): void
    {
        $source = $this->extractFunction(self::PLUGIN_FILE, 'userIsConferenceManager');

        $this->assertStringNotContainsString(
            'api_is_coach() || api_is_platform_admin()',
            $source,
            'the removed top-level check: api_is_coach() reflects the CURRENT session context, unrelated to a courseless meeting'
        );
        $this->assertStringContainsString('isUserMeeting()', $source);
    }

    public function testCourseContextIsAlwaysForcedFromTheMeetingInEveryEntryPoint(): void
    {
        foreach ([self::JOIN_MEETING_FILE, self::MEETING_FILE, self::ACTIVITY_FILE] as $file) {
            $source = $this->extractFunction($file, 'zoom_plugin_restore_course_context');

            $this->assertStringNotContainsString(
                "isset(\$_REQUEST['cid'])",
                $source,
                $file.': cid/sid/gid must always be overwritten from the meeting, never only when the request happens to be missing them'
            );
            $this->assertStringContainsString("\$_GET['cid'] = \$course->getId();", $source);
        }
    }

    public function testJoinMeetingNoLongerFallsBackToTheEnumerableLocalId(): void
    {
        $source = (string) file_get_contents(self::JOIN_MEETING_FILE);

        $this->assertStringNotContainsString(
            'getMeetingRepository()->find($meetingId)',
            $source,
            'the removed enumerable fallback: a meeting must only be looked up by its Zoom meetingId, never by the local sequential id'
        );
    }

    public function testActivityPageChecksTheManagerRoleOnlyAfterForcingTheMeetingsOwnCourseContext(): void
    {
        $source = (string) file_get_contents(self::ACTIVITY_FILE);

        $restorePos = strpos($source, 'zoom_plugin_restore_course_context($meeting)', strpos($source, 'isCourseMeeting()') ?: 0);
        $managerPos = strpos($source, 'userIsConferenceManager($meeting)', false !== $restorePos ? $restorePos : 0);

        $this->assertNotFalse($restorePos, 'zoom_plugin_restore_course_context() call not found');
        $this->assertNotFalse($managerPos, 'userIsConferenceManager() call not found');
        $this->assertGreaterThan(
            $restorePos,
            $managerPos,
            'activity.php must force the meeting\'s own course context before checking userIsConferenceManager(), not after'
        );
    }

    public function testStartPhpDeleteRequiresTheMeetingsOwnCourseAndAValidCsrfToken(): void
    {
        $source = (string) file_get_contents(self::START_FILE);

        $this->assertStringContainsString('$meeting->getCourse()->getId() === $course->getId()', $source);
        $this->assertStringContainsString("Security::check_token('get')", $source);
    }

    private function findUser(int $id): User
    {
        /** @var User $user */
        $user = self::getContainer()->get('doctrine')->getRepository(User::class)->find($id);

        return $user;
    }

    private function extractFunction(string $file, string $functionName): string
    {
        $source = (string) file_get_contents($file);
        $start = strpos($source, 'function '.$functionName);
        $this->assertNotFalse($start, $functionName.' not found in '.$file);

        $braceOpen = strpos($source, '{', $start);
        $depth = 0;
        $end = $braceOpen;
        for ($i = $braceOpen, $len = \strlen($source); $i < $len; ++$i) {
            if ('{' === $source[$i]) {
                ++$depth;
            } elseif ('}' === $source[$i]) {
                --$depth;
                if (0 === $depth) {
                    $end = $i;
                    break;
                }
            }
        }

        return substr($source, $start, $end - $start + 1);
    }
}
