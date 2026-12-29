<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CourseBundle\Component\CourseCopy\Moodle;

use Chamilo\CourseBundle\Component\CourseCopy\Moodle\Builder\MoodleImport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class LearningPathReferencesTest extends TestCase
{
    /**
     * The ids of the source course can be the same numbers as the positions in the backup.
     */
    #[DataProvider('forumsOfTheSource')]
    public function testAnItemGoesToTheForumOfTheSourceCourse(int $sourceId, int $place): void
    {
        $import = new MoodleImport();
        $forums = [];
        foreach ([1 => 2, 2 => 3, 3 => 9] as $position => $id) {
            $forums[$position] = (object) ['source_id' => $id, 'id' => $position, 'obj' => (object) ['source_id' => $id, 'id' => $position, 'iid' => $position]];
        }
        $resources = ['forum' => $forums];
        $index = (new ReflectionMethod($import, 'buildResourceIndexes'))->invoke($import, $resources);

        $found = (new ReflectionMethod($import, 'mapLpItemRef'))->invoke($import, ['item_type' => 'forum', 'path' => (string) $sourceId], $index, $resources);

        $this->assertSame($place, $found);
    }

    /**
     * @return iterable<string, array{0: int, 1: int}>
     */
    public static function forumsOfTheSource(): iterable
    {
        yield 'same number as the second place' => [2, 1];

        yield 'same number as the third place' => [3, 2];

        yield 'different number' => [9, 3];
    }
}
