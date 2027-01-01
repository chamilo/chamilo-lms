<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * An admin who changes their own password through the generic user API must give the current one.
 */
class UserOwnPasswordChangeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAdminNeedsTheCurrentPasswordForTheirOwnAccountOnly(): void
    {
        $admin = $this->createUser('pwd_admin', 'pwd_admin', '', 'ROLE_ADMIN');
        $other = $this->createUser('pwd_other');
        $token = $this->getUserTokenFromUser($admin);

        $this->createClientWithCredentials($token)->request('PUT', '/api/users/'.$admin->getId(), [
            'json' => ['plainPassword' => 'New-Password-123'],
        ]);
        $this->assertResponseStatusCodeSame(400);

        $this->createClientWithCredentials($token)->request('PUT', '/api/users/'.$admin->getId(), [
            'json' => ['plainPassword' => 'New-Password-123', 'currentPassword' => 'pwd_admin'],
        ]);
        $this->assertResponseStatusCodeSame(200);

        $this->createClientWithCredentials($token)->request('PUT', '/api/users/'.$other->getId(), [
            'json' => ['plainPassword' => 'New-Password-123'],
        ]);
        $this->assertResponseStatusCodeSame(200);
    }
}
