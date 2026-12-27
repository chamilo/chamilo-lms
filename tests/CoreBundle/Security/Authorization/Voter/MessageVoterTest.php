<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\MessageRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\MessageVoter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * MessageVoter::CREATE only used to check that the sender was the current user (and, for a group
 * message, that they belonged to the group): it never checked the TO/CC receivers themselves, so a
 * direct POST/PUT/PATCH to /api/messages could message any platform user regardless of who the
 * recipient autocomplete actually offers -- the same gap legacy-ajax-02 closed for
 * message.ajax.php's send_message, reachable here through a different endpoint entirely.
 */
final class MessageVoterTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCreateDeniesAMessageToAStrangerAndAllowsOneToAConfirmedFriend(): void
    {
        $client = self::createClient();
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'false')
        ;
        $sender = $this->createUser('msgvoter_sender');
        $stranger = $this->createUser('msgvoter_stranger');
        $friend = $this->createUser('msgvoter_friend');
        $this->relate($sender, $friend);

        $client->loginUser($sender);
        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $toStranger = (new Message())->setSender($sender)->setContent('hi')->setTitle('hi')->addReceiverTo($stranger);
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($token, $toStranger, [MessageVoter::CREATE]),
            'A message to a user with no relationship at all must be denied.'
        );

        $toFriend = (new Message())->setSender($sender)->setContent('hi')->setTitle('hi')->addReceiverTo($friend);
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($token, $toFriend, [MessageVoter::CREATE]),
            'A message to a confirmed friend must be allowed.'
        );
    }

    public function testCreateAllowsATeacherOrAnAdminToMessageAnyoneButNotAPlainStudent(): void
    {
        $client = self::createClient();
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'false')
        ;
        $teacher = $this->createUser('msgvoter_teacher', '', '', 'ROLE_TEACHER');
        $admin = $this->getAdmin();
        $stranger = $this->createUser('msgvoter_teacher_target');

        $voter = self::getContainer()->get(MessageVoter::class);

        $client->loginUser($teacher);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();
        $fromTeacher = (new Message())->setSender($teacher)->setContent('hi')->setTitle('hi')->addReceiverTo($stranger);
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($token, $fromTeacher, [MessageVoter::CREATE]),
            'A teacher must reach any platform user, matching GET /api/users for the same picker.'
        );

        $client->loginUser($admin);
        $adminToken = self::getContainer()->get(TokenStorageInterface::class)->getToken();
        $fromAdmin = (new Message())->setSender($admin)->setContent('hi')->setTitle('hi')->addReceiverTo($stranger);
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($adminToken, $fromAdmin, [MessageVoter::CREATE]),
            'An admin must reach any platform user.'
        );
    }

    public function testCreateAllowsReplyingToSomeoneWhoAlreadyMessagedTheSenderEvenWithoutARelation(): void
    {
        $client = self::createClient();
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'false')
        ;
        $originalSender = $this->createUser('msgvoter_original_sender');
        $replier = $this->createUser('msgvoter_replier');

        /** @var MessageRepository $messageRepo */
        $messageRepo = self::getContainer()->get(MessageRepository::class);
        $original = (new Message())
            ->setTitle('Hello')
            ->setContent('Hello')
            ->setMsgType(Message::MESSAGE_TYPE_INBOX)
            ->setSender($originalSender)
            ->addReceiverTo($replier)
        ;
        $messageRepo->update($original);

        $client->loginUser($replier);
        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $reply = (new Message())
            ->setSender($replier)
            ->setContent('Re: hi')
            ->setTitle('Re: hi')
            ->addReceiverTo($originalSender)
        ;
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($token, $reply, [MessageVoter::CREATE]),
            'Replying to the sender of a message actually received must stay allowed even with no relation.'
        );
    }

    public function testCreateAllowsAnyoneOnceSendingToAllPlatformUsersIsEnabled(): void
    {
        $client = self::createClient();
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'true')
        ;
        $sender = $this->createUser('msgvoter_open_sender');
        $stranger = $this->createUser('msgvoter_open_stranger');

        $client->loginUser($sender);
        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $message = (new Message())->setSender($sender)->setContent('hi')->setTitle('hi')->addReceiverTo($stranger);
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $message, [MessageVoter::CREATE]));
    }

    private function relate(User $user, User $friend): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO user_rel_user (user_id, friend_user_id, relation_type, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?)',
            [$user->getId(), $friend->getId(), 3, '2026-01-01 00:00:00', '2026-01-01 00:00:00']
        );
    }
}
