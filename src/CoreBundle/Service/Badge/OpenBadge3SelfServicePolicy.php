<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Badge;

use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

final readonly class OpenBadge3SelfServicePolicy
{
    public const string VARIABLE = 'open_badges3_self_service';

    public function __construct(
        private EntityManagerInterface $em
    ) {}

    public function enabled(int $portalId): bool
    {
        if ($portalId < 1) {
            return false;
        }
        $repository = $this->em->getRepository(SettingsCurrent::class);
        $criteria = ['category' => 'security', 'variable' => self::VARIABLE, 'subkey' => null];
        $rows = $repository->findBy($criteria + ['url' => $portalId]);
        if (1 !== \count($rows) || 'true' !== $rows[0]->getSelectedValue()) {
            return false;
        }
        if (1 === $portalId) {
            return true;
        }
        $main = $repository->findBy($criteria + ['url' => 1]);

        return 1 === \count($main) && 1 === $main[0]->getAccessUrlChangeable() && 0 === $main[0]->getAccessUrlLocked();
    }

    public static function ownsAward(User $actor, SkillRelUser $assignment): bool
    {
        return (int) $actor->getId() > 0 && $actor->isActive() && User::ANONYMOUS !== $actor->getStatus()
            && $actor->getId() === $assignment->getUser()->getId()
            && (string) $actor->getUuid() === (string) $assignment->getUser()->getUuid();
    }
}
