<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Database;
use Doctrine\DBAL\Connection;
use learnpath;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * learnpath::getItemViewObjectiveRows(): the objectives of an item view, as sent to the SCORM API by
 * lp_ajax_initialize.php (json_encoded as is, so the order and the value types matter).
 */
final class W2bLearnpathItemViewObjectivesTest extends KernelTestCase
{
    private const IV = 987654;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/lp/lp_ajax_initialize.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function objective(int $courseId, int $iv, string $objectiveId, float $raw = 1.5, string $status = 'passed'): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO c_lp_iv_objective (c_id, lp_iv_id, order_id, objective_id, score_raw, score_max, score_min, status)
             VALUES (?, ?, 0, ?, ?, 10, 1, ?)',
            [$courseId, $iv, $objectiveId, $raw, $status]
        );

        return (int) $this->conn()->lastInsertId();
    }

    public function testTheRowsAreScopedToTheItemViewAndTheCourse(): void
    {
        $this->objective(1, self::IV, 'mine');
        $this->objective(1, self::IV + 1, 'other-view');
        $this->objective(2, self::IV, 'other-course');

        $rows = learnpath::getItemViewObjectiveRows(self::IV, 1);

        $this->assertCount(1, $rows);
        $this->assertSame('mine', $rows[0][0]);
    }

    public function testTheRowsAreListsOfFiveValuesInCreationOrder(): void
    {
        // Created in the order b, a: the order is the one of the row ids, not of the objective ids.
        $this->objective(1, self::IV, 'b', 2.5, 'failed');
        $this->objective(1, self::IV, 'a', 7.0, 'passed');

        $rows = learnpath::getItemViewObjectiveRows(self::IV, 1);

        $this->assertCount(2, $rows);
        $this->assertSame(['b', 'failed'], [$rows[0][0], $rows[0][1]]);
        $this->assertSame(['a', 'passed'], [$rows[1][0], $rows[1][1]]);
        $this->assertEquals(2.5, $rows[0][2]);
        $this->assertEquals(10, $rows[0][3]);
        $this->assertEquals(1, $rows[0][4]);
        $this->assertSame([0, 1, 2, 3, 4], array_keys($rows[0]));
        // What the browser receives: the same numbers (an integral float may be written 7 or 7.0).
        $this->assertEquals(
            [['b', 'failed', 2.5, 10, 1], ['a', 'passed', 7, 10, 1]],
            json_decode((string) json_encode($rows), true)
        );
    }

    public function testNoItemViewGivesNoRow(): void
    {
        $this->objective(1, self::IV, 'mine');

        $this->assertSame([], learnpath::getItemViewObjectiveRows(0, 1));
        $this->assertSame([], learnpath::getItemViewObjectiveRows(null, 1));
        $this->assertSame([], learnpath::getItemViewObjectiveRows(self::IV + 5, 1));
    }

    public function testTheIdsAreCastToIntegers(): void
    {
        $this->objective(1, self::IV, 'mine');
        $this->objective(1, self::IV + 1, 'other-view');

        $rows = learnpath::getItemViewObjectiveRows(self::IV.' OR 1=1', 1);

        $this->assertSame(['mine'], array_column($rows, 0));
    }
}
