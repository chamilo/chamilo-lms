<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\PluginBundle\Zoom\Meeting;
use ChamiloSession;
use ZoomPlugin;

/**
 * ZoomPlugin::userIsConferenceManager() used to grant manager status to ANY coach/admin of
 * whatever course the current request happens to be browsing (api_is_coach()/
 * api_is_course_admin() with no explicit course/session, i.e. the AMBIENT context), not the
 * MEETING's OWN course/session. That ambient context is resolved exactly once, from the
 * ORIGINAL request's cid/sid, by the legacy global.inc.php bootstrap that already runs before
 * join_meeting.php/meeting.php/activity.php's own code - so a caller supplying their OWN course
 * as cid made every later check (userIsConferenceManager(), the subscription check inside
 * getCourseMeetingParticipantJoinUrl()) evaluate against THEIR course, never the meeting's. A
 * teacher of course B could manage/join a meeting that belongs to course A merely by requesting
 * it with cid=B: mutating $_GET/$_REQUEST afterwards (the first attempt at fixing this) has no
 * effect, because api_get_course_int_id()/api_get_session_id() read a session key the bootstrap
 * already set, not $_GET, at call time.
 *
 * The fix makes every authorization decision explicit, against $meeting->getCourse()/
 * getSession(), never ambient globals: ZoomPlugin::userIsConferenceManager() and
 * getCourseMeetingParticipantJoinUrl() now do this directly, and the three entry points share
 * ZoomPlugin::getMeetingContextQuery()/ambientContextMatchesMeeting() for their own defense in
 * depth (refusing a request whose ambient context disagrees with the meeting's own) instead of
 * each keeping local, $_GET-mutating logic.
 *
 * The functional tests below need no HTTP bootstrap (userIsConferenceManager() takes the
 * meeting/course/session as plain entities), so the core cross-course scenario is driven for
 * real. The context-sharing across the three entry points is pinned at source level, the same
 * technique GradingElectronicAccessControlTest uses for guards a kernel test cannot otherwise
 * drive without dispatching a real HTTP request.
 */
final class ZoomMeetingAccessControlTest extends PluginCharacterizationTestCase
{
    private const JOIN_MEETING_FILE = __DIR__.'/../../../public/plugin/Zoom/join_meeting.php';
    private const MEETING_FILE = __DIR__.'/../../../public/plugin/Zoom/meeting.php';
    private const ACTIVITY_FILE = __DIR__.'/../../../public/plugin/Zoom/activity.php';
    private const START_FILE = __DIR__.'/../../../public/plugin/Zoom/start.php';
    private const PLUGIN_FILE = __DIR__.'/../../../public/plugin/Zoom/lib/ZoomPlugin.php';

    private int $seq = 0;

    protected function tearDown(): void
    {
        ChamiloSession::erase('_real_cid');
        ChamiloSession::erase('sid');
        ChamiloSession::erase('gid');
        parent::tearDown();
    }

    public function testPlatformAdminManagesAnyMeetingRegardlessOfOwnership(): void
    {
        $this->loginAs(1); // fixture admin

        $this->assertTrue(ZoomPlugin::create()->userIsConferenceManager(new Meeting()));
    }

    public function testOwnerManagesTheirOwnCourselessMeeting(): void
    {
        $ownerId = $this->rawUser('zoom_owner');
        $meeting = (new Meeting())->setUser($this->findUser($ownerId));

        $this->loginAs($ownerId);

        $this->assertTrue(ZoomPlugin::create()->userIsConferenceManager($meeting));
    }

    public function testPlainUserCannotManageSomeoneElsesCourselessMeeting(): void
    {
        $ownerId = $this->rawUser('zoom_owner2');
        $meeting = (new Meeting())->setUser($this->findUser($ownerId));

        $this->loginAs($this->rawUser('zoom_other'));

        $this->assertFalse(ZoomPlugin::create()->userIsConferenceManager($meeting));
    }

    public function testGlobalMeetingHasNoOwnerSoOnlyAnAdminManagesIt(): void
    {
        $this->loginAs($this->rawUser('zoom_bystander'));

        $meeting = new Meeting(); // no user, no course: isGlobalMeeting()

        $this->assertFalse(ZoomPlugin::create()->userIsConferenceManager($meeting));
    }

    public function testTeacherOfTheMeetingsOwnCourseManagesIt(): void
    {
        $courseA = $this->createRawCourse();
        $teacherId = $this->rawUser('zoom_teacher_a');
        $this->courseUser($courseA, $teacherId, 1); // 1 = COURSEMANAGER

        $meeting = (new Meeting())->setCourse($this->findCourse($courseA));

        $this->loginAs($teacherId);

        $this->assertTrue(
            ZoomPlugin::create()->userIsConferenceManager($meeting),
            'a teacher of the meeting\'s own course must manage it'
        );
    }

    public function testTeacherOfADifferentCourseCannotManageTheMeeting(): void
    {
        $courseA = $this->createRawCourse();
        $courseB = $this->createRawCourse();
        $teacherOfB = $this->rawUser('zoom_teacher_b');
        $this->courseUser($courseB, $teacherOfB, 1); // teacher of B only, not A

        $meeting = (new Meeting())->setCourse($this->findCourse($courseA));

        $this->loginAs($teacherOfB);

        $this->assertFalse(
            ZoomPlugin::create()->userIsConferenceManager($meeting),
            'a teacher of course B must never manage a meeting that belongs to course A'
        );
    }

    public function testStudentOfTheMeetingsOwnCourseCannotManageIt(): void
    {
        $courseA = $this->createRawCourse();
        $studentId = $this->rawUser('zoom_student_a');
        $this->courseUser($courseA, $studentId, 5); // 5 = STUDENT

        $meeting = (new Meeting())->setCourse($this->findCourse($courseA));

        $this->loginAs($studentId);

        $this->assertFalse(ZoomPlugin::create()->userIsConferenceManager($meeting));
    }

    public function testGeneralCoachOfAnUnrelatedSessionCannotManageANonSessionMeetingOfTheCourse(): void
    {
        $courseA = $this->createRawCourse();
        $unrelatedSession = $this->createRawSession();
        $coachId = $this->rawUser('zoom_coach_unrelated');
        $this->sessionUser($unrelatedSession, $coachId, SessionEntity::GENERAL_COACH);

        // A plain (non-session) course meeting: isCourseMeeting() but getSession() === null.
        $meeting = (new Meeting())->setCourse($this->findCourse($courseA));

        $this->loginAs($coachId);

        $this->assertFalse(
            ZoomPlugin::create()->userIsConferenceManager($meeting),
            'being a general coach of a session that has nothing to do with this course/meeting must not grant access'
        );
    }

    public function testCoachOfTheMeetingsOwnSessionManagesIt(): void
    {
        $courseA = $this->createRawCourse();
        $sessionX = $this->createRawSession();
        $coachId = $this->rawUser('zoom_coach_own');
        $this->sessionCourseUser($sessionX, $courseA, $coachId, SessionEntity::COURSE_COACH);

        $meeting = (new Meeting())
            ->setCourse($this->findCourse($courseA))
            ->setSession($this->findSession($sessionX))
        ;

        $this->loginAs($coachId);

        $this->assertTrue(ZoomPlugin::create()->userIsConferenceManager($meeting));
    }

    public function testAmbientContextMatchesMeetingComparesResolvedContextNotRawRequestStrings(): void
    {
        $courseA = $this->createRawCourse();
        $courseB = $this->createRawCourse();
        $meeting = (new Meeting())->setCourse($this->findCourse($courseA));

        ChamiloSession::write('_real_cid', $courseA);
        ChamiloSession::write('sid', 0);
        ChamiloSession::write('gid', 0);
        $this->assertTrue(ZoomPlugin::create()->ambientContextMatchesMeeting($meeting));

        ChamiloSession::write('_real_cid', $courseB);
        $this->assertFalse(
            ZoomPlugin::create()->ambientContextMatchesMeeting($meeting),
            'the ambient course must be compared against the meeting\'s own, resolved value - not a raw request string'
        );
    }

    public function testUserIsConferenceManagerNoLongerUsesAmbientCourseOrCoachDefaults(): void
    {
        $source = $this->extractFunction(self::PLUGIN_FILE, 'userIsConferenceManager');

        $this->assertStringNotContainsString('api_is_coach() || api_is_platform_admin()', $source);
        $this->assertStringNotContainsString(
            'api_get_course_id() && (api_is_coach() || api_is_course_admin())',
            $source,
            'the removed ambient-only check: these read whatever course the request happens to be browsing, not the meeting\'s own'
        );
        $this->assertStringContainsString('CourseManager::isCourseTeacher', $source);
        $this->assertStringContainsString('api_is_coach(', $source);
    }

    public function testEveryEntryPointSharesTheSamePluginMethodsInsteadOfLocalGetMutation(): void
    {
        foreach ([self::JOIN_MEETING_FILE, self::MEETING_FILE, self::ACTIVITY_FILE] as $file) {
            $source = (string) file_get_contents($file);

            $this->assertStringNotContainsString(
                'zoom_plugin_restore_course_context',
                $source,
                $file.': must no longer mutate $_GET/$_REQUEST to "restore" context - it has no effect on the'
                .' ambient context the legacy bootstrap already resolved from the original request'
            );
            $this->assertStringContainsString('$plugin->getMeetingContextQuery($meeting)', $source);
            $this->assertStringContainsString('$plugin->ambientContextMatchesMeeting($meeting)', $source);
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

    public function testActivityPageChecksTheManagerRoleOnlyAfterTheAmbientContextGuard(): void
    {
        $source = (string) file_get_contents(self::ACTIVITY_FILE);

        $guardPos = strpos($source, 'ambientContextMatchesMeeting($meeting)');
        $managerPos = strpos($source, 'userIsConferenceManager($meeting)', false !== $guardPos ? $guardPos : 0);

        $this->assertNotFalse($guardPos, 'ambientContextMatchesMeeting() call not found');
        $this->assertNotFalse($managerPos, 'userIsConferenceManager() call not found');
        $this->assertGreaterThan($guardPos, $managerPos, 'activity.php must run the ambient-context guard before checking userIsConferenceManager()');
    }

    public function testStartPhpDeleteRequiresTheMeetingsOwnCourseAndAValidCsrfToken(): void
    {
        $source = (string) file_get_contents(self::START_FILE);

        $this->assertStringContainsString('$meeting->getCourse()->getId() === $course->getId()', $source);
        $this->assertStringContainsString("Security::check_token('get')", $source);
    }

    // ---------------------------------------------------------------- fixtures

    private function findUser(int $id): User
    {
        /** @var User $user */
        return self::getContainer()->get('doctrine')->getRepository(User::class)->find($id);
    }

    private function findCourse(int $id): Course
    {
        /** @var Course $course */
        return self::getContainer()->get('doctrine')->getRepository(Course::class)->find($id);
    }

    private function findSession(int $id): SessionEntity
    {
        /** @var SessionEntity $session */
        return self::getContainer()->get('doctrine')->getRepository(SessionEntity::class)->find($id);
    }

    /**
     * Raw-SQL course (no resource node): these tests only need a row to attach a Meeting to.
     */
    private function createRawCourse(): int
    {
        $code = 'zm_'.getmypid().'_'.(++$this->seq);
        $this->conn->executeStatement(
            'INSERT INTO course (language_id, code, visibility, video_url, sticky, creation_date, subscribe, unsubscribe)
             SELECT language_id, ?, 1, \'\', 0, NOW(), 1, 0 FROM course ORDER BY id LIMIT 1',
            [$code]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function createRawSession(): int
    {
        $title = 'zm_session_'.getmypid().'_'.(++$this->seq);
        $this->conn->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status)
             VALUES (?, 0, 0, 0, 1, 0)',
            [$title]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function courseUser(int $courseId, int $userId, int $status): void
    {
        $this->conn->executeStatement(
            'INSERT INTO course_rel_user (c_id, user_id, status, relation_type, user_course_cat, sort, legal_agreement, progress, is_tutor)
             VALUES (?, ?, ?, 0, 0, 0, 0, 0, 0)',
            [$courseId, $userId, $status]
        );
    }

    private function sessionUser(int $sessionId, int $userId, int $relationType): void
    {
        $this->conn->executeStatement(
            'INSERT INTO session_rel_user (session_id, user_id, relation_type, duration, registered_at)
             VALUES (?, ?, ?, 0, \'2020-01-01 00:00:00\')',
            [$sessionId, $userId, $relationType]
        );
    }

    private function sessionCourseUser(int $sessionId, int $courseId, int $userId, int $status): void
    {
        $this->conn->executeStatement(
            'INSERT INTO session_rel_course_rel_user (user_id, session_id, c_id, status, visibility, legal_agreement, progress)
             VALUES (?, ?, ?, ?, 1, 0, 0)',
            [$userId, $sessionId, $courseId, $status]
        );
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
