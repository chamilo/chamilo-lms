<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\User;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\UserDeletedEvent;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use TicketManager;

/**
 * Deletes the accounts, in a reversible way or for good.
 *
 * It does not check who asks for it: that is up to the caller.
 */
final class UserDeleter
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly UserHelper $userHelper,
        private readonly EventDispatcherInterface $eventDispatcher,
        #[Autowire('%deny_delete_users%')]
        private readonly bool $denyDeleteUsers,
    ) {}

    /**
     * The only teacher of a course cannot be deleted, nor anybody when the platform is set so.
     */
    public function canDelete(int $userId): bool
    {
        if ($userId <= 0 || $this->denyDeleteUsers) {
            return false;
        }

        $coursesWithoutOtherTeacher = $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(CourseRelUser::class, 'r')
            ->where('r.user = :user')
            ->andWhere('r.status = :teacher')
            ->andWhere(
                'NOT EXISTS (SELECT o.id FROM '.CourseRelUser::class.' o
                    WHERE o.course = r.course AND o.status = :teacher AND o.id <> r.id)'
            )
            ->setParameter('user', $userId)
            ->setParameter('teacher', CourseRelUser::TEACHER)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return 0 === (int) $coursesWithoutOtherTeacher;
    }

    /**
     * @param bool $destroy true to delete it for good: what the user created goes to the fallback user
     *
     * @return bool false when the user does not exist or cannot be deleted
     */
    public function delete(int $userId, bool $destroy = false): bool
    {
        $user = $this->canDelete($userId) ? $this->userRepository->find($userId) : null;
        if (null === $user) {
            return false;
        }

        $deleteType = $destroy ? UserDeletedEvent::DELETE_TYPE_HARD : UserDeletedEvent::DELETE_TYPE_SOFT;
        if (!$destroy) {
            $data = [
                'user' => $user,
                'deleteType' => $deleteType,
                'userId' => $userId,
                'actorId' => $this->userHelper->getCurrentId(),
            ];
            $this->eventDispatcher->dispatch(new UserDeletedEvent($data, AbstractEvent::TYPE_PRE), Events::USER_DELETED);
            $this->userRepository->deleteUser($user);
            $this->eventDispatcher->dispatch(new UserDeletedEvent($data, AbstractEvent::TYPE_POST), Events::USER_DELETED);

            return true;
        }

        $fallbackId = (int) $this->userRepository->getFallbackUser()?->getId();
        $reassignedIds = $this->reassignCreatedUsers($userId, $fallbackId);
        $this->eventDispatcher->dispatch(
            new UserDeletedEvent(['user' => $user, 'deleteType' => $deleteType], AbstractEvent::TYPE_PRE),
            Events::USER_DELETED
        );

        // The subscribers no longer have the user once it is deleted.
        $data = [
            'deleteType' => $deleteType,
            'userId' => $userId,
            'email' => $user->getEmail(),
            'username' => $user->getUsername(),
            'userInfo' => api_get_user_info($userId),
            'affectedIds' => $reassignedIds,
            'fallbackId' => $fallbackId,
            'actorId' => $this->userHelper->getCurrentId(),
        ];
        // The tickets assigned to the user would be deleted with him.
        TicketManager::deleteUserFromTicketSystem($userId);
        $this->userRepository->deleteUser($user, true);
        $this->eventDispatcher->dispatch(new UserDeletedEvent($data, AbstractEvent::TYPE_POST), Events::USER_DELETED);

        return true;
    }

    /**
     * @return list<int> ids of the users who had this creator
     */
    private function reassignCreatedUsers(int $creatorId, int $fallbackId): array
    {
        if (0 === $fallbackId || $fallbackId === $creatorId) {
            return [];
        }

        $userIds = array_map('intval', $this->entityManager->createQueryBuilder()
            ->select('u.id')
            ->from(User::class, 'u')
            ->where('u.creatorId = :creator')
            ->andWhere('u.id <> :fallback')
            ->setParameter('creator', $creatorId)
            ->setParameter('fallback', $fallbackId)
            ->getQuery()
            ->getSingleColumnResult());
        $this->entityManager->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.creatorId', ':fallback')
            ->where('u.creatorId = :creator')
            ->andWhere('u.id <> :fallback')
            ->setParameter('creator', $creatorId)
            ->setParameter('fallback', $fallbackId)
            ->getQuery()
            ->execute()
        ;

        return $userIds;
    }
}
