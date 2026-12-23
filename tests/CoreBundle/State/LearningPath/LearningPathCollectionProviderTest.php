<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State\LearningPath;

use Chamilo\CoreBundle\State\LearningPath\LearningPathCollectionProvider;
use Chamilo\CourseBundle\Entity\CLp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class LearningPathCollectionProviderTest extends TestCase
{
    #[DataProvider('prerequisiteCases')]
    public function testPrerequisiteCompletedFollowsTeacherBypass(bool $bypass, bool $completed, bool $expected): void
    {
        $lp = (new CLp())->setPrerequisite(7);

        // The collaborators are not used by the method under test (some repositories are final).
        $provider = (new ReflectionClass(LearningPathCollectionProvider::class))->newInstanceWithoutConstructor();

        $method = new ReflectionMethod($provider, 'applyPrerequisiteState');
        $method->invoke($provider, [$lp], [7 => ['name' => 'LP A', 'completed' => $completed]], $bypass);

        self::assertSame('LP A', $lp->getPrerequisiteName());
        self::assertSame($expected, $lp->isPrerequisiteCompleted());
    }

    /**
     * With allow_teachers_to_access_blocked_lp_by_prerequisite enabled, a teacher or coach can open a
     * learning path whose prerequisite is not completed (see LearningPathRuntimeProvider), so the list
     * must report the prerequisite as completed instead of locking the row.
     *
     * @return iterable<string, array{bool, bool, bool}>
     */
    public static function prerequisiteCases(): iterable
    {
        yield 'teacher with the setting, prerequisite not done' => [true, false, true];

        yield 'no setting, prerequisite not done stays locked' => [false, false, false];

        yield 'no setting, prerequisite done' => [false, true, true];

        yield 'teacher with the setting, prerequisite done' => [true, true, true];
    }
}
