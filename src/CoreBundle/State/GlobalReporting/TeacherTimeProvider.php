<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\GlobalReporting;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\GlobalReporting\TeacherTimeReport;
use Chamilo\CoreBundle\Service\GlobalReporting\TeacherTimeQuery;
use Symfony\Component\HttpFoundation\RequestStack;

/** @implements ProviderInterface<TeacherTimeReport> */
final readonly class TeacherTimeProvider implements ProviderInterface
{
    public function __construct(
        private RequestStack $requests,
        private TeacherTimeQuery $query,
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TeacherTimeReport
    {
        return $this->query->report(
            'get_session_teacher_time' === $operation->getName(),
            $this->requests->getCurrentRequest()?->query->all() ?? [],
        );
    }
}
