<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\SocialContactLimitHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * @implements ProcessorInterface<UserRelUser, UserRelUser|void>
 */
final class UserRelUserStateProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ProcessorInterface $persistProcessor,
        private readonly ProcessorInterface $removeProcessor,
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly UserHelper $userHelper,
        private readonly SocialContactLimitHelper $contactLimit,
    ) {}

    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): ?UserRelUser
    {
        if ($operation instanceof DeleteOperationInterface) {
            return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
        }

        if ($operation instanceof Post) {
            if (UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST === $data->getRelationType()
                && !$this->contactLimit->consume($data->getUser())
            ) {
                throw new TooManyRequestsHttpException(null, 'Too many invitations or messages sent. Please try again later.');
            }

            return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        }

        $this->assertValidUpdate($data, $context['previous_data'] ?? null);

        // Both sides of the friendship are stored, or none.
        return $this->entityManager->wrapInTransaction(
            function () use ($data, $operation, $uriVariables, $context): UserRelUser {
                $result = $this->persistProcessor->process($data, $operation, $uriVariables, $context);

                \assert($result instanceof UserRelUser);

                if (UserRelUser::USER_RELATION_TYPE_FRIEND === $result->getRelationType()) {
                    $this->ensureInverseFriendship($result);
                }

                return $result;
            }
        );
    }

    private function findInverse(UserRelUser $relation, array $relationTypes): ?UserRelUser
    {
        return $this->entityManager->getRepository(UserRelUser::class)->findOneBy([
            'user' => $relation->getFriend(),
            'friend' => $relation->getUser(),
            'relationType' => $relationTypes,
        ]);
    }

    private function ensureInverseFriendship(UserRelUser $friendship): void
    {
        if (null !== $this->findInverse($friendship, UserRelUser::FRIENDSHIP_TYPES)) {
            return;
        }

        // When both users sent a request, accepting one accepts the other.
        $inverse = $this->findInverse($friendship, [UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST])
            ?? (new UserRelUser())->setUser($friendship->getFriend())->setFriend($friendship->getUser());

        $inverse->setRelationType(UserRelUser::USER_RELATION_TYPE_FRIEND);
        $this->entityManager->persist($inverse);
        $this->entityManager->flush();
    }

    /**
     * The voter checks who may edit the stored relation; this checks what the change may contain.
     */
    private function assertValidUpdate(UserRelUser $relation, mixed $previous): void
    {
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        if (!$previous instanceof UserRelUser) {
            throw new AccessDeniedHttpException('The relation to update could not be verified.');
        }

        if ($relation->getUser()->getId() !== $previous->getUser()->getId()
            || $relation->getFriend()->getId() !== $previous->getFriend()->getId()
        ) {
            throw new AccessDeniedHttpException('The users of a relation cannot be changed.');
        }

        // Human resources, boss and similar relations are managed by administrators only.
        foreach ([$previous, $relation] as $state) {
            if (!\in_array($state->getRelationType(), UserRelUser::EDITABLE_SOCIAL_TYPES, true)) {
                throw new AccessDeniedHttpException('This relation type cannot be set.');
            }
        }

        if (UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST === $previous->getRelationType()
            && UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST !== $relation->getRelationType()
            && $previous->getFriend()->getId() !== $this->userHelper->getCurrent()?->getId()
        ) {
            throw new AccessDeniedHttpException('Only the recipient can accept a friend request.');
        }

        // Without a request to accept, the other user must still hold the friendship.
        if (UserRelUser::USER_RELATION_TYPE_FRIEND === $relation->getRelationType()
            && UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST !== $previous->getRelationType()
            && null === $this->findInverse($relation, UserRelUser::FRIENDSHIP_TYPES)
        ) {
            throw new AccessDeniedHttpException('A friendship needs the consent of both users.');
        }
    }
}
