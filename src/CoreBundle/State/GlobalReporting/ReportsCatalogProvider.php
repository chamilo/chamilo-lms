<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\GlobalReporting;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\GlobalReporting\ReportsCatalog;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Service\GlobalReporting\AdminReportContexts;
use Chamilo\CoreBundle\Service\GlobalReporting\ReportDefinitions;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Translation\TranslatorInterface;

use const PHP_SESSION_ACTIVE;

/** @implements ProviderInterface<ReportsCatalog> */
final readonly class ReportsCatalogProvider implements ProviderInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorization,
        private AccessUrlHelper $accessUrl,
        private EntityManagerInterface $em,
        private TranslatorInterface $translator,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ReportsCatalog
    {
        if (!$this->authorization->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedException();
        }

        $urlId = (int) $this->accessUrl->getCurrent()?->getId();
        if ($urlId <= 0) {
            throw new AccessDeniedException();
        }

        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        $translate = $this->translator->trans(...);
        $catalog = new ReportsCatalog();
        $catalog->categories = ReportDefinitions::getCategories($translate);
        $catalog->roles = ReportDefinitions::getRoles($translate);
        $catalog->permissions = ReportDefinitions::getPermissionCategories($translate);
        $catalog->reports = ReportDefinitions::getReports($translate);
        $catalog->contexts = array_values(AdminReportContexts::load($this->em, $urlId));

        return $catalog;
    }
}
