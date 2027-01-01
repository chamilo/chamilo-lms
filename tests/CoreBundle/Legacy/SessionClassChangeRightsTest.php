<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Inside a session, only its managers add or remove a class.
 */
final class SessionClassChangeRightsTest extends TestCase
{
    public function testClassActionsInASessionRequireASessionManager(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/user/class.php');
        $guard = strpos($source, 'SessionManager::canManageSessionId($sessionId)');

        $this->assertNotFalse($guard);
        $this->assertLessThan(strpos($source, 'switch ($action)'), $guard);
    }
}
