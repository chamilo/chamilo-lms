<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * legacy-admin-02: course_session_report.php and question_course_report.php used to build their
 * session/course dropdowns from the unscoped SessionManager::get_sessions_list()/CourseManager::get_courses_list()
 * (every session/course on the platform) and, worse, validated access against a DIFFERENT session_id than the
 * one actually used to fetch data (course_session_report.php read $_GET at the top, then resolved the real,
 * possibly different, value from the POSTed form later; question_course_report.php checked the ambient
 * api_get_session_id() while reading course_code as a completely separate, unchecked request parameter).
 *
 * Follow-up: Tracking::isAllowToTrack() deliberately keeps HRM (api_is_drh()) access broad -- other tracking
 * pages narrow it to a specific course/session afterwards (total_time.php's own
 * CourseManager::get_courses_followed_by_hrm() check) -- so both pages wrap it in a local $isSessionTrackable
 * predicate that additionally requires an HRM to actually follow the requested session
 * (SessionManager::getSessionFollowedByDrh()), unless the platform is configured to let HRM see all session
 * content. question_course_report.php does the same for courses picked outside a session
 * (CourseManager::get_courses_followed_by_hrm()).
 *
 * Pins, by source, that: the session/course dropdowns are scoped per-user (including HRM), the gate runs against
 * the SAME session_id used to fetch data and runs AFTER that value is resolved (not before), and
 * question_course_report.php re-validates the selected course against the actual teacher/HRM/session relationship
 * before using it.
 */
final class TrackingSelectorPagesScopingTest extends TestCase
{
    public function testCourseSessionReportScopesTheDropdownAndChecksTheResolvedSessionId(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/tracking/course_session_report.php');
        self::assertNotSame('', $source, 'course_session_report.php is missing');

        self::assertStringContainsString(
            'static fn (array $item): bool => $isSessionTrackable((int) $item[\'id\'])',
            $source,
            'the session dropdown must only list sessions the current user (including HRM) is allowed to track'
        );
        self::assertStringContainsString(
            '[] !== SessionManager::getSessionFollowedByDrh(api_get_user_id(), $id)',
            $source,
            'an HRM must actually follow the session, unless the platform lets HRM see all session content'
        );
        self::assertStringContainsString('if (!$isSessionTrackable($session_id)) {', $source);

        $resolvePos = strpos($source, "\$session_id = (int) \$_REQUEST['session_id'];");
        $checkPos = strpos($source, 'if (!$isSessionTrackable($session_id)) {');
        self::assertIsInt($resolvePos);
        self::assertIsInt($checkPos);
        self::assertGreaterThan(
            $resolvePos,
            $checkPos,
            'isSessionTrackable() must be checked against the session_id actually used to fetch data, after it is resolved'
        );

        $fetchPos = strpos($source, 'SessionManager::get_course_list_by_session_id($session_id);');
        self::assertIsInt($fetchPos);
        self::assertGreaterThan($checkPos, $fetchPos, 'data must only be fetched after the access check');
    }

    public function testQuestionCourseReportScopesCoursesAndSessionsAndRevalidatesTheSelectedCourse(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/tracking/question_course_report.php');
        self::assertNotSame('', $source, 'question_course_report.php is missing');

        self::assertStringContainsString('if (!$isSessionTrackable($session_id)) {', $source);
        self::assertStringContainsString(
            'static fn (array $item): bool => $isSessionTrackable((int) $item[\'id\'])',
            $source,
            'the session dropdown must only list sessions the current user (including HRM) is allowed to track'
        );
        self::assertStringContainsString(
            'CourseManager::get_courses_list_by_user_id(api_get_user_id())',
            $source,
            'outside a session, a plain teacher\'s course dropdown must be scoped to courses they teach'
        );
        self::assertStringContainsString(
            'CourseManager::get_courses_followed_by_hrm(api_get_user_id())',
            $source,
            'outside a session, an HRM\'s course dropdown must be scoped to courses they follow'
        );
        self::assertStringContainsString(
            'CourseManager::isCourseTeacher(api_get_user_id(), $courseId)',
            $source,
            'the selected course must be re-validated against the actual teacher relationship'
        );
        self::assertStringContainsString(
            'in_array((string) $course_code, $hrmCourseCodeList, true)',
            $source,
            'the selected course must be re-validated against the HRM-followed course list too'
        );

        $resolvePos = strpos($source, "\$session_id = isset(\$_REQUEST['session_id'])");
        $checkPos = strpos($source, 'if (!$isSessionTrackable($session_id)) {');
        $courseCheckPos = strpos($source, 'CourseManager::isCourseTeacher(api_get_user_id(), $courseId)');
        $courseInfoPos = strpos($source, '$course_info = api_get_course_info($course_code);');
        self::assertIsInt($resolvePos);
        self::assertIsInt($checkPos);
        self::assertIsInt($courseCheckPos);
        self::assertIsInt($courseInfoPos);
        self::assertGreaterThan($resolvePos, $checkPos, 'isSessionTrackable() must run after session_id is resolved');
        self::assertGreaterThan(
            $courseInfoPos,
            $courseCheckPos,
            'the course ownership check must run after the requested course is resolved, before it is used'
        );
    }
}
