<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The user list actions (single and bulk) only reach accounts the current administrator
 * is allowed to manage: global administrator accounts are left to global administrators, and the
 * users of another access URL to the administrators of that URL.
 */
class UserListActionControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testAdminBulkActionsSkipGlobalAdministrators(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('ula_admin_bulk', '', '', 'ROLE_ADMIN'));
        $globalAdmin = $this->createUser('ula_global_bulk_target', '', '', 'ROLE_GLOBAL_ADMIN');
        $student = $this->createUser('ula_student_bulk_target', '', '', 'ROLE_STUDENT');

        $data = $this->post($client, ['action' => 'disable_users', 'user_ids' => [$globalAdmin->getId(), $student->getId()]]);

        $this->assertResponseIsSuccessful();
        $this->assertSame(1, $data['affected']);
        $this->assertSame([$globalAdmin->getId()], $data['deniedIds']);
        $this->assertSame(User::ACTIVE, $this->reload($globalAdmin)->getActive());
        $this->assertSame(User::INACTIVE, $this->reload($student)->getActive());

        $this->post($client, ['action' => 'delete_users', 'user_ids' => [$globalAdmin->getId()]]);

        $this->assertResponseIsSuccessful();
        $this->assertSame(User::ACTIVE, $this->reload($globalAdmin)->getActive());
    }

    public function testAdminBulkDestroySkipsGlobalAdministrators(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('ula_admin_destroy', '', '', 'ROLE_ADMIN'));
        $globalAdmin = $this->createUser('ula_global_destroy_target', '', '', 'ROLE_GLOBAL_ADMIN');

        $this->post($client, ['action' => 'destroy_users', 'user_ids' => [$globalAdmin->getId()]]);

        $this->assertResponseIsSuccessful();
        $this->assertNotNull($this->reload($globalAdmin));
    }

    #[DataProvider('singleActionProvider')]
    public function testAdminSingleActionsAreDeniedOnGlobalAdministrators(string $action): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('ula_admin_single_'.$action, '', '', 'ROLE_ADMIN'));
        $globalAdmin = $this->createUser('ula_global_single_'.$action, '', '', 'ROLE_GLOBAL_ADMIN');
        if ('restore' === $action) {
            $globalAdmin->setActive(User::SOFT_DELETED);
            $this->getEntityManager()->flush();
        }
        $statusBefore = $globalAdmin->getActive();

        $this->post($client, ['action' => $action, 'user_id' => $globalAdmin->getId()]);

        $this->assertResponseStatusCodeSame(403);
        $refreshed = $this->reload($globalAdmin);
        $this->assertNotNull($refreshed);
        $this->assertSame($statusBefore, $refreshed->getActive());
        $this->assertSame('ula_global_single_'.$action, $refreshed->getUsername());
    }

    public static function singleActionProvider(): array
    {
        return [['delete_user'], ['restore'], ['destroy'], ['anonymize']];
    }

    public function testAdminCanStillManageRegularUsersAndOtherAdministrators(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('ula_admin_regular', '', '', 'ROLE_ADMIN'));
        $otherAdmin = $this->createUser('ula_admin_regular_other', '', '', 'ROLE_ADMIN');
        $student = $this->createUser('ula_student_regular', '', '', 'ROLE_STUDENT');

        $data = $this->post($client, ['action' => 'disable_users', 'user_ids' => [$otherAdmin->getId(), $student->getId()]]);
        $this->assertSame(2, $data['affected']);
        $this->assertArrayNotHasKey('deniedIds', $data);

        $this->post($client, ['action' => 'delete_user', 'user_id' => $student->getId()]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(User::SOFT_DELETED, $this->reload($student)->getActive());
    }

    public function testGlobalAdminCanStillManageAnotherGlobalAdministrator(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        $otherGlobalAdmin = $this->createUser('ula_global_by_global', '', '', 'ROLE_GLOBAL_ADMIN');

        $data = $this->post($client, ['action' => 'disable_users', 'user_ids' => [$otherGlobalAdmin->getId()]]);

        $this->assertSame(1, $data['affected']);
        $this->assertSame(User::INACTIVE, $this->reload($otherGlobalAdmin)->getActive());
    }

    public function testAnAdministratorLocksAndUnlocksAnAccount(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('ula_admin_active', '', '', 'ROLE_ADMIN'));
        $student = $this->createUser('ula_student_active', '', '', 'ROLE_STUDENT');

        $data = $this->post($client, ['action' => 'set_active', 'user_id' => $student->getId(), 'active' => 0]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(User::INACTIVE, $data['active']);
        $this->assertSame(User::INACTIVE, $this->reload($student)->getActive());
        $this->assertSame(0, $this->countMessages($student));

        $data = $this->post($client, ['action' => 'set_active', 'user_id' => $student->getId(), 'active' => 1]);
        $this->assertSame(User::ACTIVE, $data['active']);
        $this->assertSame(User::ACTIVE, $this->reload($student)->getActive());
        $this->assertSame(1, $this->countMessages($student), 'The user is told that the account is enabled.');

        $this->post($client, ['action' => 'set_active', 'user_id' => $student->getId(), 'active' => 7]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testASessionAdministratorOnlyLocksAnAccountWhenTheSettingAllowsIt(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $client->loginUser($this->createUser('ula_sm_active', '', '', 'ROLE_SESSION_MANAGER'));
        $student = $this->createUser('ula_student_sm_active', '', '', 'ROLE_STUDENT');
        $admin = $this->createUser('ula_admin_sm_active', '', '', 'ROLE_ADMIN');

        $this->post($client, ['action' => 'set_active', 'user_id' => $student->getId(), 'active' => 0]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(User::ACTIVE, $this->reload($student)->getActive());

        self::getContainer()->get(SettingsManager::class)->updateSetting('session.allow_disable_user_for_session_admin', 'true');
        $this->post($client, ['action' => 'set_active', 'user_id' => $student->getId(), 'active' => 0]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(User::INACTIVE, $this->reload($student)->getActive());

        $this->post($client, ['action' => 'set_active', 'user_id' => $admin->getId(), 'active' => 0]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(User::ACTIVE, $this->reload($admin)->getActive());
    }

    public function testBulkActionsNeverTouchTheCurrentAccount(): void
    {
        $client = static::createClient();
        $self = $this->createUser('ula_admin_self', '', '', 'ROLE_ADMIN');
        $client->loginUser($self);

        $data = $this->post($client, ['action' => 'disable_users', 'user_ids' => [$self->getId()]]);

        $this->assertSame(0, $data['affected']);
        $this->assertSame(User::ACTIVE, $this->reload($self)->getActive());
    }

    #[DataProvider('otherUrlActionProvider')]
    public function testAnAdministratorNeverReachesAUserOfAnotherUrl(array $parameters, int $status): void
    {
        $client = static::createClient();
        $url = $this->createUrl();
        $actor = $this->createUserOnUrl('ula_url_admin', $url, 'ROLE_ADMIN');
        $foreigner = $this->createUserOnUrl('ula_url_foreigner', $this->createUrl());
        $colleague = $this->createUserOnUrl('ula_url_colleague', $url);
        $client->loginUser($actor);

        foreach ([[$foreigner, false], [$colleague, true]] as [$target, $isAllowed]) {
            $user = $this->reload($target);
            $user->setActive($status);
            $this->getEntityManager()->flush();

            $key = str_ends_with($parameters['action'], '_users') ? 'user_ids' : 'user_id';
            $id = (int) $target->getId();
            $data = $this->post($client, $parameters + [$key => 'user_ids' === $key ? [$id] : $id]);

            $after = $this->reload($target);
            $isUnchanged = $after?->getActive() === $status && $after->getUsername() === $target->getUsername();
            $this->assertSame($isAllowed, !$isUnchanged, $target->getUsername());

            if ('user_ids' === $key) {
                $this->assertSame($isAllowed ? 1 : 0, $data['affected']);
                $this->assertSame($isAllowed ? [] : [$id], $data['deniedIds'] ?? []);
            } else {
                $this->assertResponseStatusCodeSame($isAllowed ? 200 : 403);
            }
        }
    }

    public static function otherUrlActionProvider(): array
    {
        return [
            'lock' => [['action' => 'set_active', 'active' => User::INACTIVE], User::ACTIVE],
            'delete' => [['action' => 'delete_user'], User::ACTIVE],
            'restore' => [['action' => 'restore'], User::SOFT_DELETED],
            'destroy' => [['action' => 'destroy'], User::SOFT_DELETED],
            'anonymize' => [['action' => 'anonymize'], User::ACTIVE],
            'bulk delete' => [['action' => 'delete_users'], User::ACTIVE],
            'bulk disable' => [['action' => 'disable_users'], User::ACTIVE],
            'bulk enable' => [['action' => 'enable_users'], User::INACTIVE],
            'bulk restore' => [['action' => 'restore_users'], User::SOFT_DELETED],
            'bulk destroy' => [['action' => 'destroy_users'], User::SOFT_DELETED],
        ];
    }

    public function testAGlobalAdministratorOfTheMainUrlReachesTheUsersOfEveryUrl(): void
    {
        $client = static::createClient();
        $user = $this->createUserOnUrl('ula_url_any', $this->createUrl());
        $client->loginUser($this->getUser('admin'));

        $this->post($client, ['action' => 'set_active', 'user_id' => $user->getId(), 'active' => User::INACTIVE]);

        $this->assertResponseIsSuccessful();
        $this->assertSame(User::INACTIVE, $this->reload($user)->getActive());
    }

    private function createUrl(): AccessUrl
    {
        $url = (new AccessUrl())
            ->setUrl('https://ula-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($url);

        return $url;
    }

    private function createUserOnUrl(string $username, AccessUrl $url, string $role = 'ROLE_STUDENT'): User
    {
        $repo = self::getContainer()->get(UserRepository::class);
        $user = $repo->createUser()
            ->setLastname($username)
            ->setFirstname($username)
            ->setUsername($username)
            ->setStatus(5)
            ->setPlainPassword($username)
            ->setEmail($username.'@example.com')
            ->setCreator($this->getAdmin())
            ->setCurrentUrl($url)
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $url)
            ->addRole($role)
        ;
        $repo->updateUser($user);

        return $user;
    }

    private function post(KernelBrowser $client, array $parameters): ?array
    {
        $client->request('POST', '/admin/user-list-action', $parameters, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        return json_decode((string) $client->getResponse()->getContent(), true);
    }

    private function countMessages(User $user): int
    {
        return $this->getEntityManager()->getRepository(MessageRelUser::class)->count([
            'receiver' => $user->getId(),
            'receiverType' => MessageRelUser::TYPE_TO,
        ]);
    }

    private function reload(User $user): ?User
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(User::class)->find($user->getId());
    }
}
