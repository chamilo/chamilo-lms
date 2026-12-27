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

        // Admins have access to everything.
        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        /** @var Message $message */
        $message = $subject;

        switch ($attribute) {
            case self::CREATE:
                if ($message->getSender() !== $user) {
                    return false;
                }

                // A message addressed to a social group (msgType GROUP, or a group set directly)
                // is only allowed from a member of that group; Put/Patch re-check this on the
                // final state via securityPostDenormalize, so moving an existing message into a
                // group the sender does not belong to is blocked the same way.
                $group = $message->getGroup();
                if (
                    (Message::MESSAGE_TYPE_GROUP === $message->getMsgType() || null !== $group)
                    && (!$group instanceof Usergroup || !$this->usergroupRepository->isGroupMember((int) $group->getId(), $user))
                ) {
                    return false;
                }

                if (null !== $group) {
                    // Group membership, checked above, is the receiver-level authorization for a
                    // group message.
                    return true;
                }

                return $this->receiversAreReachable($message, $user, $token);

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
     * CREATE above only confirms the sender is the current user (and, for a group message, that
     * they belong to the group) -- it never checked the TO/CC receivers themselves, so a direct
     * POST/PUT/PATCH could message any platform user regardless of who the recipient autocomplete
     * actually offers (the same gap legacy-ajax-02 closed for message.ajax.php's send_message).
     *
     * A receiver is reachable when UserRepository::isReachableAsMessageRecipient() allows it (the
     * same rule UserCollectionStateProvider already applies to GET /api/users, i.e. whoever the
     * recipient autocomplete would offer), or as a fallback when the receiver has already sent the
     * sender a message -- replying to, or continuing a conversation with, someone who contacted
     * first must keep working even if the relationship/setting that first allowed it has since
     * changed.
     */
    private function receiversAreReachable(Message $message, User $sender, TokenInterface $token): bool
    {
        $senderId = (int) $sender->getId();
        $isPrivileged = $this->accessDecisionManager->decide($token, ['ROLE_TEACHER'])
            || $this->accessDecisionManager->decide($token, ['ROLE_SESSION_MANAGER']);

        foreach ($message->getReceivers() as $messageRelUser) {
            if (!\in_array($messageRelUser->getReceiverType(), [MessageRelUser::TYPE_TO, MessageRelUser::TYPE_CC], true)) {
                continue;
            }

            $receiver = $messageRelUser->getReceiver();
            if (!$receiver instanceof User) {
                continue;
            }

            $receiverId = (int) $receiver->getId();
            if ($receiverId === $senderId) {
                continue;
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
}
