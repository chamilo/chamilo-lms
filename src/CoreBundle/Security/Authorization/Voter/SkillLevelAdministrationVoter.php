<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Skill level profiles and levels are shared by all portals.
 *
 * @extends Voter<'SKILL_LEVEL_ADMINISTRATION_MANAGE', null>
 */
final class SkillLevelAdministrationVoter extends Voter
{
    public const string MANAGE = 'SKILL_LEVEL_ADMINISTRATION_MANAGE';

    public function __construct(
        private readonly AccessUrlRepository $accessUrls,
        private readonly AccessUrlScopeHelper $scope,
        private readonly StudentViewHelper $studentView,
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MANAGE === $attribute && null === $subject;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $actor = $token->getUser();
        if (!$actor instanceof User || !$actor->isActive()
            || (!$actor->isAdmin() && !$actor->isSuperAdmin()) || $this->studentView->isActive()) {
            return false;
        }

        return $this->accessUrls->count([]) <= 1
            || ($actor->isSuperAdmin() && $this->scope->isUnrestricted($actor));
    }
}
