<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CourseBundle\Component\CourseCopy;

use Chamilo\CourseBundle\Component\CourseCopy\Course;
use Chamilo\CourseBundle\Component\CourseCopy\CourseRestorer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class GradebookReferencesTest extends TestCase
{
    public function testTheIdOfTheSourceCourseGoesBeforeThePositionInTheBackup(): void
    {
        $restorer = (new ReflectionClass(CourseRestorer::class))->newInstanceWithoutConstructor();
        $restorer->course = (new ReflectionClass(Course::class))->newInstanceWithoutConstructor();
        $restorer->course->backup_path = '/tmp/a-backup';
        $restorer->course->resources = ['quiz' => [
            1 => (object) ['source_id' => 2, 'destination_id' => 101],
            2 => (object) ['source_id' => 7, 'destination_id' => 102],
        ]];
        $resolve = new ReflectionMethod($restorer, 'gb_resolveDestinationId');

        $this->assertSame(101, $resolve->invoke($restorer, 'quiz', 2));
        $this->assertSame(102, $resolve->invoke($restorer, 'quiz', 7));
        $this->assertSame(0, $resolve->invoke($restorer, 'quiz', 9));
    }
}
