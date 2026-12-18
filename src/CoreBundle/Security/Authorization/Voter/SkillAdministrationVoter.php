<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Service\Admin\SkillAdministrationScope;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/** @extends Voter<string, Skill|null> */
final class SkillAdministrationVoter extends Voter
{
    public const string VIEW = 'SKILL_ADMINISTRATION_VIEW';
    public const string WRITE = 'SKILL_ADMINISTRATION_WRITE';
    public const string TRANSLATE = 'SKILL_ADMINISTRATION_TRANSLATE';

    public function __construct(
        private readonly SettingsManager $settings,
        private readonly StudentViewHelper $studentView,
        private readonly SkillAdministrationScope $scope,
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (self::VIEW === $attribute && null === $subject)
            || (self::WRITE === $attribute && (null === $subject || $subject instanceof Skill))
            || (self::TRANSLATE === $attribute && $subject instanceof Skill);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $actor = $token->getUser();
        if (!$actor instanceof User || !$actor->isActive() || $this->studentView->isActive()
            || 'true' !== $this->settings->getSetting('skill.allow_skills_tool')) {
            return false;
        }
        $admin = $actor->isAdmin() || $actor->isSuperAdmin();
        if (!$admin && (!$actor->isHRM() || 'true' !== $this->settings->getSetting('skill.allow_hr_skills_management'))) {
            return false;
        }
        if (self::VIEW === $attribute) {
            return true;
        }
        if (self::TRANSLATE === $attribute && !$admin) {
            return false;
        }

        return $subject instanceof Skill ? $this->scope->canWrite($actor, $subject) : null !== $this->scope->creationPortal($actor);
    }
}
