<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\CampusConnect;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;

/** Portal membership is required even for global administrators. */
final class AcademicAccess
{
    public const LIMIT = 200;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrl $portal,
        private readonly User $actor,
        private readonly bool $admin,
    ) {}

    public function canEnter(): bool
    {
        return $this->actor->isActive() && !$this->actor->isInvitee() && $this->onPortal($this->actor);
    }

    public function canManage(): bool
    {
        return $this->admin || $this->actor->isHRM();
    }

    public function onPortal(User $user): bool
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(r.id)')->from(AccessUrlRelUser::class, 'r')
            ->where('r.user = :user')->andWhere('r.url = :portal')
            ->setParameter('user', (int) $user->getId())->setParameter('portal', $this->portal)
            ->getQuery()->getSingleScalarResult() > 0
        ;
    }

    /**
     * @return list<Course>
     */
    public function courses(): array
    {
        $qb = $this->em->createQueryBuilder()->select('DISTINCT c')->from(Course::class, 'c')
            ->innerJoin('c.urls', 'p')->where('p.url = :portal')->setParameter('portal', $this->portal)
        ;
        if (!$this->admin) {
            $qb->innerJoin('c.users', 'r')->andWhere('r.user = :actor')->andWhere('r.status = :teacher')
                ->setParameter('actor', $this->actor)->setParameter('teacher', CourseRelUser::TEACHER)
            ;
        }

        return $qb->orderBy('c.title', 'ASC')->addOrderBy('c.id', 'ASC')
            ->setMaxResults(self::LIMIT + 1)->getQuery()->getResult()
        ;
    }

    public function course(int $id): ?Course
    {
        $course = $this->em->createQueryBuilder()->select('c')->from(Course::class, 'c')
            ->innerJoin('c.urls', 'p')->where('p.url = :portal')->andWhere('c.id = :id')
            ->setParameter('portal', $this->portal)->setParameter('id', $id)->getQuery()->getOneOrNullResult()
        ;
        if (!$course instanceof Course || !($this->admin || $course->hasUserAsTeacher($this->actor))) {
            return null;
        }

        return $course;
    }

    public static function publishable(Course $course): bool
    {
        return \in_array($course->getVisibility(), [Course::REGISTERED, Course::OPEN_PLATFORM, Course::OPEN_WORLD], true);
    }

    /**
     * @return list<User>
     */
    public function students(): array
    {
        if (!$this->canManage()) {
            return [];
        }
        $qb = $this->em->createQueryBuilder()->select('DISTINCT u')->from(User::class, 'u')
            ->innerJoin('u.portals', 'p')->where('p.url = :portal')->andWhere('u.active = :active')
            ->andWhere('u.roles LIKE :student')->setParameter('student', '%"ROLE_STUDENT"%')
            ->setParameter('portal', $this->portal)->setParameter('active', User::ACTIVE)
        ;
        if (!$this->admin) {
            $qb->innerJoin(UserRelUser::class, 'r', Join::WITH, 'r.user = u')
                ->andWhere('r.friend = :actor')->andWhere('r.relationType = :relation')
                ->setParameter('actor', $this->actor)->setParameter('relation', UserRelUser::USER_RELATION_TYPE_HRM)
            ;
        }

        return array_values(array_filter(
            $qb->orderBy('u.lastname', 'ASC')->addOrderBy('u.firstname', 'ASC')->addOrderBy('u.id', 'ASC')
                ->setMaxResults(self::LIMIT + 1)->getQuery()->getResult(),
            static fn (User $user): bool => $user->isStudent() && !$user->isInvitee()
        ));
    }

    public function student(int $id): ?User
    {
        if (!$this->canManage()) {
            return null;
        }
        $user = $this->em->getRepository(User::class)->find($id);
        if (!$user instanceof User || !$user->isActive() || !$user->isStudent() || $user->isInvitee() || !$this->onPortal($user)) {
            return null;
        }
        if (!$this->admin && !$this->em->getRepository(User::class)->isUserFollowedByHrm($id, (int) $this->actor->getId())) {
            return null;
        }

        return $user;
    }
}
