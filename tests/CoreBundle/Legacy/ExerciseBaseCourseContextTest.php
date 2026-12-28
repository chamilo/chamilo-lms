<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * From a session, a coach does not change the tests and questions of the base course.
 */
final class ExerciseBaseCourseContextTest extends TestCase
{
    public function testTheLegacyPagesCheckTheSessionBeforeChangingATest(): void
    {
        foreach (['admin.php', 'exercise_admin.php', 'question_pool.php'] as $page) {
            $this->assertStringContainsString(
                'ExerciseLib::canModifyInCurrentSession(',
                (string) file_get_contents(__DIR__.'/../../../public/main/exercise/'.$page),
                $page
            );
        }
    }
}
