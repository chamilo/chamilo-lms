<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle;

use Chamilo\CoreBundle\Controller\Admin\RoomController;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Pins the query shapes PostgreSQL needs and MariaDB tolerates (found by crawling the application on PostgreSQL):
 * a JOIN needs an ON/WITH, a SELECT DISTINCT needs its sort expression in the select list, and a GROUP BY needs
 * every selected non-aggregate column. They are source pins: MariaDB runs both forms with the same result.
 */
final class PostgreSqlPortabilityPinsTest extends TestCase
{
    public function testCourseTemplateSearchJoinsWithAnExplicitCondition(): void
    {
        $source = $this->source(CourseRepository::class);

        self::assertStringContainsString("->innerJoin(CourseRelUser::class, 'courseRelUser', 'WITH', 'courseRelUser.course = c')", $source);
        self::assertStringNotContainsString("'WITH', '1 = 1'", $source, 'A cross join returned the subscriptions to the courses of other URLs.');
    }

    public function testRoomCountsGroupByTheSelectedBranch(): void
    {
        $source = $this->source(RoomController::class);

        // PostgreSQL accepts the primary key alone; SQL Server wants every selected non-aggregate column grouped.
        foreach (['r.id', 'r.title', 'r.description', 'r.floorNumber', 'r.capacity', 'b.id', 'b.title'] as $column) {
            self::assertMatchesRegularExpression('~->(?:groupBy|addGroupBy)\(\''.preg_quote($column, '~').'\'\)~', $source, $column.' must be grouped.');
        }
    }

    public function testWhoIsOnlineSelectsItsSortColumnWhenDistinct(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../public/main/inc/lib/online.inc.php');

        self::assertStringContainsString("\$qb->getDQLPart('distinct')", $source);
        self::assertStringContainsString("\$columns[\$column].' AS HIDDEN sort_value'", $source);
    }

    private function source(string $class): string
    {
        return (string) file_get_contents((new ReflectionClass($class))->getFileName());
    }
}
