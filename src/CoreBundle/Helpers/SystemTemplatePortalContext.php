<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class SystemTemplatePortalContext
{
    public function __construct(
        private AccessUrlHelper $accessUrlHelper,
        private AccessUrlRepository $accessUrlRepository,
        private RequestStack $requestStack,
        private Security $security,
        private AccessUrlScopeHelper $accessUrlScopeHelper,
    ) {}

    public function getCurrent(): ?AccessUrl
    {
        if (!$this->accessUrlHelper->isMultiple()) {
            return $this->accessUrlHelper->getFirstAccessUrl();
        }

        // Do not fall back to the primary portal for an unknown host or a background job.
        // In those cases only shared templates can be read.
        $request = $this->requestStack->getMainRequest();
        if (null === $request) {
            return null;
        }

        $portal = $this->accessUrlRepository->findOneBy(['url' => $request->getSchemeAndHttpHost().'/', 'active' => 1]);
        if (!$portal instanceof AccessUrl || $portal->isLoginOnly()) {
            return null;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return null;
        }
        if (!$this->accessUrlRepository->isUrlActiveForUser($portal, $user) && !($this->security->isGranted('ROLE_GLOBAL_ADMIN')
            && $this->accessUrlScopeHelper->isUrlManaged($user, (int) $portal->getId()))) {
            return null;
        }

        return $portal;
    }

    public function requireCurrent(): AccessUrl
    {
        return $this->getCurrent() ?? throw new AccessDeniedHttpException('A valid portal context is required.');
    }

    public function canReadPrivateImage(): bool
    {
        return $this->security->getUser() instanceof User && null !== $this->getCurrent();
    }

    public function canManageShared(): bool
    {
        $current = $this->getCurrent();
        if (null === $current) {
            return false;
        }
        // Single-portal administration keeps its historical behavior. The legacy entry
        // point already requires a platform administrator.
        if (!$this->accessUrlHelper->isMultiple()) {
            return true;
        }

        $user = $this->security->getUser();

        return $current->getId() === $this->accessUrlHelper->getFirstAccessUrl()?->getId()
            && $this->security->isGranted('ROLE_GLOBAL_ADMIN')
            && $user instanceof User
            && $this->accessUrlScopeHelper->isUnrestricted($user);
    }
}
