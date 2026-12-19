<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\ApiResource\GlobalReporting;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Chamilo\CoreBundle\State\GlobalReporting\ReportsCatalogProvider;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/admin/reports-catalog',
            name: 'get_admin_reports_catalog',
            provider: ReportsCatalogProvider::class,
            security: "is_granted('ROLE_ADMIN')",
            cacheHeaders: ['public' => false, 'max_age' => 0, 'shared_max_age' => 0],
        ),
    ],
)]
final class ReportsCatalog
{
    #[ApiProperty(identifier: true)]
    public string $id = 'admin_reports_catalog';

    public array $categories = [];
    public array $reports = [];
    public array $permissions = [];
    public array $roles = [];
    public array $contexts = [];
}
