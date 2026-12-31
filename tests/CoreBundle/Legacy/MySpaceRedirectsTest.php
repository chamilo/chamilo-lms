<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The pages of main/my_space, and the one that assigns skills, that have a Vue page send the old links to it, with the filters that it knows.
 */
final class MySpaceRedirectsTest extends TestCase
{
    #[DataProvider('links')]
    public function testTheOldLinkGoesToTheVuePage(string $page, array $query, string $target): void
    {
        // The command line does not keep the headers: print them instead.
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/my_space/'.$page);
        $code = str_replace("header('Location: ", "print('Location: ", $source);
        self::assertNotSame($source, $code);

        $process = new Process([(string) (new PhpExecutableFinder())->find()], input: str_replace(
            'declare(strict_types=1);',
            'declare(strict_types=1); $_GET = '.var_export($query, true).';',
            $code,
        ));
        $process->mustRun();

        self::assertSame('Location: '.$target, trim($process->getOutput()));
    }
    public static function links(): iterable
    {
        yield ['access_details.php', ['student' => '5', 'course' => 'ABC', 'origin' => 'tracking', 'cid' => '3', 'id_session' => '7'], '/reporting/learners/5/courses/3/access-details?sid=7'];

        yield ['access_details.php', ['student' => '5', 'cid' => '3', 'from' => '2026-01-01', 'to' => '2026-02-01', 'type' => 'month'], '/reporting/learners/5/courses/3/access-details?startDate=2026-01-01&endDate=2026-02-01&mode=month'];

        yield ['access_details_session.php', ['user_id' => '5'], '/reporting/learners/5/activity-report'];

        yield ['access_details_session.php', ['user_id' => '5', 'cid' => '3', 'course' => 'ABC', 'sid' => '7'], '/reporting/learners/5/activity-report?cid=3&sid=7'];

        yield ['lp_tracking.php', ['student_id' => '5', 'lp_id' => '8', 'cid' => '3', 'sid' => '7', 'course' => 'ABC'], '/reporting/learners/5/learning-paths/8?courseId=3&sessionId=7'];

        yield ['lp_tracking.php', ['student_id' => '5', 'lp_id' => '8', 'course' => 'ABC'], '/reporting/learners/5'];

        // The assessments of the current user, never the ones of another.
        yield ['../gradebook/personal_stats.php', ['cid' => '3', 'selectcat' => '4', 'user' => '9'], '/gradebook/redirect?view=personal&cid=3&selectcat=4'];

        yield ['../gradebook/skill_rel_user.php', ['cid' => '3', 'user_id' => '9', 'selectcat' => '4'], '/gradebook/redirect?view=skills&cid=3&user_id=9&selectcat=4'];

        yield ['../social/groups.php', [], '/resources/usergroups'];

        yield ['../social/groups.php', ['view' => 'mygroups'], '/resources/usergroups?tab=mine'];

        yield ['../social/group_view.php', ['id' => '7', 'action' => 'leave', 'u' => '5'], '/resources/usergroups/show/7'];

        yield ['../social/group_view.php', [], '/resources/usergroups'];

        yield ['../social/group_add.php', [], '/resources/usergroups?create=1'];

        yield ['../social/group_edit.php', ['id' => '7'], '/resources/usergroups/show/7?edit=1'];

        yield ['../social/group_members.php', ['id' => '7'], '/resources/usergroups/show/7?tab=members'];

        yield ['../social/group_waiting_list.php', ['id' => '7'], '/resources/usergroups/show/7/waiting-list'];

        yield ['../social/group_invitation.php', ['id' => '7'], '/resources/usergroups/invite/7'];

        yield ['../social/group_topics.php', ['id' => '7', 'topic_id' => '3'], '/resources/usergroups/show/7/discussions/3'];

        yield ['../social/message_for_group_form.inc.php', ['group_id' => '7'], '/resources/usergroups/show/7'];

        yield ['../social/profile_friends_and_groups.inc.php', ['view' => 'friends', 'user_id' => '5'], '/resources/friends'];

        yield ['../session/index.php', ['session_id' => '7'], '/sessions/7'];

        yield ['../session/index.php', ['session_id' => '7', 'course_id' => '3'], '/sessions/7?course_id=3'];

        yield ['session.php', [], '/reporting/sessions'];

        yield ['session.php', ['action' => 'export_to_pdf', 'session_to_export' => '4', 'student' => '5'], '/api/global-reporting/sessions/4/learner-report.pdf?type=attendance&userId=5'];

        yield ['session.php', ['action' => 'export_to_pdf', 'session_to_export' => '4', 'type' => 'achievement', 'all_students' => '1'], '/api/global-reporting/sessions/4/learner-reports.zip?type=achievement'];

        yield ['admin.php', [], '/reporting/admin/administrators'];

        yield ['company_reports.php', [], '/reporting/company'];

        yield ['company_reports_resumed.php', [], '/reporting/company/summary'];

        yield ['exercise_category_report.php', [], '/reporting/admin/exercise-categories'];

        yield ['exercise_category_report.php', ['start_date' => '2026-01-02', 'course_id' => '3', 'exercise_id' => '4'], '/reporting/admin/exercise-categories?courseId=3&exerciseId=4&startDate=2026-01-02'];

        yield ['index.php', [], '/reporting'];

        // The Dashboard plugin links with view=admin for the human resources managers too.
        yield ['index.php', ['view' => 'admin'], '/reporting'];

        yield ['index.php', ['view' => 'admin', 'display' => 'yourstudents'], '/reporting/learners'];

        yield ['course.php', ['follow' => ''], '/reporting/courses'];

        yield ['course.php', ['keyword' => 'a&b'], '/reporting/courses?keyword=a%26b'];

        yield ['course.php', ['sid' => '4'], '/reporting/courses?sessionId=4'];

        yield ['course.php', ['user_id' => '9'], '/reporting/courses?userId=9'];

        yield ['teachers.php', [], '/reporting/teachers'];

        yield ['myStudents.php', [], '/reporting/learners'];

        yield ['myStudents.php', ['student' => '9', 'course' => ''], '/reporting/learners/9'];

        yield ['myStudents.php', ['student' => '9', 'cid' => '3', 'sid' => '4', 'details' => 'true'], '/reporting/learners/9/courses/3?sid=4'];

        yield ['myStudents.php', ['student' => '9', 'cid' => '3', 'id_session' => '0'], '/reporting/learners/9/courses/3'];

        yield ['myStudents.php', ['student' => '9', 'action' => 'all_attendance'], '/reporting/learners/9/attendances'];

        yield ['myStudents.php', ['student' => '9', 'action' => 'reset_lp', 'lp_id' => '5'], '/reporting/learners/9'];

        yield ['../skills/assign.php', ['user' => '9'], '/skill/assign/9'];

        yield ['../skills/assign.php', ['user' => '9', 'id' => '2'], '/skill/assign/9?skillId=2'];

        yield ['../skills/assign.php', ['user' => '9', 'id' => '2', 'current_value' => '5', 'current' => 'sub_skill_id_1', 'sub_skill_list' => '2,5'], '/skill/assign/9?skillId=5'];

        yield ['../skills/assign.php', [], '/skill/wheel'];

        yield ['student.php', ['id_coach' => '3'], '/reporting/learners'];

        yield ['student.php', ['active' => '0', 'sleeping_days' => '7', 'keyword' => ['x']], '/reporting/learners?active=0&sleepingDays=7'];

        yield ['student.php', ['keyword' => "x\r\nSet-Cookie: a=b"], '/reporting/learners?keyword=x%0D%0ASet-Cookie%3A+a%3Db'];
    }
}
