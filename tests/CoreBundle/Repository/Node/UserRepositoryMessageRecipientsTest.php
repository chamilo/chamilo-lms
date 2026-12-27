<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository\Node;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Who a user may write to when the social network is on and messages to every platform user are not
 * allowed (the default): only confirmed friends and good friends. This list feeds the message
 * composer's recipient search (web and mobile) and the mobile send check.
 */
final class UserRepositoryMessageRecipientsTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        // findUsersToSendMessage() reads platform settings through the legacy api_get_setting().
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/messages/new_message.php');
        $request->setSession($httpSession);
        Container::setRequest($request);

        $settings = $container->get(SettingsManager::class);
        $settings->updateSetting('message.allow_message_tool', 'true');
        $settings->updateSetting('message.allow_send_message_to_all_platform_users', 'false');
        $settings->updateSetting('social.allow_social_tool', 'true');
    }

    #[DataProvider('relationProvider')]
    public function testOnlyConfirmedFriendsAreRecipients(int $relationType, bool $isRecipient): void
    {
        $sender = $this->createUser('recipients_sender');
        $other = $this->createUser('recipients_other');
        $stranger = $this->createUser('recipients_stranger');
        $this->relate($sender, $other, $relationType);

        $ids = $this->recipientIds($sender, 'recipients_');

        $this->assertSame($isRecipient, \in_array($other->getId(), $ids, true));
        $this->assertNotContains($sender->getId(), $ids, 'The sender is never a recipient of their own search.');
        $this->assertNotContains($stranger->getId(), $ids, 'A user without any relation is never a recipient.');
    }

    public static function relationProvider(): iterable
    {
        yield 'friend' => [3, true];

        yield 'good friend' => [4, true];

        yield 'deleted' => [6, false];

        yield 'hr manager' => [7, false];

        yield 'boss' => [8, false];

        yield 'hr manager request' => [9, false];

        yield 'friend request' => [10, false];
    }

    public function testRelationOnlyGivesAccessToTheSideThatOwnsIt(): void
    {
        $sender = $this->createUser('recipients_sender');
        $other = $this->createUser('recipients_other');
        // One-way row (sender -> other): other is a recipient for sender, not the reverse.
        $this->relate($sender, $other, 3);

        $this->assertContains($other->getId(), $this->recipientIds($sender, 'recipients_'));
        $this->assertNotContains($sender->getId(), $this->recipientIds($other, 'recipients_'));
    }

    public function testFriendsOfOtherUsersAreNotRecipients(): void
    {
        $sender = $this->createUser('recipients_sender');
        $friend = $this->createUser('recipients_friend');
        $third = $this->createUser('recipients_third');
        $this->relate($sender, $friend, 3);
        $this->relate($friend, $sender, 3);
        $this->relate($friend, $third, 3);
        $this->relate($third, $friend, 3);

        $ids = $this->recipientIds($sender, 'recipients_');

        $this->assertSame([$friend->getId()], $ids);
    }

    public function testSearchFilterStillApplies(): void
    {
        $sender = $this->createUser('recipients_sender');
        $alice = $this->createUser('recipients_alice');
        $bob = $this->createUser('recipients_bob');
        $this->relate($sender, $alice, 3);
        $this->relate($sender, $bob, 3);

        $this->assertSame([$alice->getId()], $this->recipientIds($sender, 'alice'));
    }

    /**
     * message.ajax.php's send_message action trusted the request's user_id with no relationship
     * check at all, so any logged-in user could be CSRF'd (or simply call the endpoint directly)
     * into messaging an arbitrary recipient even though the composer only ever offers friends
     * (refs legacy-ajax-02). canSendMessageTo() is the server-side re-check added for that caller;
     * it must agree with findUsersToSendMessage() on who is reachable.
     */
    public function testCanSendMessageToDeniesAStrangerButAllowsAConfirmedFriend(): void
    {
        $repo = self::getContainer()->get(UserRepository::class);
        $sender = $this->createUser('cansend_sender');
        $friend = $this->createUser('cansend_friend');
        $stranger = $this->createUser('cansend_stranger');
        $this->relate($sender, $friend, 3);
        $this->relate($friend, $sender, 3);

        self::assertTrue($repo->canSendMessageTo((int) $sender->getId(), (int) $friend->getId()));
        self::assertFalse($repo->canSendMessageTo((int) $sender->getId(), (int) $stranger->getId()));
    }

    public function testCanSendMessageToNeverAllowsMessagingOneself(): void
    {
        $repo = self::getContainer()->get(UserRepository::class);
        $sender = $this->createUser('cansend_self');

        self::assertFalse($repo->canSendMessageTo((int) $sender->getId(), (int) $sender->getId()));
    }

    public function testCanSendMessageToAllowsAnyoneOnceSendingToAllPlatformUsersIsEnabled(): void
    {
        $repo = self::getContainer()->get(UserRepository::class);
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'true')
        ;
        $sender = $this->createUser('cansend_open_sender');
        $stranger = $this->createUser('cansend_open_stranger');

        self::assertTrue($repo->canSendMessageTo((int) $sender->getId(), (int) $stranger->getId()));
    }

    public function testCanSendMessageToAlwaysAllowsAPlatformAdminRegardlessOfRelation(): void
    {
        $repo = self::getContainer()->get(UserRepository::class);
        $admin = $this->getAdmin();
        $stranger = $this->createUser('cansend_admin_stranger');
        // isPlatformAdmin() reads the authenticated token, so the admin must actually be logged in
        // (message.ajax.php always calls canSendMessageTo() for api_get_user_id(), the current user).
        self::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );

        self::assertTrue($repo->canSendMessageTo((int) $admin->getId(), (int) $stranger->getId()));
    }

    /**
     * findUsersToSendMessage() applies addAccessUrlQueryBuilder() unconditionally, for every
     * caller including a platform admin: in multi-URL mode, the current portal is still a hard
     * boundary. canSendMessageTo() used to skip this filter entirely for an admin (an early
     * return before the access-URL scoped query was even built), which would have let a portal
     * admin message a user who only exists on a different portal.
     */
    public function testCanSendMessageToStaysWithinTheCurrentAccessUrlEvenForAPlatformAdmin(): void
    {
        $repo = self::getContainer()->get(UserRepository::class);
        $admin = $this->getAdmin();
        self::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($admin, 'main', $admin->getRoles())
        );

        $em = $this->getEntityManager();
        $otherUrl = (new AccessUrl())->setUrl('https://cansend-other-portal.example.com/')->setActive(1);
        $em->persist($otherUrl);
        $em->flush();

        // createUser() registers on the default portal; move the user to the other one, like a
        // real user who only ever registered on that other portal.
        $userOnOtherUrl = $this->createUser('cansend_other_portal_user');
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE access_url_rel_user SET access_url_id = ? WHERE user_id = ?',
            [$otherUrl->getId(), $userOnOtherUrl->getId()]
        );
        // Even wide open (sendToAll), the portal boundary must still apply.
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'true')
        ;

        self::assertFalse(
            $repo->canSendMessageTo((int) $admin->getId(), (int) $userOnOtherUrl->getId()),
            'An admin of one portal must not reach a user who only exists on another portal.'
        );
    }

    public function testMessageAjaxSendMessageSourceReChecksTheRecipientServerSide(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../../public/main/inc/ajax/message.ajax.php');
        $start = strpos($source, "case 'send_message':");
        self::assertNotFalse($start, 'send_message case is missing from message.ajax.php');
        $end = strpos($source, 'break;', $start);
        self::assertNotFalse($end);
        $caseBody = substr($source, $start, $end - $start);

        self::assertStringContainsString(
            "'POST' !== (\$_SERVER['REQUEST_METHOD']",
            $caseBody,
            'send_message must stay POST-only so CsrfProtectionListener covers it.'
        );
        self::assertStringContainsString(
            '->canSendMessageTo(',
            $caseBody,
            'send_message must re-check the recipient server-side instead of trusting the request.'
        );
    }

    private function relate(User $user, User $friend, int $relationType): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO user_rel_user (user_id, friend_user_id, relation_type, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?)',
            [$user->getId(), $friend->getId(), $relationType, '2026-01-01 00:00:00', '2026-01-01 00:00:00']
        );
    }

    /**
     * @return int[]
     */
    private function recipientIds(User $sender, string $search): array
    {
        $repo = self::getContainer()->get(UserRepository::class);

        return array_map(
            static fn (User $user): int => (int) $user->getId(),
            $repo->findUsersToSendMessage((int) $sender->getId(), $search)
        );
    }
}
