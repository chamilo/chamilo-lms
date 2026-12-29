<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\MessageRepository;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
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

    /**
     * A friend request row (relation_type 10) is created by the sender themselves and is not yet
     * confirmed by its target -- unlike relate()'s FRIEND type (3), used above. Reusing
     * getRelatedUsersCondition() unchanged for message authorization would let a user grant
     * themselves messaging rights on the spot by sending a request nobody accepted.
     */
    public function testCreateDeniesAnUnconfirmedFriendRequestTheSenderJustSent(): void
    {
        $client = self::createClient();
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'false')
        ;
        $sender = $this->createUser('msgvoter_pending_sender');
        $target = $this->createUser('msgvoter_pending_target');
        $this->relate($sender, $target, 10);

        $client->loginUser($sender);
        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $message = (new Message())->setSender($sender)->setContent('hi')->setTitle('hi')->addReceiverTo($target);
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($token, $message, [MessageVoter::CREATE]),
            'A friend request the sender just created, not yet confirmed by the target, must not unlock messaging.'
        );
    }

    /**
     * Only TO/CC are receiver types a client may legitimately set. A row of any other type must be
     * rejected outright, not silently skipped -- skipping would make the whole message pass with
     * zero receivers actually checked. allow_send_message_to_all_platform_users is enabled here
     * precisely so the only thing standing between PASS and FAIL is the receiverType check itself.
     */
    public function testCreateDeniesAReceiverWithAnUnexpectedReceiverType(): void
    {
        $client = self::createClient();
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'true')
        ;
        $sender = $this->createUser('msgvoter_forged_type_sender');
        $target = $this->createUser('msgvoter_forged_type_target');

        $client->loginUser($sender);
        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $message = (new Message())->setSender($sender)->setContent('hi')->setTitle('hi');
        $message->addReceiver((new MessageRelUser())->setReceiver($target)->setReceiverType(MessageRelUser::TYPE_WALL));

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($token, $message, [MessageVoter::CREATE]),
            'A receiver row whose type is neither TO nor CC must be rejected, not silently skipped.'
        );
    }

    /**
     * Group membership alone used to be treated as sufficient authorization for the whole
     * message: a sender could attach a group they belong to and also list an explicit receiver
     * who is not a member of that group at all, and that receiver was never checked.
     */
    public function testCreateDeniesAGroupMessageThatAlsoListsAReceiverOutsideTheGroup(): void
    {
        $client = self::createClient();
        $sender = $this->createUser('msgvoter_group_sender');
        $groupMember = $this->createUser('msgvoter_group_member');
        $outsider = $this->createUser('msgvoter_group_outsider');

        $group = $this->createUserGroup('msgvoter group');
        $usergroupRepository = self::getContainer()->get(UsergroupRepository::class);
        $usergroupRepository->addUserToGroup((int) $sender->getId(), (int) $group->getId(), Usergroup::GROUP_USER_PERMISSION_READER);
        $usergroupRepository->addUserToGroup((int) $groupMember->getId(), (int) $group->getId(), Usergroup::GROUP_USER_PERMISSION_READER);

        $client->loginUser($sender);
        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $onlyMember = (new Message())
            ->setSender($sender)->setContent('hi')->setTitle('hi')
            ->setGroup($group)->setMsgType(Message::MESSAGE_TYPE_GROUP)
            ->addReceiverTo($groupMember)
        ;
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($token, $onlyMember, [MessageVoter::CREATE]),
            'A group message to a fellow member of the same group must still be allowed.'
        );

        $withOutsider = (new Message())
            ->setSender($sender)->setContent('hi')->setTitle('hi')
            ->setGroup($group)->setMsgType(Message::MESSAGE_TYPE_GROUP)
            ->addReceiverTo($groupMember)
            ->addReceiverTo($outsider)
        ;
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($token, $withOutsider, [MessageVoter::CREATE]),
            'Attaching a group the sender belongs to must not smuggle in a receiver outside that group.'
        );
    }

    /**
     * Genuine group membership does not waive a receiver's own access-URL scoping: a group
     * message must still fail isReachableAsMessageRecipient(..., true) for a member who only
     * exists on another portal.
     */
    public function testCreateDeniesAGroupReceiverWhoOnlyExistsOnAnotherAccessUrl(): void
    {
        $client = self::createClient();
        $sender = $this->createUser('msgvoter_group_url_sender');
        $client->loginUser($sender);
        $groupMember = $this->createUser('msgvoter_group_url_member');

        $group = $this->createUserGroup('msgvoter group url');
        $usergroupRepository = self::getContainer()->get(UsergroupRepository::class);
        $usergroupRepository->addUserToGroup((int) $sender->getId(), (int) $group->getId(), Usergroup::GROUP_USER_PERMISSION_READER);
        $usergroupRepository->addUserToGroup((int) $groupMember->getId(), (int) $group->getId(), Usergroup::GROUP_USER_PERMISSION_READER);

        $em = $this->getEntityManager();
        $otherUrl = (new AccessUrl())->setUrl('https://msgvoter-group-other-portal.example.com/')->setActive(1);
        $em->persist($otherUrl);
        $em->flush();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE access_url_rel_user SET access_url_id = ? WHERE user_id = ?',
            [$otherUrl->getId(), $groupMember->getId()]
        );

        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $message = (new Message())
            ->setSender($sender)->setContent('hi')->setTitle('hi')
            ->setGroup($group)->setMsgType(Message::MESSAGE_TYPE_GROUP)
            ->addReceiverTo($groupMember)
        ;
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($token, $message, [MessageVoter::CREATE]),
            'A genuine group member who only exists on another portal must still be denied.'
        );
    }

    /**
     * The group itself must belong to the current access URL: a group moved to another portal
     * must not be usable to message through even by its own (unchanged) member rows.
     */
    public function testCreateDeniesAGroupMessageWhenTheGroupItselfIsOnAnotherAccessUrl(): void
    {
        $client = self::createClient();
        $sender = $this->createUser('msgvoter_group_wrongurl_sender');
        $client->loginUser($sender);
        $groupMember = $this->createUser('msgvoter_group_wrongurl_member');

        $group = $this->createUserGroup('msgvoter group wrong url');
        $usergroupRepository = self::getContainer()->get(UsergroupRepository::class);
        $usergroupRepository->addUserToGroup((int) $sender->getId(), (int) $group->getId(), Usergroup::GROUP_USER_PERMISSION_READER);
        $usergroupRepository->addUserToGroup((int) $groupMember->getId(), (int) $group->getId(), Usergroup::GROUP_USER_PERMISSION_READER);

        $em = $this->getEntityManager();
        $otherUrl = (new AccessUrl())->setUrl('https://msgvoter-group-moved-portal.example.com/')->setActive(1);
        $em->persist($otherUrl);
        $em->flush();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE access_url_rel_usergroup SET access_url_id = ? WHERE usergroup_id = ?',
            [$otherUrl->getId(), $group->getId()]
        );

        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $message = (new Message())
            ->setSender($sender)->setContent('hi')->setTitle('hi')
            ->setGroup($group)->setMsgType(Message::MESSAGE_TYPE_GROUP)
            ->addReceiverTo($groupMember)
        ;
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($token, $message, [MessageVoter::CREATE]),
            'A group that was moved off the current access URL must not be usable to message through.'
        );
    }

    /**
     * isGroupMember()'s super-admin bypass is meant for the acting sender, not for judging
     * whether a RECEIVER is a genuine member -- a receiver who is a global admin but was never
     * added to the group must still be denied.
     */
    public function testCreateDeniesAGroupReceiverWhoIsNotAnActualMemberEvenIfGlobalAdmin(): void
    {
        $client = self::createClient();
        $sender = $this->createUser('msgvoter_group_strict_sender');
        $globalAdminNotMember = $this->createUser('msgvoter_group_strict_global_admin', '', '', 'ROLE_GLOBAL_ADMIN');

        $group = $this->createUserGroup('msgvoter group strict');
        $usergroupRepository = self::getContainer()->get(UsergroupRepository::class);
        $usergroupRepository->addUserToGroup((int) $sender->getId(), (int) $group->getId(), Usergroup::GROUP_USER_PERMISSION_READER);
        // $globalAdminNotMember is deliberately never added to the group.

        $client->loginUser($sender);
        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $message = (new Message())
            ->setSender($sender)->setContent('hi')->setTitle('hi')
            ->setGroup($group)->setMsgType(Message::MESSAGE_TYPE_GROUP)
            ->addReceiverTo($globalAdminNotMember)
        ;
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($token, $message, [MessageVoter::CREATE]),
            "isGroupMember()'s super-admin bypass must not leak into judging whether a RECEIVER is a genuine member."
        );
    }

    /**
     * The blanket "admins have access to everything" shortcut must not extend to the receivers of
     * a CREATE: an admin still must not reach a user who only exists on another access URL/portal,
     * the same tenant-isolation rule canSendMessageTo() already enforces for the legacy AJAX path.
     */
    public function testCreateKeepsAnAdminWithinTheCurrentAccessUrlEvenThoughSenderAndGroupChecksAreSkipped(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $client->loginUser($admin);

        $em = $this->getEntityManager();
        $otherUrl = (new AccessUrl())->setUrl('https://msgvoter-other-portal.example.com/')->setActive(1);
        $em->persist($otherUrl);
        $em->flush();

        $userOnOtherUrl = $this->createUser('msgvoter_other_portal_user');
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE access_url_rel_user SET access_url_id = ? WHERE user_id = ?',
            [$otherUrl->getId(), $userOnOtherUrl->getId()]
        );
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'true')
        ;

        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $message = (new Message())->setSender($admin)->setContent('hi')->setTitle('hi')->addReceiverTo($userOnOtherUrl);
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($token, $message, [MessageVoter::CREATE]),
            'An admin of one portal must not reach a user who only exists on another portal through the API either.'
        );
    }

    /**
     * The admin bypass on the sender-identity check (an admin may author a message as any
     * sender) must not become an impersonation vector for a sender who only exists on another
     * portal: the self-exemption inside the receiver loops must key on the AUTHENTICATED admin,
     * not on $message->getSender(), and voteOnCreate() itself must verify a forged sender is
     * within the current access URL before anything else runs.
     */
    public function testCreateDeniesAnAdminAuthoringOnBehalfOfASenderWhoOnlyExistsOnAnotherAccessUrl(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $client->loginUser($admin);

        $em = $this->getEntityManager();
        $otherUrl = (new AccessUrl())->setUrl('https://msgvoter-forged-sender-portal.example.com/')->setActive(1);
        $em->persist($otherUrl);
        $em->flush();

        $forgedSender = $this->createUser('msgvoter_forged_sender_other_url');
        $receiver = $this->createUser('msgvoter_forged_sender_receiver');
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE access_url_rel_user SET access_url_id = ? WHERE user_id = ?',
            [$otherUrl->getId(), $forgedSender->getId()]
        );
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'true')
        ;

        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $message = (new Message())->setSender($forgedSender)->setContent('hi')->setTitle('hi')->addReceiverTo($receiver);
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($token, $message, [MessageVoter::CREATE]),
            'An admin must not author a message as a sender who only exists on another portal.'
        );
    }

    /**
     * Positive counterpart: an admin authoring on behalf of a different sender who IS within the
     * current access URL keeps working -- the fix above narrows tenant isolation, it must not
     * also take away the pre-existing "admin composes as another user" capability.
     */
    public function testCreateAllowsAnAdminAuthoringOnBehalfOfASenderOnTheSameAccessUrl(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $client->loginUser($admin);

        $otherSender = $this->createUser('msgvoter_admin_composed_sender');
        $receiver = $this->createUser('msgvoter_admin_composed_receiver');
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('message.allow_send_message_to_all_platform_users', 'true')
        ;

        $voter = self::getContainer()->get(MessageVoter::class);
        $token = self::getContainer()->get(TokenStorageInterface::class)->getToken();

        $message = (new Message())->setSender($otherSender)->setContent('hi')->setTitle('hi')->addReceiverTo($receiver);
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote($token, $message, [MessageVoter::CREATE]),
            'An admin composing as a same-portal sender must keep working.'
        );
    }

    private function relate(User $user, User $friend, int $relationType = 3): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO user_rel_user (user_id, friend_user_id, relation_type, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?)',
            [$user->getId(), $friend->getId(), $relationType, '2026-01-01 00:00:00', '2026-01-01 00:00:00']
        );
    }
}
