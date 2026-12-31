<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\BranchSync;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * A branch is readable by any logged-in user to pick a room, but its contact and network data are
 * for administrators.
 */
final class BranchReadFieldsApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const ADMIN_FIELDS = [
        'description',
        'branchIp',
        'latitude',
        'longitude',
        'adminMail',
        'adminName',
        'adminPhone',
        'sslPubKey',
    ];

    public function testOnlyAdministratorsReadTheContactAndNetworkData(): void
    {
        $em = $this->getEntityManager();
        $branch = (new BranchSync())
            ->setTitle('Branch '.uniqid())
            ->setUrl($this->getAccessUrl())
            ->setDescription('Office')
            ->setBranchIp('10.9.8.7')
            ->setLatitude('1.5')
            ->setLongitude('2.5')
            ->setAdminMail('contact@example.com')
            ->setAdminName('Contact')
            ->setAdminPhone('+100')
            ->setSslPubKey('key')
        ;
        $em->persist($branch);
        $em->flush();
        $url = '/api/branches/'.$branch->getId();

        $user = $this->createUser('branch_reader_'.uniqid());
        $data = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('GET', $url)->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertSame($branch->getTitle(), $data['title']);
        foreach (self::ADMIN_FIELDS as $field) {
            $this->assertArrayNotHasKey($field, $data);
        }

        $data = $this->createClientWithCredentials($this->getUserToken([], true))->request('GET', $url)->toArray();

        $this->assertResponseIsSuccessful();
        foreach (self::ADMIN_FIELDS as $field) {
            $this->assertArrayHasKey($field, $data);
        }
        $this->assertSame('contact@example.com', $data['adminMail']);
    }
}
