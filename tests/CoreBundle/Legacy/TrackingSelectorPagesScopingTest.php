<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The reports of main/tracking are Vue pages, which check who reads them (see CourseReportingSectionsAccessTest): the
 * legacy ones read no data and only redirect the old links.
 */
final class TrackingSelectorPagesScopingTest extends TestCase
{
    #[DataProvider('pages')]
    public function testThePageOnlyRedirects(string $page, string $target): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/tracking/'.$page.'.php');

        self::assertStringContainsString("'".$target, str_replace("'Location: ", "'", $source));
        self::assertStringNotContainsString('global.inc.php', $source);
        self::assertStringEndsWith("exit;\n", $source);
    }
    public static function pages(): iterable
    {
        foreach ([
            'courseLog' => '/resources/course-reporting/?',
            'course_activity_statistics' => '/resources/course-reporting/activity?',
            'course_log_events' => '/resources/course-reporting/audit?',
            'course_log_groups' => '/resources/course-reporting/groups?',
            'course_log_resources' => '/resources/course-reporting/resources?',
            'course_log_tools' => '/resources/course-reporting/course?',
            'course_session_report' => '/reporting/admin/session-results',
            'course_user_details' => '/resources/course-reporting/learners/',
            'exams' => '/resources/course-reporting/exams?',
            'lp_report' => '/resources/course-reporting/learning-paths?',
            'messages' => '/reporting/learners/',
            'question_course_report' => '/resources/course-reporting/learning-paths?',
            'total_time' => '/resources/course-reporting/total-time?',
        ] as $page => $target) {
            yield $page => [$page, $target];
        }
    }
}
