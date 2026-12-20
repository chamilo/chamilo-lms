<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository\Node;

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
