<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use UserGroupModel;

/**
 * A group moderator must not act on a group admin, and the GET actions on members need a CSRF token.
 */
final class UserGroupCharacterizationTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
    }

    public function testGroupRoleRankOrdersAdminAboveModeratorAboveEverythingElse(): void
    {
        $this->assertGreaterThan(
            UserGroupModel::groupRoleRank(GROUP_USER_PERMISSION_MODERATOR),
            UserGroupModel::groupRoleRank(GROUP_USER_PERMISSION_ADMIN)
        );
        $this->assertGreaterThan(
            UserGroupModel::groupRoleRank(GROUP_USER_PERMISSION_READER),
            UserGroupModel::groupRoleRank(GROUP_USER_PERMISSION_MODERATOR)
        );
        $this->assertSame(
            UserGroupModel::groupRoleRank(GROUP_USER_PERMISSION_READER),
            UserGroupModel::groupRoleRank(GROUP_USER_PERMISSION_PENDING_INVITATION)
        );
    }

    public function testMemberActionPagesCheckTheTokenAndTheRank(): void
    {
        $dir = __DIR__.'/../../../public/main/social/';
        foreach (['group_members.php' => 'isGroupAdminOrOutranksTarget(', 'group_waiting_list.php' => 'GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER ==='] as $page => $needle) {
            $source = (string) file_get_contents($dir.$page);
            $this->assertStringContainsString("Security::check_token('get')", $source, $page);
            $this->assertStringContainsString($needle, $source, $page);
        }
        $this->assertStringContainsString("Security::check_token('get')", (string) file_get_contents($dir.'group_topics.php'));
    }
}
