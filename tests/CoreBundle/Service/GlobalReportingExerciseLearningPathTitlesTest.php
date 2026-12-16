<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service;

use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingSectionQueryService;
use Chamilo\Tests\ChamiloTestTrait;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Titles of the learning paths that contain an exercise, per exercise: distinct, sorted, joined by ", ".
 */
final class GlobalReportingExerciseLearningPathTitlesTest extends KernelTestCase
{
    use ChamiloTestTrait;
    use GenericRowInsertTrait;
    use RawReportingFixturesTrait;

    private function learningPath(string $title): int
    {
        $this->insert('c_lp', ['title' => $title]);

        return (int) $this->conn()->lastInsertId();
    }

    private function item(int $lp, string $ref, string $type = 'quiz'): void
    {
        $this->insert('c_lp_item', ['lp_id' => $lp, 'item_type' => $type, 'ref' => $ref, 'path' => '']);
    }

    public function testTitlesAreDistinctSortedAndJoinedPerExercise(): void
    {
        self::bootKernel();
        $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $beta = $this->learningPath('beta');
        $beta2 = $this->learningPath('beta');
        $alpha = $this->learningPath('Alpha');
        $gamma = $this->learningPath('Gamma');
        $this->item($beta, '994001');
        $this->item($beta2, '994001');                 // the same title once
        $this->item($alpha, '0994001', 'exercise');    // a number with leading zeros, item type exercise
        $this->item($gamma, '994001', 'document');     // not an exercise item
        $this->item($gamma, '994002');
        $this->item($alpha, 'abc');                    // not a number
        $this->item($gamma, '994003');                 // an exercise that was not asked for

        $service = self::getContainer()->get(GlobalReportingSectionQueryService::class);
        $titles = (new ReflectionMethod($service, 'exerciseLearningPathTitles'))->invoke($service, [994001, 994002, 994009]);

        $this->assertSame([994001 => 'Alpha, beta', 994002 => 'Gamma'], $titles);
        $this->assertSame([], (new ReflectionMethod($service, 'exerciseLearningPathTitles'))->invoke($service, []));
        $this->conn()->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }
}
