<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\ApiResource\Gradebook;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Chamilo\CoreBundle\State\Gradebook\GradebookCertificateVisibilityProcessor;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    shortName: 'GradebookCertificateVisibility',
    operations: [
        new Post(
            uriTemplate: '/gradebook/certificates/visibility',
            openapi: new Operation(summary: 'Publish or unpublish the page of a certificate of the authenticated user'),
            security: "is_granted('IS_AUTHENTICATED_FULLY')",
            name: 'post_gradebook_certificate_visibility',
            processor: GradebookCertificateVisibilityProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => ['certificate_visibility:read']],
    denormalizationContext: ['groups' => ['certificate_visibility:write']],
)]
final class GradebookCertificateVisibility
{
    #[ApiProperty(identifier: true)]
    #[Groups(['certificate_visibility:read'])]
    public string $id = 'certificate_visibility';

    #[Groups(['certificate_visibility:write'])]
    public int $certificateId = 0;

    #[Groups(['certificate_visibility:read', 'certificate_visibility:write'])]
    public bool $publish = false;

    public function getId(): string
    {
        return $this->id;
    }
}
