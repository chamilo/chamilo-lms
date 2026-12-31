<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Migrations;

use Chamilo\CoreBundle\Migrations\Schema\V200\Version20231022124700;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The 1.11 links (cidReq=CODE&id_session=N&gidReq=N) of the HTML contents become cid/sid/gid links on the migration
 * from 1.11, so that they reach the course, and the session rewriting of the tool introductions can apply. Only the
 * first link of each line was converted (the course introductions of RNA kept their links to a test, the learning
 * paths and the attendances), and a parameter starting with a, m or p lost its first letter (action= became ction=).
 */
final class Version20231022124700Test extends TestCase
{
    public function testEveryLinkOfALineIsConverted(): void
    {
        $html = '<p><a href="https://example.com/main/exercise/overview.php?cidReq=GRA&amp;id_session=12&amp;gidReq=0&amp;exerciseId=5">Test</a> '
            .'<a href="https://example.com/main/lp/lp_controller.php?cidReq=GRA&amp;id_session=12&amp;gidReq=0">Learning paths</a> '
            .'<a href="/main/attendance/index.php?cidReq=GRA&amp;id_session=12&amp;gidReq=0">Attendances</a></p>';

        self::assertSame(
            '<p><a href="https://example.com/main/exercise/overview.php?cid=103&sid=12&gid=0&exerciseId=5">Test</a> '
            .'<a href="https://example.com/main/lp/lp_controller.php?cid=103&sid=12&gid=0">Learning paths</a> '
            .'<a href="/main/attendance/index.php?cid=103&sid=12&gid=0">Attendances</a></p>',
            $this->convert($html)
        );
    }

    public function testParameterAfterTheContextKeepsItsName(): void
    {
        self::assertSame(
            '<a href="/main/attendance/index.php?cid=103&sid=12&gid=0&action=attendance_list">Attendances</a>',
            $this->convert('<a href="/main/attendance/index.php?cidReq=GRA&amp;id_session=12&amp;gidReq=0&amp;action=attendance_list">Attendances</a>')
        );
    }

    public function testEmptySessionAndGroupOfTheBaseCourseBecomeZero(): void
    {
        self::assertSame(
            '<a href="/main/lp/lp_controller.php?cid=103&sid=0&gid=0">Learning paths</a>',
            $this->convert('<a href="/main/lp/lp_controller.php?cidReq=GRA&amp;id_session=&amp;gidReq=">Learning paths</a>')
        );
    }

    public function testLinkToAnUnknownCourseIsLeftAsItIs(): void
    {
        $html = '<a href="/main/lp/lp_controller.php?cidReq=OTHER&amp;id_session=3">Elsewhere</a>';

        self::assertSame($html, $this->convert($html));
    }

    private function convert(string $html): string
    {
        $class = new ReflectionClass(Version20231022124700::class);
        $migration = $class->newInstanceWithoutConstructor();
        $class->getProperty('courseIdsByCode')->setValue($migration, ['GRA' => 103]);

        return $class->getMethod('replaceURLParametersInContent')->invoke($migration, $html);
    }
}
