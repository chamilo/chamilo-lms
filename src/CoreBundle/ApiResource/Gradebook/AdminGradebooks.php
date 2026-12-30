<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\ApiResource\Gradebook;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use Chamilo\CoreBundle\State\Gradebook\AdminGradebooksProcessor;
use Chamilo\CoreBundle\State\Gradebook\AdminGradebooksProvider;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/admin/gradebooks',
            name: 'get_admin_gradebooks',
            cacheHeaders: ['public' => false, 'max_age' => 0, 'shared_max_age' => 0],
            provider: AdminGradebooksProvider::class,
        ),
        new Post(
            uriTemplate: '/admin/gradebooks',
            status: 200,
            name: 'save_admin_gradebook',
            read: false,
            processor: AdminGradebooksProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => ['admin_gradebooks:read']],
    denormalizationContext: ['groups' => ['admin_gradebooks:write']],
    security: "is_granted('ROLE_ADMIN')",
)]
final class AdminGradebooks
{
    #[ApiProperty(identifier: true)]
    #[Groups(['admin_gradebooks:read'])]
    public string $id = 'admin_gradebooks';

    #[Groups(['admin_gradebooks:write'])]
    public array $form = [];

    #[Groups(['admin_gradebooks:read'])]
    public array $result = [];
}
