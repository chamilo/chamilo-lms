<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AnnouncementRelGroup;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\SysAnnouncement;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Traits\Repository\RepositoryQueryBuilderTrait;
use DateTime;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * @extends ServiceEntityRepository<SysAnnouncement>
 */
class SysAnnouncementRepository extends ServiceEntityRepository
{
    use RepositoryQueryBuilderTrait;

    protected ParameterBagInterface $parameterBag;

    public function __construct(
        ManagerRegistry $registry,
        ParameterBagInterface $parameterBag,
        private readonly AccessUrlHelper $accessUrls
    ) {
        parent::__construct($registry, SysAnnouncement::class);
        $this->parameterBag = $parameterBag;
    }

    public function getVisibilityList(): array
    {
        $hierarchy = $this->parameterBag->get('security.role_hierarchy.roles');
        $roles = [];
        array_walk_recursive($hierarchy, function ($role) use (&$roles): void {
            $roles[$role] = $role;
        });

        return $roles;
    }

    public function getAnnouncementsQueryBuilder(string $iso, AccessUrl $url, ?User $user = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('s');
        $qb
            ->andWhere('s.lang IS NULL OR s.lang = :lang OR s.lang = :empty')
            ->andWhere('s.url = :url')
            ->setParameter('url', (int) $url->getId())
            ->setParameter('lang', $iso)
            ->setParameter('empty', '')
        ;

        $this->addDateQueryBuilder($qb);

        if (null !== $user) {
            $this->addRoleListQueryBuilder($user->getId() ? $user->getRoles() : ['ROLE_ANONYMOUS'], $qb);
        }

        $qb->orderBy('s.dateStart', 'DESC');

        return $qb;
    }

    public function getAnnouncements(User $user, AccessUrl $url, string $iso): array
    {
        $qb = $this->getAnnouncementsQueryBuilder($iso, $url, $user);

        $announcements = $qb->getQuery()->getResult();

        $cutSize = 500;
        $list = [];
        if (!empty($announcements)) {
            /** @var SysAnnouncement $announcement */
            foreach ($announcements as $announcement) {
                // Public announcements are visible to everyone unless further audience restrictions apply.
                if (!\in_array('ROLE_ANONYMOUS', $announcement->getRoles(), true)
                    && !array_intersect($announcement->getRoles(), $user->getId() ? $user->getRoles() : ['ROLE_ANONYMOUS'])) {
                    continue;
                }
                if (!$this->matchesAudience($announcement, $user)) {
                    continue;
                }

                $announcementData = [
                    'id' => $announcement->getId(),
                    'title' => $announcement->getTitle(),
                    'content' => $announcement->getContent(),
                    'readMore' => null,
                ];

                if (api_strlen(strip_tags($announcement->getContent())) > $cutSize) {
                    $announcementData['content'] = cut($announcement->getContent(), $cutSize);
                    $announcementData['readMore'] = true;
                }
                $list[] = $announcementData;
            }
        }

        if (0 === \count($list)) {
            return [];
        }

        return $list;
    }

    /**
     * @return list<int>
     */
    public function groupIds(SysAnnouncement $announcement): array
    {
        if (!$announcement->getId()) {
            return [];
        }

        return array_map('intval', $this->getEntityManager()->createQueryBuilder()
            ->select('ag.groupId')->from(AnnouncementRelGroup::class, 'ag')
            ->where('ag.announcementId = :id')->setParameter('id', $announcement->getId())
            ->orderBy('ag.groupId', 'ASC')->getQuery()->getSingleColumnResult());
    }

    public function matchesAudience(SysAnnouncement $announcement, User $user): bool
    {
        $groups = $this->groupIds($announcement);
        if ([] === $groups && !$announcement->hasCareer()) {
            return true;
        }
        if (!$user->getId() || \in_array('ROLE_ANONYMOUS', $user->getRoles(), true)) {
            return false;
        }
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(u.id)')->from(User::class, 'u')
            ->where('u.id = :audienceUser')->setParameter('audienceUser', $user->getId())
        ;
        if ($this->accessUrls->isMultiple()) {
            $qb->innerJoin('u.portals', 'audiencePortal')->andWhere('audiencePortal.url = :audiencePortalId')
                ->setParameter('audiencePortalId', $announcement->getUrl()->getId())
            ;
        }
        $this->restrictAudience($qb, $announcement, $groups);

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * Add group and career restrictions to a user query (alias u).
     * Empty matching audiences must never fall back to all users.
     *
     * @param list<int>|null $groups
     */
    public function restrictAudience(QueryBuilder $qb, SysAnnouncement $announcement, ?array $groups = null): void
    {
        $groups ??= $this->groupIds($announcement);
        $multi = $this->accessUrls->isMultiple();
        $url = (int) $announcement->getUrl()->getId();
        if ([] !== $groups) {
            $membership = $this->getEntityManager()->createQueryBuilder()
                ->select('gm.id')->from(UsergroupRelUser::class, 'gm')->innerJoin('gm.usergroup', 'agroup')
                ->where('gm.user = u.id AND agroup.id IN (:announcementGroups)')
                ->andWhere('(gm.relationType IN (:announcementMemberTypes) OR (agroup.groupType = :announcementClass AND gm.relationType = 0))')
            ;
            $qb->setParameter('announcementGroups', $groups, ArrayParameterType::INTEGER)
                ->setParameter('announcementMemberTypes', [Usergroup::GROUP_USER_PERMISSION_ADMIN, Usergroup::GROUP_USER_PERMISSION_READER, Usergroup::GROUP_USER_PERMISSION_MODERATOR, Usergroup::GROUP_USER_PERMISSION_HRM], ArrayParameterType::INTEGER)
                ->setParameter('announcementClass', Usergroup::NORMAL_CLASS)
            ;
            if ($multi) {
                $membership->innerJoin('agroup.urls', 'agurl')->andWhere('agurl.url = :announcementGroupUrl');
                $qb->setParameter('announcementGroupUrl', $url);
            }
            $qb->andWhere($qb->expr()->exists($membership->getDQL()));
        }
        if (!$announcement->hasCareer()) {
            return;
        }
        $sessionMembership = $this->getEntityManager()->createQueryBuilder()
            ->select('sm.id')->from(SessionRelUser::class, 'sm')->innerJoin('sm.session', 'asm')
            ->innerJoin('asm.promotion', 'apm')->where('sm.user = u.id AND apm.career = :announcementCareer')
            ->andWhere('sm.relationType IN (:announcementSessionRoles)')
        ;
        $courseMembership = $this->getEntityManager()->createQueryBuilder()
            ->select('cm.id')->from(SessionRelCourseRelUser::class, 'cm')->innerJoin('cm.session', 'acm')
            ->innerJoin('acm.promotion', 'apc')->where('cm.user = u.id AND apc.career = :announcementCareer')
            ->andWhere('cm.status = :announcementCoach')
        ;
        $qb->setParameter('announcementCareer', $announcement->getCareer()?->getId());
        if ($announcement->hasPromotion()) {
            $sessionMembership->andWhere('apm.id = :announcementPromotion');
            $courseMembership->andWhere('apc.id = :announcementPromotion');
            $qb->setParameter('announcementPromotion', $announcement->getPromotion()?->getId());
        }
        if ($multi) {
            $sessionMembership->innerJoin('asm.urls', 'asmurl')->andWhere('asmurl.url = :announcementSessionUrl');
            $courseMembership->innerJoin('acm.urls', 'acmurl')->andWhere('acmurl.url = :announcementSessionUrl');
            $qb->setParameter('announcementSessionUrl', $url);
        }
        // Match actual student or coach subscriptions; other portal users are not recipients.
        $qb->setParameter('announcementSessionRoles', [Session::STUDENT, Session::GENERAL_COACH], ArrayParameterType::INTEGER)
            ->setParameter('announcementCoach', Session::COURSE_COACH)
            ->andWhere($qb->expr()->orX($qb->expr()->exists($sessionMembership->getDQL()), $qb->expr()->exists($courseMembership->getDQL())))
        ;
    }

    public function addRoleListQueryBuilder(array $roles, ?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb);

        $conditions[] = $qb->expr()->like('s.roles', $qb->expr()->literal('%ROLE_ANONYMOUS%'));

        if (!empty($roles)) {
            foreach ($roles as $role) {
                $conditions[] = $qb->expr()->like('s.roles', $qb->expr()->literal('%'.$role.'%'));
            }
        }

        $orX = $qb->expr()->orX();
        $orX->addMultiple($conditions);
        $qb->andWhere($orX);

        return $qb;
    }

    public function addDateQueryBuilder(?QueryBuilder $qb = null): QueryBuilder
    {
        $qb = $this->getOrCreateQueryBuilder($qb);
        $qb
            ->andWhere('s.dateStart <= :now AND s.dateEnd > :now')
            ->setParameter('now', new DateTime(), Types::DATETIME_MUTABLE)
        ;

        return $qb;
    }

    public function update(SysAnnouncement $sysAnnouncement, bool $andFlush = true): void
    {
        $this->getEntityManager()->persist($sysAnnouncement);
        if ($andFlush) {
            $this->getEntityManager()->flush();
        }
    }

    public function delete(int $id): void
    {
        $announcement = $this->find($id);
        if (null !== $announcement) {
            $em = $this->getEntityManager();
            $em->remove($announcement);
            $em->flush();
        }
    }
}
