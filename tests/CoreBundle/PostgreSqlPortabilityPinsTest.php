<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle;

use Chamilo\CoreBundle\Controller\Admin\BranchController;
use Chamilo\CoreBundle\Controller\Admin\RoomController;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Service\Admin\SkillCsvImportService;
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

        self::assertStringContainsString("->innerJoin('c.users', 'courseRelUser')", $source);
        self::assertStringNotContainsString("->innerJoin(CourseRelUser::class, 'courseRelUser')", $source, 'A join on the entity needs its condition.');
        self::assertStringNotContainsString("'WITH', '1 = 1'", $source, 'A cross join returned the subscriptions to the courses of other URLs.');
    }

    public function testRoomAndBranchCountsAreSubqueriesNotAGroupByOnALongText(): void
    {
        // The description is a long text: Oracle and SQL Server cannot group by it, so the counts are subqueries.
        foreach ([RoomController::class, BranchController::class] as $class) {
            $source = $this->source($class);

            self::assertStringContainsString('(SELECT COUNT(', $source, $class);
            self::assertDoesNotMatchRegularExpression('~->(?:groupBy|addGroupBy)\(~', $source, $class.' must not group by the selected columns.');
        }
    }

    public function testWhoIsOnlineSelectsItsSortColumnWhenDistinct(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../public/main/inc/lib/online.inc.php');

        self::assertStringContainsString("\$qb->getDQLPart('distinct')", $source);
        self::assertStringContainsString("\$columns[\$column].' AS HIDDEN sort_value'", $source);
    }

    /**
     * CSV identifiers are never inserted as database IDs, including on PostgreSQL.
     */
    public function testSkillsImportLeavesTheIdToTheDatabase(): void
    {
        $source = $this->source(SkillCsvImportService::class);
        self::assertStringContainsString('(new Skill())', $source);
        self::assertStringContainsString('$created[$row[\'id\']] = $skill;', $source);
        self::assertStringContainsString('$this->em->persist($skill);', $source);
        self::assertStringNotContainsString('->setId(', $source);
        self::assertStringContainsString('$created[$row[\'parentId\']]', $source);
    }

    private function source(string $class): string
    {
        return (string) file_get_contents((new ReflectionClass($class))->getFileName());
    }
}
