<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Login attempts and IDS logs have no reliable historical portal attribution.
 *
 * @extends Voter<'SECURITY_REPORT_VIEW', null>
 */
final class SecurityReportVoter extends Voter
{
    public const string VIEW = 'SECURITY_REPORT_VIEW';

    public function __construct(
        private readonly AccessUrlRepository $accessUrls,
        private readonly AccessUrlScopeHelper $scope,
        private readonly StudentViewHelper $studentView,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly RequestStack $requests,
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::VIEW === $attribute && null === $subject;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $actor = $token->getUser();
        if (!$actor instanceof User || !$actor->isActive() || $actor->getLocked() || $actor->getExpired()
            || (!$actor->isAdmin() && !$actor->isSuperAdmin()) || $this->studentView->isActive()) {
            return false;
        }

        $url = $this->accessUrlHelper->getCurrent();
        if (!$url instanceof AccessUrl || null === $url->getId() || 1 !== $url->getActive() || $url->isLoginOnly()) {
            return false;
        }

        if ($this->accessUrls->count([]) <= 1) {
            return $this->accessUrls->isUrlActiveForUser($url, $actor);
        }

        $request = $this->requests->getMainRequest();

        return null !== $request && $url->getUrl() === $request->getSchemeAndHttpHost().'/'
            && $actor->isSuperAdmin() && $this->scope->isUnrestricted($actor);
    }
}
