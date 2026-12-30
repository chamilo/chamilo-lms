<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\MessageRepository;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends Voter<'CREATE'|'VIEW'|'EDIT'|'DELETE', Message>
 */
class MessageVoter extends Voter
{
    public const string CREATE = 'CREATE';
    public const string VIEW = 'VIEW';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly UsergroupRepository $usergroupRepository,
        private readonly UserRepository $userRepository,
        private readonly MessageRepository $messageRepository,
    ) {}

    protected function supports(string $attribute, $subject): bool
    {
        $options = [
            self::CREATE,
            self::VIEW,
            self::EDIT,
            self::DELETE,
        ];

        // if the attribute isn't one we support, return false
        if (!\in_array($attribute, $options, true)) {
            return false;
        }

        // only vote on Post objects inside this voter
        return $subject instanceof Message;
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        /** @var User $user */
        $user = $token->getUser();

        if (!$user instanceof UserInterface) {
            return false;
        }

        /** @var Message $message */
        $message = $subject;
        $isAdmin = $this->accessDecisionManager->decide($token, ['ROLE_ADMIN']);

        // CREATE is handled on its own: unlike VIEW/EDIT/DELETE below, an admin must still stay
        // within the receivers' access-URL scope (see voteOnCreate()), so it cannot share the
        // blanket "admins have access to everything" shortcut that follows.
        if (self::CREATE === $attribute) {
            return $this->voteOnCreate($message, $user, $token, $isAdmin);
        }

        // Admins have access to everything else.
        if ($isAdmin) {
            return true;
        }

        switch ($attribute) {
            case self::EDIT:
                if ($message->getSender() === $user) {
                    return true;
                }

                break;

            case self::VIEW:
                if ($message->hasUserReceiver($user) || $message->getSender() === $user) {
                    return true;
                }

                break;

            case self::DELETE:
                // @todo
                break;
                /*if ($message->hasReceiver($user) &&
                    Message::MESSAGE_TYPE_INBOX === $message->getMsgType()
                ) {
                    return true;
                }*/

                // User cannot delete.
                /*if ($message->getSender() === $user && Message::MESSAGE_TYPE_OUTBOX === $message->getMsgType()) {
                    return true;
                }*/
        }

        return false;
    }

    /**
     * $isAdmin preserves the pre-existing behaviour of letting an admin author a message as any
     * sender and into any group unchecked (unrelated to the gaps fixed here); it does NOT extend
     * to the receivers below, which are always access-URL-scoped regardless of who is sending.
     */
    private function voteOnCreate(Message $message, UserInterface $user, TokenInterface $token, bool $isAdmin): bool
    {
        $claimedSender = $message->getSender();

        if (!$isAdmin && $claimedSender !== $user) {
            return false;
        }

        // An admin authoring on behalf of a different sender still must keep that sender within
        // the current access URL/portal: the bypass above only waives the IDENTITY check, not
        // tenant isolation. isReachableAsMessageRecipient(..., true) only checks active/not-anon
        // and the access-URL scope here, since the relationship condition is skipped for an admin.
        if ($isAdmin && $claimedSender !== $user
            && (!$claimedSender instanceof User
                || !$this->userRepository->isReachableAsMessageRecipient((int) $user->getId(), (int) $claimedSender->getId(), true))
        ) {
            return false;
        }

        // A message addressed to a social group (msgType GROUP, or a group set directly) must
        // have both set, consistently -- one without the other is a forged combination, not a
        // real group message. Put/Patch re-check this on the final state via
        // securityPostDenormalize, so moving an existing message into/out of a group is blocked
        // the same way.
        $group = $message->getGroup();
        $isGroupMessage = Message::MESSAGE_TYPE_GROUP === $message->getMsgType() || null !== $group;

        if ($isGroupMessage) {
            if (Message::MESSAGE_TYPE_GROUP !== $message->getMsgType() || !$group instanceof Usergroup) {
                return false;
            }

            // A group from another portal is never reachable, admin or not: there is no
            // platform-wide bypass for this, unlike the sender/receiver checks below.
            if (!$this->usergroupRepository->isGroupInCurrentAccessUrl((int) $group->getId())) {
                return false;
            }

            if (!$isAdmin && !$this->usergroupRepository->isGroupMember((int) $group->getId(), $user)) {
                return false;
            }

            // Sender membership in the group is not enough: a group message can still list
            // explicit TO/CC receivers who were never checked, so every one of them must also be
            // a member of that same group.
            return $this->receiversAreGroupMembers($message, $group, $user);
        }

        return $this->receiversAreReachable($message, $user, $token, $isAdmin);
    }

    /**
     * CREATE only confirms the sender is the current user -- it never checked the TO/CC receivers
     * themselves, so a direct POST/PUT/PATCH could message any platform user regardless of who the
     * recipient autocomplete actually offers (the same gap legacy-ajax-02 closed for
     * message.ajax.php's send_message).
     *
     * A receiver is reachable when UserRepository::isReachableAsMessageRecipient() allows it (the
     * same rule UserCollectionStateProvider already applies to GET /api/users, i.e. whoever the
     * recipient autocomplete would offer), or as a fallback when the receiver has already sent the
     * sender a message -- replying to, or continuing a conversation with, someone who contacted
     * first must keep working even if the relationship/setting that first allowed it has since
     * changed.
     *
     * Every receiver other than the sender is checked, whatever its receiverType: a client-forged
     * type outside TO/CC (the only ones a client may legitimately set) is rejected rather than
     * silently skipped, so it cannot be used to evade the check above.
     */
    private function receiversAreReachable(Message $message, UserInterface $sender, TokenInterface $token, bool $isAdmin): bool
    {
        $senderId = (int) $sender->getId();
        $isPrivileged = $isAdmin
            || $this->accessDecisionManager->decide($token, ['ROLE_TEACHER'])
            || $this->accessDecisionManager->decide($token, ['ROLE_SESSION_MANAGER']);

        foreach ($message->getReceivers() as $messageRelUser) {
            $receiver = $messageRelUser->getReceiver();
            if (!$receiver instanceof User) {
                continue;
            }

            $receiverId = (int) $receiver->getId();
            if ($receiverId === $senderId) {
                continue;
            }

            if (!\in_array($messageRelUser->getReceiverType(), [MessageRelUser::TYPE_TO, MessageRelUser::TYPE_CC], true)) {
                return false;
            }

            if ($this->userRepository->isReachableAsMessageRecipient($senderId, $receiverId, $isPrivileged)) {
                continue;
            }

            if ($this->messageRepository->usersHaveSharedMessages($sender, $receiver)) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Companion to receiversAreReachable() for a group message: every explicit TO/CC receiver
     * must also genuinely belong to the group the message is addressed to (isActualGroupMember(),
     * not isGroupMember() -- the latter's super-admin bypass is meant for the acting sender, not
     * for judging whether a THIRD PARTY receiver is a real member), closing the gap where a
     * sender could attach a group they belong to (passing the sender-side check) while also
     * listing arbitrary unrelated receivers never validated against anything. Each receiver must
     * also still pass isReachableAsMessageRecipient(..., true): group membership does not waive
     * the receiver's own active-user/access-URL scoping, only the relationship requirement.
     *
     * $actor is the AUTHENTICATED user voting, not $message->getSender() -- the two only diverge
     * for an admin authoring on behalf of a different sender (voteOnCreate() already waives the
     * identity check for that case), and the self-exemption below must stay keyed on who is
     * really making the request, the same way receiversAreReachable() already does.
     */
    private function receiversAreGroupMembers(Message $message, Usergroup $group, UserInterface $actor): bool
    {
        $actorId = (int) $actor->getId();
        $groupId = (int) $group->getId();

        foreach ($message->getReceivers() as $messageRelUser) {
            $receiver = $messageRelUser->getReceiver();
            if (!$receiver instanceof User) {
                continue;
            }

            $receiverId = (int) $receiver->getId();
            if ($receiverId === $actorId) {
                continue;
            }

            if (!\in_array($messageRelUser->getReceiverType(), [MessageRelUser::TYPE_TO, MessageRelUser::TYPE_CC], true)) {
                return false;
            }

            if (!$this->usergroupRepository->isActualGroupMember($groupId, $receiverId)) {
                return false;
            }

            if (!$this->userRepository->isReachableAsMessageRecipient($actorId, $receiverId, true)) {
                return false;
            }
        }

        return true;
    }
}
