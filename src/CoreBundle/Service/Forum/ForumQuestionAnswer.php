<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Forum;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;

/** The first answer starts the editing window; later replies never reset it. */
final class ForumQuestionAnswer
{
    public const int DELAY_SECONDS = 1800;

    public static function cutoff(): DateTime
    {
        return (new DateTime('now', new DateTimeZone('UTC')))->modify('-'.self::DELAY_SECONDS.' seconds');
    }

    public static function unlockAt(EntityManagerInterface $entityManager, CForumThread $thread, User $user): ?DateTimeImmutable
    {
        $first = $entityManager->createQueryBuilder()
            ->select('MIN(qa_answer.postDate)')
            ->from(CForumPost::class, 'qa_answer')
            ->andWhere('qa_answer.thread = :qa_thread AND qa_answer.user = :qa_author')
            ->setParameter('qa_thread', $thread->getIid())
            ->setParameter('qa_author', $user->getId())
            ->getQuery()
            ->getSingleScalarResult()
        ;
        if (null === $first) {
            return null;
        }
        $date = $first instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($first)
            : new DateTimeImmutable((string) $first, new DateTimeZone('UTC'));

        return $date->modify('+'.self::DELAY_SECONDS.' seconds');
    }

    public static function hasUnlocked(EntityManagerInterface $entityManager, CForumThread $thread, User $user): bool
    {
        $unlockAt = self::unlockAt($entityManager, $thread, $user);

        return null !== $unlockAt && $unlockAt->getTimestamp() <= time();
    }

    public static function openingPostId(EntityManagerInterface $entityManager, CForumThread $thread): ?int
    {
        $ids = $entityManager->createQueryBuilder()
            ->select('qa_question.iid')
            ->from(CForumPost::class, 'qa_question')
            ->andWhere('qa_question.thread = :qa_thread')
            ->setParameter('qa_thread', $thread->getIid())
            ->orderBy('qa_question.postDate', 'ASC')
            ->addOrderBy('qa_question.iid', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return [] === $ids ? null : (int) $ids[0];
    }
}
