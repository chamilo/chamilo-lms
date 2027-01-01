<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity\Listener;

use Chamilo\CoreBundle\Entity\UserRelUser;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Exception;

class UserRelUserListener
{
    public function __construct(
    ) {}

    public function prePersist(UserRelUser $userRelUser, PrePersistEventArgs $args): void
    {
        // User cannot be connected to himself
        if ($userRelUser->getFriend()->getUsername() === $userRelUser->getUser()->getUsername()) {
            throw new Exception('Invalid relation UserRelUser');
        }
    }

    public function postUpdate(UserRelUser $userRelUser, PostUpdateEventArgs $args): void
    {
        // If user accepts the relationship
        /*if (UserRelUser::USER_RELATION_TYPE_FRIEND === $userRelUser->getRelationType()) {
         * $em = $args->getEntityManager();
         * $repo = $em->getRepository(UserRelUser::class);
         * $connection = $repo->findOneBy(
         * [
         * 'user' => $userRelUser->getFriend(),
         * 'friend' => $userRelUser->getUser(),
         * 'relationType' => UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST,
         * ]
         * );
         * if (null === $connection) {
         * $connection = new UserRelUser();
         * $connection->setRelationType(UserRelUser::USER_RELATION_TYPE_FRIEND);
         * $args->getEntityManager()->persist($connection);
         * $args->getEntityManager()->flush();
         * }
         * }*/
    }

    public function postRemove(UserRelUser $userRelUser, PostRemoveEventArgs $args): void
    {
        // Deletes the other connection.
        $em = $args->getObjectManager();
        $repo = $em->getRepository(UserRelUser::class);
        $type = $userRelUser->getRelationType();
        // Each side can mark the same friendship with a different type.
        $friendshipTypes = [UserRelUser::USER_RELATION_TYPE_FRIEND, UserRelUser::USER_RELATION_TYPE_GOODFRIEND];
        $connections = $repo->findBy(
            [
                'user' => $userRelUser->getFriend(),
                'friend' => $userRelUser->getUser(),
                'relationType' => \in_array($type, $friendshipTypes, true) ? $friendshipTypes : $type,
            ]
        );

        if ([] !== $connections) {
            foreach ($connections as $connection) {
                $em->remove($connection);
            }
            $em->flush();
        }
    }
}
