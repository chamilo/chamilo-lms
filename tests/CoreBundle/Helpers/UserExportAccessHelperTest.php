<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\UserExportAccessHelper;
use PHPUnit\Framework\TestCase;

/**
 * main/user/user_export.php is open to session admins: without this check one of them could export the users
 * of any session, or of any course, by changing the id in the URL.
 */
final class UserExportAccessHelperTest extends TestCase
{
    private function manages(int ...$ids): callable
    {
        return static fn (int $id): bool => \in_array($id, $ids, true);
    }

    public function testSessionAdminCannotExportASessionHeDoesNotManage(): void
    {
        $this->assertFalse(UserExportAccessHelper::isAllowed(false, [20], false, $this->manages(10)));
    }

    public function testSessionAdminCanExportASessionHeManages(): void
    {
        $this->assertTrue(UserExportAccessHelper::isAllowed(false, [10], false, $this->manages(10)));
    }

    public function testEverySessionOfTheRequestMustBeManaged(): void
    {
        // "session" and the session part of "course:session" can differ.
        $this->assertFalse(UserExportAccessHelper::isAllowed(false, [10, 20], false, $this->manages(10)));
        $this->assertTrue(UserExportAccessHelper::isAllowed(false, [10, 20], false, $this->manages(10, 20)));
    }

    public function testSessionAdminCannotExportEveryUserOfThePlatform(): void
    {
        $this->assertFalse(UserExportAccessHelper::isAllowed(false, [0], false, $this->manages(10)));
        $this->assertFalse(UserExportAccessHelper::isAllowed(false, [], false, $this->manages(10)));
    }

    public function testAnIdThatIsNotASessionIsNeverHandedToTheManageCheck(): void
    {
        $everything = static fn (int $id): bool => true;
        $this->assertFalse(UserExportAccessHelper::isAllowed(false, [0], false, $everything));
        $this->assertFalse(UserExportAccessHelper::isAllowed(false, [-3], false, $everything));
    }

    public function testSessionAdminCannotExportAWholeCourse(): void
    {
        $this->assertFalse(UserExportAccessHelper::isAllowed(false, [10], true, $this->manages(10)));
        $this->assertFalse(UserExportAccessHelper::isAllowed(false, [0], true, $this->manages(10)));
    }

    public function testPlatformAdminIsNotRestricted(): void
    {
        $never = $this->manages();
        $this->assertTrue(UserExportAccessHelper::isAllowed(true, [20], false, $never));
        $this->assertTrue(UserExportAccessHelper::isAllowed(true, [0], true, $never));
        $this->assertTrue(UserExportAccessHelper::isAllowed(true, [], false, $never));
    }

    public function testThePageCallsTheCheckBeforeReadingAnyUser(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/user/user_export.php');
        $check = strpos($source, 'UserExportAccessHelper::isAllowed(');
        $read = strpos($source, 'AdminPageQueryHelper::getUsersForExport(');

        $this->assertNotFalse($check);
        $this->assertNotFalse($read);
        $this->assertLessThan($read, $check);
        $this->assertStringContainsString('SessionManager::canManageSessionId($id)', $source);
        $this->assertStringContainsString('api_is_platform_admin()', $source);
    }
}
