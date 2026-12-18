<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * Platforms that create and update their accounts from another system (e.g. an HR database) identify
 * each person by the official code, so the API must let them set it when creating a user and change it
 * afterwards. Users themselves must not change it: it identifies them in imports and single sign-on,
 * so only administrators write it, as with the roles.
 */
final class UserOfficialCodeApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAdminSetsTheOfficialCodeWhenCreatingAUserOnAnAccessUrl(): void
    {
        $admin = $this->createUser('oc_admin', '', '', 'ROLE_ADMIN');

        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request(
            'POST',
            '/api/access_urls/'.$this->getAccessUrl()->getId().'/user',
            ['json' => [
                'username' => 'oc_created',
                'email' => 'oc_created@example.com',
                'password' => 'Secret123!',
                'sendEmail' => false,
                'officialCode' => 'HR-000123',
            ]]
        );

        $this->assertResponseStatusCodeSame(201);
        $this->assertJsonContains(['officialCode' => 'HR-000123']);
        $this->assertSame('HR-000123', $this->reload('oc_created')->getOfficialCode());
    }

    public function testAdminSetsTheOfficialCodeWhenCreatingAUser(): void
    {
        $admin = $this->createUser('oc_admin', '', '', 'ROLE_ADMIN');

        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request('POST', '/api/users', [
            'json' => [
                'username' => 'oc_created_direct',
                'email' => 'oc_created_direct@example.com',
                'firstname' => 'Oc',
                'lastname' => 'Direct',
                'plainPassword' => 'Secret123!',
                'locale' => 'en',
                'timezone' => 'Europe/Paris',
                'officialCode' => 'HR-000456',
            ],
        ]);

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('HR-000456', $this->reload('oc_created_direct')->getOfficialCode());
    }

    public function testAdminChangesTheOfficialCodeOfAUserAndReadsItBack(): void
    {
        $admin = $this->createUser('oc_admin', '', '', 'ROLE_ADMIN');
        $learner = $this->createUser('oc_learner');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($admin));

        $client->request('PATCH', '/api/users/'.$learner->getId(), [
            'headers' => ['content-type' => ['application/merge-patch+json']],
            'json' => ['officialCode' => 'HR-000789'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSame('HR-000789', $this->reload('oc_learner')->getOfficialCode());

        $client->request('GET', '/api/users/'.$learner->getId());
        $this->assertJsonContains(['officialCode' => 'HR-000789']);
    }

    /**
     * A user editing their own profile through the API keeps the official code an administrator gave,
     * while the other fields of the same request are saved.
     */
    public function testUsersCannotChangeTheirOwnOfficialCode(): void
    {
        $learner = $this->createUser('oc_self');
        $learner->setOfficialCode('HR-ORIGINAL');
        $this->getEntityManager()->flush();

        $this->createClientWithCredentials($this->getUserTokenFromUser($learner))->request(
            'PATCH',
            '/api/users/'.$learner->getId(),
            [
                'headers' => ['content-type' => ['application/merge-patch+json']],
                'json' => ['firstname' => 'Renamed', 'officialCode' => 'HR-FORGED'],
            ]
        );

        $this->assertResponseIsSuccessful();
        $user = $this->reload('oc_self');
        $this->assertSame('Renamed', $user->getFirstname());
        $this->assertSame('HR-ORIGINAL', $user->getOfficialCode());
    }

    /**
     * The column holds 40 characters: a longer code is refused instead of failing in the database.
     */
    public function testAnOfficialCodeLongerThanTheColumnIsRefused(): void
    {
        $admin = $this->createUser('oc_admin', '', '', 'ROLE_ADMIN');
        $learner = $this->createUser('oc_long');

        $this->createClientWithCredentials($this->getUserTokenFromUser($admin))->request(
            'PATCH',
            '/api/users/'.$learner->getId(),
            [
                'headers' => ['content-type' => ['application/merge-patch+json']],
                'json' => ['officialCode' => str_repeat('A', 41)],
            ]
        );

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame($this->emptyStringIsNull() ? '' : null, $this->reload('oc_long')->getOfficialCode());
    }

    private function reload(string $username): User
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['username' => $username]);
    }
}
