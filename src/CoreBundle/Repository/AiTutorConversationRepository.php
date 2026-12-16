<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\AiTutorConversation;
use Chamilo\CoreBundle\Entity\AiTutorMessage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AiTutorConversation>
 */
final class AiTutorConversationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AiTutorConversation::class);
    }

    public function findOneByUserCourseProvider(int $userId, int $courseId, string $provider): ?AiTutorConversation
    {
        return $this->createQueryBuilder('c')
            ->andWhere('IDENTITY(c.user) = :uid')
            ->andWhere('IDENTITY(c.course) = :cid')
            ->andWhere('c.aiProvider = :p')
            ->setParameter('uid', $userId)
            ->setParameter('cid', $courseId)
            ->setParameter('p', $provider)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    /**
     * @return AiTutorMessage[]
     */
    public function findMessages(AiTutorConversation $conversation, int $limit = 0): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('m')
            ->from(AiTutorMessage::class, 'm')
            ->andWhere('m.conversation = :c')
            ->setParameter('c', (int) $conversation->getId())
            ->orderBy('m.id', $limit > 0 ? 'DESC' : 'ASC')
        ;

        if ($limit > 0) {
            $qb->setMaxResults($limit);
        }

        $messages = $qb->getQuery()->getResult();

        return $limit > 0 ? array_reverse($messages) : $messages;
    }

    /**
     * @return AiTutorMessage[]
     */
    public function findMessagesSlice(AiTutorConversation $conversation, int $offset, int $limit): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('m')
            ->from(AiTutorMessage::class, 'm')
            ->andWhere('m.conversation = :c')
            ->setParameter('c', (int) $conversation->getId())
            ->orderBy('m.createdAt', 'ASC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(0, $limit))
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * @return AiTutorMessage[]
     */
    public function findMessagesSinceId(AiTutorConversation $conversation, int $sinceId, int $limit = 80): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('m')
            ->from(AiTutorMessage::class, 'm')
            ->andWhere('m.conversation = :c')
            ->andWhere('m.id > :sid')
            ->setParameter('c', (int) $conversation->getId())
            ->setParameter('sid', $sinceId)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * @return AiTutorMessage[]
     */
    public function findAssistantMessagesSince(AiTutorConversation $conversation, int $sinceId): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('m')
            ->from(AiTutorMessage::class, 'm')
            ->andWhere('m.conversation = :c')
            ->andWhere('m.id > :sid')
            ->andWhere('m.role = :role')
            ->setParameter('c', (int) $conversation->getId())
            ->setParameter('sid', max(0, $sinceId))
            ->setParameter('role', 'assistant')
            ->orderBy('m.id', 'ASC')
            ->setMaxResults(80)
            ->getQuery()
            ->getResult()
        ;
    }

    public function countMessages(AiTutorConversation $conversation): int
    {
        $n = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(m.id)')
            ->from(AiTutorMessage::class, 'm')
            ->andWhere('m.conversation = :c')
            ->setParameter('c', (int) $conversation->getId())
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) ($n ?? 0);
    }

    public function clearMessages(AiTutorConversation $conversation): int
    {
        return (int) $this->getEntityManager()
            ->createQueryBuilder()
            ->delete(AiTutorMessage::class, 'm')
            ->andWhere('m.conversation = :c')
            ->setParameter('c', (int) $conversation->getId())
            ->getQuery()
            ->execute()
        ;
    }

    public function getLastMessageId(AiTutorConversation $conversation): int
    {
        $id = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('MAX(m.id)')
            ->from(AiTutorMessage::class, 'm')
            ->andWhere('m.conversation = :c')
            ->setParameter('c', (int) $conversation->getId())
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) ($id ?? 0);
    }
}
