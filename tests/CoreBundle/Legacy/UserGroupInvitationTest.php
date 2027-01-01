<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * group_invitation.php is a procedural legacy page: these are source-level pins of its authorization.
 */
final class UserGroupInvitationTest extends TestCase
{
    public function testOnlyGroupAdminsAndModeratorsInviteTheirFriendsIntoTheCheckedGroup(): void
    {
        $page = (string) file_get_contents(__DIR__.'/../../../public/main/social/group_invitation.php');

        $this->assertStringContainsString('!$usergroup->canInviteToGroup($group_id)', $page);
        $this->assertStringContainsString("(int) (\$_POST['id'] ?? 0) !== \$group_id", $page);
        $this->assertLessThan(
            (int) strpos($page, 'add_users_to_groups('),
            (int) strpos($page, '->getInvitableUserIds($user_list, $group_id)')
        );
        $this->assertStringContainsString('->getInvitableUserIds($user_list, $group_id)', $page);
    }
}
