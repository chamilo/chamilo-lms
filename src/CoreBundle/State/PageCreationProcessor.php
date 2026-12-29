<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\Page;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Forces `url` and `creator` on Page creation, ignoring whatever the request body supplied for
 * them: `url` and `creator` are no longer part of the page:write group (see Page.php), so this is
 * the only place either is set. Without it, a ROLE_ADMIN scoped to one access URL/tenant could
 * plant content — including a public, `v-html`-rendered page (PagePublic.vue) — under another
 * tenant's portal by supplying a foreign `url` in the request body.
 *
 * The access URL itself is still resolved from the request Host, which a reverse proxy or a
 * crafted request could point at a URL the caller does not belong to. As in
 * WelfareReportingService::currentContext(), this is confirmed before using it: a plain
 * ROLE_ADMIN must belong to the resolved URL (AccessUrlRepository::isUrlActiveForUser()); a
 * ROLE_GLOBAL_ADMIN is allowed only within their own managed subtree (AccessUrlScopeHelper), not
 * platform-wide.
 *
 * @implements ProcessorInterface<Page, Page|void>
 */
final readonly class PageCreationProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $persistProcessor,
        private AccessUrlHelper $accessUrlHelper,
        private AccessUrlRepository $accessUrlRepository,
        private AccessUrlScopeHelper $accessUrlScopeHelper,
        private UserHelper $userHelper,
        private Security $security,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        \assert($data instanceof Page);

        $currentUser = $this->userHelper->getCurrent();
        $currentUrl = $this->accessUrlHelper->getCurrent();
        if (null === $currentUser || null === $currentUrl) {
            throw new AccessDeniedHttpException();
        }

        $managed = $this->security->isGranted('ROLE_GLOBAL_ADMIN')
            && $this->accessUrlScopeHelper->isUrlManaged($currentUser, (int) $currentUrl->getId());
        if (!$managed && !$this->accessUrlRepository->isUrlActiveForUser($currentUrl, $currentUser)) {
            throw new AccessDeniedHttpException('The current access URL is not available to this user.');
        }

        $data->setCreator($currentUser);
        $data->setUrl($currentUrl);

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
