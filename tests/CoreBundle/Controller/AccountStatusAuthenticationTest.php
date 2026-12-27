<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * SecurityController::loginJson() refused a disabled, soft-deleted or expired account, but
 * /api/authentication_token (the api firewall's own json_login) did not, so such an account
 * still received a valid JWT, and an already-issued JWT kept authenticating a now-deactivated
 * account on every later request (authz-core-01).
 */
final class AccountStatusAuthenticationTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testDisabledAccountCannotIssueApiToken(): void
    {
        $username = 'acc_status_disabled_'.uniqid();
        $user = $this->createUser($username, role: 'ROLE_TEACHER');
        self::assertNotNull($user);
        $user->setActive(User::INACTIVE);
        self::getContainer()->get(UserRepository::class)->updateUser($user);

        self::createClient()->request('POST', '/api/authentication_token', [
            'json' => ['username' => $username, 'password' => $username],
        ]);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testSoftDeletedAccountCannotIssueApiToken(): void
    {
        $username = 'acc_status_deleted_'.uniqid();
        $user = $this->createUser($username, role: 'ROLE_TEACHER');
        self::assertNotNull($user);
        $user->setActive(User::SOFT_DELETED);
        self::getContainer()->get(UserRepository::class)->updateUser($user);

        self::createClient()->request('POST', '/api/authentication_token', [
            'json' => ['username' => $username, 'password' => $username],
        ]);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testExpiredAccountCannotIssueApiToken(): void
    {
        $username = 'acc_status_expired_'.uniqid();
        $user = $this->createUser($username, role: 'ROLE_TEACHER');
        self::assertNotNull($user);
        $user->setExpirationDate(new DateTime('-1 day'));
        self::getContainer()->get(UserRepository::class)->updateUser($user);

        self::createClient()->request('POST', '/api/authentication_token', [
            'json' => ['username' => $username, 'password' => $username],
        ]);
        $this->assertResponseStatusCodeSame(401);
    }

    public function testActiveAccountStillIssuesApiToken(): void
    {
        $username = 'acc_status_active_'.uniqid();
        $user = $this->createUser($username, role: 'ROLE_TEACHER');
        self::assertNotNull($user);

        $response = self::createClient()->request('POST', '/api/authentication_token', [
            'json' => ['username' => $username, 'password' => $username],
        ]);
        $this->assertResponseStatusCodeSame(200);
        self::assertArrayHasKey('token', $response->toArray());
    }

    public function testTokenIssuedBeforeDeactivationStopsAuthenticating(): void
    {
        $username = 'acc_status_revoke_'.uniqid();
        $user = $this->createUser($username, role: 'ROLE_TEACHER');
        self::assertNotNull($user);
        $id = $user->getId();
        $token = $this->getUserTokenFromUser($user);

        $em = $this->getEntityManager();
        $em->clear();

        /** @var User $fresh */
        $fresh = $em->getRepository(User::class)->find($id);
        $fresh->setActive(User::INACTIVE);
        self::getContainer()->get(UserRepository::class)->updateUser($fresh);

        $this->createClientWithCredentials($token)->request('GET', '/api/users/'.$id);
        $this->assertResponseStatusCodeSame(401);
    }
}
