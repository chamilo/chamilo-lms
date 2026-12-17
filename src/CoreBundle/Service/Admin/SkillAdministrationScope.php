<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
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
