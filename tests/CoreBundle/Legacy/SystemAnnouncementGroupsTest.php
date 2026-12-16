<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use SystemAnnouncementManager;

/**
 * SystemAnnouncementManager::announcement_for_groups(): replaces the user groups an announcement is limited to.
 * Written to pass on the "INSERT INTO .. SET" implementation.
 */
final class SystemAnnouncementGroupsTest extends KernelTestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
        $this->conn = self::getContainer()->get('doctrine')->getConnection();
    }

    private function groupsOf(int $announcementId): array
    {
        $ids = $this->conn->fetchFirstColumn('SELECT group_id FROM announcement_rel_group WHERE announcement_id = ?', [$announcementId]);
        $ids = array_map('intval', $ids);
        sort($ids);

        return $ids;
    }

    public function testTheGivenGroupsReplaceThePreviousOnesOfThatAnnouncementOnly(): void
    {
        $this->conn->insert('announcement_rel_group', ['announcement_id' => 9001, 'group_id' => 1]);
        $this->conn->insert('announcement_rel_group', ['announcement_id' => 9001, 'group_id' => 2]);
        $this->conn->insert('announcement_rel_group', ['announcement_id' => 9002, 'group_id' => 1]);

        $this->assertTrue(SystemAnnouncementManager::announcement_for_groups(9001, [3, 4]));

        $this->assertSame([3, 4], $this->groupsOf(9001));
        $this->assertSame([1], $this->groupsOf(9002), 'another announcement is not touched');
    }

    public function testAnEmptyListRemovesEveryGroupRestriction(): void
    {
        $this->conn->insert('announcement_rel_group', ['announcement_id' => 9003, 'group_id' => 5]);

        $this->assertTrue(SystemAnnouncementManager::announcement_for_groups(9003, []));

        $this->assertSame([], $this->groupsOf(9003));
    }

    public function testGroupZeroAndNonNumericValuesAreNotStoredAsGroups(): void
    {
        $this->assertTrue(SystemAnnouncementManager::announcement_for_groups(9004, [0, '0', 'abc', '7', 8]));

        $this->assertSame([7, 8], $this->groupsOf(9004));
    }

    public function testAnnouncementIdIsCastToAnIntegerSoItCannotInjectSql(): void
    {
        $this->conn->insert('announcement_rel_group', ['announcement_id' => 9005, 'group_id' => 5]);

        SystemAnnouncementManager::announcement_for_groups('9006 OR 1=1', [11]);

        $this->assertSame([5], $this->groupsOf(9005));
        $this->assertSame([11], $this->groupsOf(9006));
    }
}
