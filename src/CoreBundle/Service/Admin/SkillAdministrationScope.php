<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class SkillAdministrationScope
{
    public function __construct(
        private AccessUrlRepository $urls,
        private AccessUrlScopeHelper $scope,
        private RequestStack $requests,
    ) {}

    /**
     * Null means the whole shared catalog; an empty list grants no write access.
     */
    public function managedPortals(User $actor): ?array
    {
        if ($this->urls->count([]) <= 1) {
            return null;
        }
        if ($actor->isSuperAdmin()) {
            return $this->scope->getManagedUrlIds($actor);
        }
        $portal = $this->currentPortal();

        return null === $portal ? [] : [$portal];
    }

    public function canWrite(User $actor, Skill $skill): bool
    {
        return self::includes($skill, $this->managedPortals($actor));
    }

    /**
     * @param list<int>|null $ids
     */
    public static function includes(Skill $skill, ?array $ids): bool
    {
        return null === $ids || (1 !== $skill->getId() && \in_array($skill->getAccessUrlId(), $ids, true));
    }

    public function creationPortal(User $actor): ?int
    {
        $portal = $this->currentPortal();
        $ids = $this->managedPortals($actor);

        return null !== $portal && (null === $ids || \in_array($portal, $ids, true)) ? $portal : null;
    }

    /**
     * Limit a query whose gradebook category alias is g to courses and sessions in the same managed portal.
     * Null means unrestricted; a legacy session ID of zero denotes a course outside a session.
     *
     * @param list<int>|null $portals
     */
    public static function restrictGradebooks(QueryBuilder $qb, ?array $portals): void
    {
        if (null === $portals) {
            return;
        }
        if ([] === $portals) {
            $qb->andWhere('1 = 0');

            return;
        }
        $qb->andWhere('EXISTS (SELECT pc.id FROM '.AccessUrlRelCourse::class.' pc WHERE IDENTITY(pc.course) = IDENTITY(g.course) AND IDENTITY(pc.url) IN (:portals) AND (g.session IS NULL OR IDENTITY(g.session) = 0 OR EXISTS (SELECT ps.id FROM '.AccessUrlRelSession::class.' ps WHERE IDENTITY(ps.session) = IDENTITY(g.session) AND IDENTITY(ps.url) = IDENTITY(pc.url))))')
            ->setParameter('portals', $portals)
        ;
    }

    private function currentPortal(): ?int
    {
        if ($this->urls->count([]) <= 1) {
            return $this->urls->findOneBy([], ['id' => 'ASC'])?->getId();
        }
        $request = $this->requests->getMainRequest();
        if (null === $request) {
            return null;
        }

        // Never fall back to the first portal in a multi-portal write request.
        return $this->urls->findOneBy(['url' => $request->getSchemeAndHttpHost().'/'])?->getId();
    }
}
