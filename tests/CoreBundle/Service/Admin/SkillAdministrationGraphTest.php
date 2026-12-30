<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\SkillAdministrationGraph;
use PHPUnit\Framework\TestCase;

final class SkillAdministrationGraphTest extends TestCase
{
    public function testNewSkillsUseExistingRootOrNullParent(): void
    {
        self::assertSame([1], SkillAdministrationGraph::defaultParentIds(true));
        self::assertSame([], SkillAdministrationGraph::defaultParentIds(false));
        self::assertSame([6], SkillAdministrationGraph::defaultParentIds(false, 6));
        self::assertSame([1], SkillAdministrationGraph::parentLinks([], [], true, true));
        self::assertSame([null], SkillAdministrationGraph::parentLinks([], [], false, true));
        self::assertSame([6, 74], SkillAdministrationGraph::parentLinks([6, 74], [], false, true));
    }

    public function testEditingParentLinksPreservesExistingTopLevelDefinitions(): void
    {
        self::assertSame([null], SkillAdministrationGraph::parentLinks([], [null], false, false));
        self::assertSame([null], SkillAdministrationGraph::parentLinks([], [null], true, false));
        self::assertSame([], SkillAdministrationGraph::parentLinks([], [], true, false));
        self::assertSame([6], SkillAdministrationGraph::parentLinks([6], [null], false, false));
        self::assertSame([null], SkillAdministrationGraph::parentLinks([], [6], false, false));
        self::assertSame([1], SkillAdministrationGraph::parentLinks([], [6], true, false));
        self::assertSame([74, 6, null], SkillAdministrationGraph::parentLinks([74, 6], [null, 6, 74], false, false));
        self::assertSame([74], SkillAdministrationGraph::parentLinks([74], [null, 6, 74], false, false));
    }

    public function testMultipleParentsAndSharedDescendants(): void
    {
        $children = [1 => [2, 3], 2 => [4], 3 => [4], 4 => [5]];
        self::assertSame([4, 5], SkillAdministrationGraph::descendants(2, $children));
        self::assertSame([4, 5], SkillAdministrationGraph::descendants(3, $children));
        self::assertEqualsCanonicalizing([2, 3, 4, 5], SkillAdministrationGraph::descendants(1, $children));
    }

    public function testHistoricalCycleDoesNotLoopOrReturnStartingSkill(): void
    {
        self::assertSame([2, 3], SkillAdministrationGraph::descendants(1, [1 => [2], 2 => [3], 3 => [1]]));
        self::assertSame([], SkillAdministrationGraph::descendants(99, []));
    }
}
