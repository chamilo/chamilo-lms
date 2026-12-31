<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\EventSubscriber;

use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Request;
use Database;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use UserManager;

/**
 * An administrator reviewing the activities audit must see who took over an account, who was given
 * more rights, which accounts were removed and which settings were changed.
 */
class AuditTrailListenerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testRoleGrantIsRecordedWithoutTheRoutineSave(): void
    {
        self::createClient();
        $user = $this->createUser('audit_role');
        $this->signIn($this->getUser('admin'));
        $repository = static::getContainer()->get(UserRepository::class);

        $user->setLastname('Unrelated');
        $repository->updateUser($user);
        self::assertSame([], $this->events('user_roles_updated'));

        $user->addRole('ROLE_ADMIN');
        $repository->updateUser($user);

        $events = $this->events('user_roles_updated');
        self::assertCount(1, $events);
        self::assertSame($this->getUser('admin')->getId(), (int) $events[0]['default_user_id']);
        self::assertContains('ROLE_ADMIN', unserialize($events[0]['default_value'])['roles_after']);
    }

    public function testSettingChangeIsRecordedOnlyWhenTheValueChanges(): void
    {
        self::createClient();
        // Start from an empty trail: rows committed earlier in the test database are not from this test.
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM track_e_default WHERE default_event_type = ?',
            ['settings_changed']
        );
        $this->signIn($this->getUser('admin'));
        $settings = static::getContainer()->get(SettingsManager::class);
        $current = $settings->getSetting('platform.institution', true);

        $settings->updateSetting('platform.institution', $current);
        self::assertSame([], $this->events('settings_changed'));

        $settings->updateSetting('platform.institution', 'Audit trail institution');

        $events = $this->events('settings_changed');
        self::assertContains('platform.institution', array_column($events, 'default_value'));
        self::assertNotContains('Audit trail institution', array_column($events, 'default_value'));
    }

    public function testSoftDeletionIsRecorded(): void
    {
        self::createClient();
        $userId = $this->createUser('audit_soft_delete')->getId();
        Container::setContainer(static::getContainer());
        Database::setManager($this->getEntityManager());
        // The legacy deletion reads the PHP session.
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        static::getContainer()->get('request_stack')->push($request);
        self::assertTrue(UserManager::delete_user($userId));

        self::assertContains((string) $userId, array_column($this->events('user_predeleted'), 'default_value'));
    }

    public function testImpersonationIsRecordedInBothDirections(): void
    {
        $client = self::createClient();
        $userId = $this->createUser('audit_target')->getId();
        $client->loginUser($this->getUser('admin'), 'main');

        $client->request('GET', '/?_switch_user=audit_target');
        $client->request('GET', '/?_switch_user=_exit');

        self::assertContains((string) $userId, array_column($this->events('user_login_as'), 'default_value'));
        self::assertContains((string) $userId, array_column($this->events('user_login_as_exit'), 'default_value'));
    }

    private function signIn(User $user): void
    {
        static::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles())
        );
    }

    private function events(string $type): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT default_user_id, default_value FROM track_e_default WHERE default_event_type = ?',
            [$type]
        );
    }
}
