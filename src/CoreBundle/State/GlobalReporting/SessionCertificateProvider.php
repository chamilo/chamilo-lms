<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\GlobalReporting;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\GlobalReporting\SessionCertificateReport;
use Chamilo\CoreBundle\Service\GlobalReporting\SessionCertificateQuery;
use Symfony\Component\HttpFoundation\RequestStack;

/** @implements ProviderInterface<SessionCertificateReport> */
final readonly class SessionCertificateProvider implements ProviderInterface
{
    public function __construct(
        private RequestStack $requests,
        private SessionCertificateQuery $query,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): SessionCertificateReport
    {
        return $this->query->report($this->requests->getCurrentRequest()?->query->all() ?? []);
    }
}
