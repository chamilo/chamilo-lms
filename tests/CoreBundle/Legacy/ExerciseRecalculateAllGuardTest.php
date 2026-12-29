<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * recalculate_all.php overwrites the score of every attempt of a test: platform-wide roles (human resources
 * manager, student boss, session administrator) must not be enough to run it, and a plain link from elsewhere
 * must not either.
 */
final class ExerciseRecalculateAllGuardTest extends TestCase
{
    public function testRecalculationRequiresATeachingRoleATokenAndAnUnlockedTest(): void
    {
        $source = $this->source('recalculate_all.php');
        $guard = strpos($source, 'if (!$canManageAttempts');
        $write = strpos($source, 'ExerciseLib::recalculateResult(');

        $this->assertNotFalse($guard);
        $this->assertLessThan($write, $guard);
        $this->assertStringContainsString('->check(tutor: true, coach: true, sessionCoach: true)', $source);
        $this->assertStringContainsString("!Security::check_token('request', null, 'exercise')", $source);
        $this->assertStringContainsString('api_resource_is_locked_by_gradebook($exerciseId, LINK_EXERCISE)', $source);
        $this->assertStringNotContainsString('api_is_hrm', $source);
        $this->assertStringNotContainsString('api_is_student_boss', $source);
        $this->assertStringNotContainsString('api_is_session_admin', $source);
    }

    public function testTheReportLinkCarriesTheToken(): void
    {
        $this->assertStringContainsString(
            '&exercise=$exercise_id&exercise_sec_token=$exerciseToken',
            $this->source('exercise_report.php')
        );
    }

    private function source(string $page): string
    {
        return (string) file_get_contents(__DIR__.'/../../../public/main/exercise/'.$page);
    }
}
