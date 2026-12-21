<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\ApiResource\GlobalReporting;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Chamilo\CoreBundle\State\GlobalReporting\SessionCertificateProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/global-reporting/session-certificates',
        name: 'get_session_certificates',
        provider: SessionCertificateProvider::class,
        cacheHeaders: ['public' => false, 'max_age' => 0, 'shared_max_age' => 0],
        security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_HR') or is_granted('ROLE_TEACHER')",
    ),
])]
final class SessionCertificateReport
{
    #[ApiProperty(identifier: true)]
    public string $id = 'session_certificates';
    public array $sessions = [];
    public array $fields = [];
    public array $items = [];
    public int $total = 0;
    public string $pluginUrl = '';
}
