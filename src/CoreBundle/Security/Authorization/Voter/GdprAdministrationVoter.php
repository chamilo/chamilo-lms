<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/** @extends Voter<'GDPR_ADMINISTRATION'|'GDPR_SHARED_ADMINISTRATION'|'GDPR_MANAGE_USER', User|null> */
final class GdprAdministrationVoter extends Voter
{
    public const string VIEW = 'GDPR_ADMINISTRATION';
    public const string SHARED = 'GDPR_SHARED_ADMINISTRATION';
    public const string MANAGE_USER = 'GDPR_MANAGE_USER';

    public function __construct(
        private readonly AccessUrlRepository $urls,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlScopeHelper $scope,
        private readonly StudentViewHelper $studentView,
        private readonly RequestStack $requests,
        private readonly SettingsManager $settings,
        private readonly Connection $connection,
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (\in_array($attribute, [self::VIEW, self::SHARED], true) && null === $subject)
            || (self::MANAGE_USER === $attribute && $subject instanceof User);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $actor = $token->getUser();
        if (!$actor instanceof User || !$actor->isActive() || $actor->getLocked() || $actor->getExpired()
            || (!$actor->isAdmin() && !$actor->isSuperAdmin()) || $this->studentView->isActive()
            || 'true' === (string) $this->settings->getSetting('privacy.disable_gdpr')) {
            return false;
        }

        $url = $this->accessUrls->getCurrent();
        if (!$url instanceof AccessUrl || null === $url->getId() || 1 !== $url->getActive() || $url->isLoginOnly()) {
            return false;
        }
        $multiple = $this->urls->count([]) > 1;
        $request = $this->requests->getMainRequest();
        if ($multiple && (null === $request || $url->getUrl() !== $request->getSchemeAndHttpHost().'/')) {
            return false;
        }
        $unrestricted = $actor->isSuperAdmin() && $this->scope->isUnrestricted($actor);
        if (!$this->urls->isUrlActiveForUser($url, $actor) && !($multiple && $unrestricted)) {
            return false;
        }
        if (self::SHARED === $attribute) {
            return !$multiple || $unrestricted;
        }
        if (self::VIEW === $attribute) {
            return true;
        }
        if (!$subject instanceof User || $subject->isSoftDeleted() || User::ROLE_FALLBACK === $subject->getStatus()
            || $subject->getId() === $actor->getId() || $subject->isAdmin() || $subject->isSuperAdmin()
            || !$this->urls->isUrlActiveForUser($url, $subject)) {
            return false;
        }

        // Consent and account mutations are installation-wide, not portal-local.
        return !$multiple || $unrestricted || false === $this->connection->fetchOne(
            'SELECT 1 FROM access_url_rel_user WHERE user_id = :user AND access_url_id <> :portal LIMIT 1',
            ['user' => $subject->getId(), 'portal' => $url->getId()],
        );
    }
}
