<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State;

use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The user API does not let a plain admin obtain or hand out the global admin role.
 */
final class UserGlobalAdminGrantGuardTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAPlainAdminCannotGrantTheGlobalAdminRoleToThemselves(): void
    {
        $admin = $this->createUser('grant_self', '', '', 'ROLE_ADMIN');

        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request('PUT', '/api/users/'.$admin->getId(), [
            'json' => ['roles' => ['ROLE_ADMIN', 'ROLE_GLOBAL_ADMIN']],
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAPlainAdminCannotGrantTheGlobalAdminRoleToAnotherUser(): void
    {
        $admin = $this->createUser('grant_actor', '', '', 'ROLE_ADMIN');
        $target = $this->createUser('grant_target');

        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request('PUT', '/api/users/'.$target->getId(), [
            'json' => ['roles' => ['ROLE_GLOBAL_ADMIN']],
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAPlainAdminCannotCreateAGlobalAdmin(): void
    {
        $admin = $this->createUser('grant_creator', '', '', 'ROLE_ADMIN');

        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request('POST', '/api/users', [
            'json' => [
                'username' => 'grant_created',
                'firstname' => 'Grant',
                'lastname' => 'Created',
                'email' => 'grant_created@example.org',
                'plainPassword' => 'Grant_created_1!',
                'roles' => ['ROLE_GLOBAL_ADMIN'],
            ],
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAPlainAdminStillCreatesAnOrdinaryUser(): void
    {
        $admin = $this->createUser('grant_ordinary', '', '', 'ROLE_ADMIN');

        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request('POST', '/api/users', [
            'json' => [
                'username' => 'grant_ordinary_created',
                'firstname' => 'Grant',
                'lastname' => 'Ordinary',
                'email' => 'grant_ordinary_created@example.org',
                'plainPassword' => 'Grant_created_1!',
                'roles' => ['ROLE_TEACHER'],
            ],
        ]);

        $this->assertResponseStatusCodeSame(201);
    }
}
