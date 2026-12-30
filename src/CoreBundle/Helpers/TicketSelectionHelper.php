<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The sessions and courses that a user who is not an administrator can choose in a ticket.
 *
 * The form lists them, and the tickets are checked with them: what the form offers has to be accepted.
 */
final readonly class TicketSelectionHelper
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * The sessions of the user in the URL, those that are over too: a ticket can be about one of them.
     *
     * @return array<int, string> titles by id
     */
    public function getSessions(int $userId, int $accessUrlId): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('s.id', 's.title')
            ->from(Session::class, 's')
            ->innerJoin('s.urls', 'urlRel')
            ->where('urlRel.url = :url')
            ->andWhere(
                's.id IN (SELECT IDENTITY(su.session) FROM '.SessionRelUser::class.' su WHERE su.user = :user AND su.movedTo IS NULL)'
                .' OR s.id IN (SELECT IDENTITY(scu.session) FROM '.SessionRelCourseRelUser::class.' scu WHERE scu.user = :user)'
            )
            ->setParameter('url', $accessUrlId)
            ->setParameter('user', $userId)
            ->orderBy('s.title', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;

        return array_column($rows, 'title', 'id');
    }

    /**
     * True for a course of the user, outside the sessions or in one of them, and for those that everybody sees.
     */
    public function canUseCourse(int $userId, int $courseId, int $accessUrlId): bool
    {
        $inSession = $this->entityManager->getRepository(SessionRelCourseRelUser::class)
            ->count(['user' => $userId, 'course' => $courseId])
        ;
        if ($inSession > 0) {
            return true;
        }

        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(urlRel.id)')
            ->from(AccessUrlRelCourse::class, 'urlRel')
            ->innerJoin('urlRel.course', 'c')
            ->where('urlRel.url = :url')
            ->andWhere('c.id = :course')
            ->andWhere(
                '(c.sticky = true AND c.deletedAt IS NULL)'
                .' OR c.id IN (SELECT IDENTITY(cu.course) FROM '.CourseRelUser::class.' cu WHERE cu.user = :user)'
            )
            ->setParameter('url', $accessUrlId)
            ->setParameter('course', $courseId)
            ->setParameter('user', $userId)
            ->getQuery()
            ->getSingleScalarResult() > 0
        ;
    }
}
