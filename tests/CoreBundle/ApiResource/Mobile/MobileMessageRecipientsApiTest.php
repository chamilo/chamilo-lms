<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\ApiResource\Mobile;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;

/**
 * With the social network on and messages to every platform user off (the default), the mobile composer
 * may only find and write to the sender's confirmed friends.
 */
final class MobileMessageRecipientsApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private User $sender;
    private User $friend;
    private User $requested;
    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('message.allow_message_tool', 'true');
        $settings->updateSetting('message.allow_send_message_to_all_platform_users', 'false');
        $settings->updateSetting('social.allow_social_tool', 'true');

        $this->sender = $this->createUser('mrecip_sender');
        $this->friend = $this->createUser('mrecip_friend');
        $this->requested = $this->createUser('mrecip_requested');
        $this->stranger = $this->createUser('mrecip_stranger');

        // Accepted friendship (stored both ways) and a friend request still pending.
        $this->relate($this->sender, $this->friend, 3);
        $this->relate($this->friend, $this->sender, 3);
        $this->relate($this->sender, $this->requested, 10);
    }

    public function testRecipientSearchListsOnlyConfirmedFriends(): void
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($this->sender))
            ->request('GET', '/api/mobile_message_recipients', [
                'query' => ['q' => 'mrecip_'],
                'headers' => ['Accept' => 'application/json'],
            ])
        ;

        $this->assertResponseIsSuccessful();
        $this->assertSame([$this->friend->getId()], array_column($response->toArray(), 'id'));
    }

    public function testFriendCanBeWrittenToButOthersCannot(): void
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($this->sender));

        foreach ([[$this->friend, 201], [$this->requested, 403], [$this->stranger, 403]] as [$recipient, $status]) {
            $client->request('POST', '/api/mobile_messages', [
                'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                'json' => [
                    'recipientId' => $recipient->getId(),
                    'title' => 'Hello',
                    'content' => '<p>Hello</p>',
                ],
            ]);

            $this->assertResponseStatusCodeSame($status, $recipient->getUsername());
        }
    }

    private function relate(User $user, User $friend, int $relationType): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO user_rel_user (user_id, friend_user_id, relation_type, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?)',
            [$user->getId(), $friend->getId(), $relationType, '2026-01-01 00:00:00', '2026-01-01 00:00:00']
        );
    }
}
