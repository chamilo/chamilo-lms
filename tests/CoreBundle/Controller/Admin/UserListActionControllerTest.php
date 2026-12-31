<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The actions of the user list only change the accounts that the administrator manages: the users of
 * their access URL, and never a global administrator if they are not one.
 */
class UserListActionControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    /**
     * @dataProvider actionProvider
     */
    public function testAnAdministratorOnlyChangesTheUsersOfTheirUrl(string $action, int $status): void
    {
        $client = static::createClient();
        $url = $this->createUrl('http://ula-one.example.org/');
        $admin = $this->createUserOnUrl('ula_url_admin', $url, 'ROLE_ADMIN');
        $foreigner = $this->createUserOnUrl('ula_url_foreigner', $this->createUrl('http://ula-two.example.org/'));
        $colleague = $this->createUserOnUrl('ula_url_colleague', $url);

        $client->loginUser($admin);

        $this->assertFalse($this->isChangedBy($client, $action, $status, $foreigner));
        $this->assertTrue($this->isChangedBy($client, $action, $status, $colleague));
    }

    /**
     * @dataProvider actionProvider
     */
    public function testOnlyAGlobalAdministratorChangesAGlobalAdministrator(string $action, int $status): void
    {
        $client = static::createClient();
        $target = $this->createUser('ula_global_target', '', '', 'ROLE_GLOBAL_ADMIN');

        $client->loginUser($this->createUser('ula_plain_admin', '', '', 'ROLE_ADMIN'));
        $this->assertFalse($this->isChangedBy($client, $action, $status, $target));

        $client->loginUser($this->createUser('ula_global_admin', '', '', 'ROLE_GLOBAL_ADMIN'));
        $this->assertTrue($this->isChangedBy($client, $action, $status, $target));
    }

    /**
     * @dataProvider actionProvider
     */
    public function testAGlobalAdministratorOfAChildUrlOnlyChangesTheUsersTheyManage(string $action, int $status): void
    {
        $client = static::createClient();
        $url = $this->createUrl('http://ula-child.example.org/');
        $admin = $this->createUserOnUrl('ula_child_global', $url, 'ROLE_GLOBAL_ADMIN');
        $foreigner = $this->createUserOnUrl('ula_child_foreigner', $this->createUrl('http://ula-other.example.org/'));
        $colleague = $this->createUserOnUrl('ula_child_colleague', $url);

        $client->loginUser($admin);

        $this->assertFalse($this->isChangedBy($client, $action, $status, $foreigner));
        $this->assertTrue($this->isChangedBy($client, $action, $status, $colleague));
    }

    public function actionProvider(): array
    {
        return [
            'delete' => ['delete_user', User::ACTIVE],
            'restore' => ['restore', User::SOFT_DELETED],
            'bulk delete' => ['delete_users', User::ACTIVE],
            'bulk disable' => ['disable_users', User::ACTIVE],
            'bulk enable' => ['enable_users', User::INACTIVE],
        ];
    }

    private function isChangedBy(KernelBrowser $client, string $action, int $status, User $target): bool
    {
        $id = (int) $target->getId();
        $this->reload($id)->setActive($status);
        $this->getEntityManager()->flush();

        $client->request('GET', '/admin/user-list-data');
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertNotEmpty($data['csrfToken']);

        $client->request('POST', '/admin/user-list-action', [
            '_token' => $data['csrfToken'],
            'action' => $action,
            'user_id' => $id,
            'user_ids' => [$id],
        ]);

        return $status !== $this->reload($id)->getActive();
    }

    private function reload(int $id): User
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->find(User::class, $id);
    }

    private function createUrl(string $address): AccessUrl
    {
        $url = (new AccessUrl())
            ->setUrl($address)
            ->setDescription('')
            ->setActive(1)
            ->setCreator($this->getUser('admin'))
            ->setParent($this->getAccessUrl())
        ;
        $em = $this->getEntityManager();
        $em->persist($url);
        $em->flush();

        return $url;
    }

    private function createUserOnUrl(string $username, AccessUrl $url, string $role = 'ROLE_STUDENT'): User
    {
        $user = $this->createUser($username, '', '', $role);
        foreach ($user->getPortals() as $portal) {
            $portal->setUrl($url);
        }
        $this->getEntityManager()->flush();

        return $user;
    }
}
