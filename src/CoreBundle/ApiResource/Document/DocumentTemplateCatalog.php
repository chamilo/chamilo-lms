<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\ApiResource\Document;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use Chamilo\CoreBundle\State\Document\DocumentTemplateCatalogProvider;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/document-templates',
            security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER') or is_granted('ROLE_CURRENT_COURSE_STUDENT') or is_granted('ROLE_CURRENT_COURSE_SESSION_STUDENT')",
            name: 'get_document_template_catalog',
            provider: DocumentTemplateCatalogProvider::class,
            parameters: [
                'cid' => new QueryParameter(schema: ['type' => 'integer'], required: true),
                'sid' => new QueryParameter(schema: ['type' => 'integer']),
                'gid' => new QueryParameter(schema: ['type' => 'integer']),
            ],
        ),
    ],
    normalizationContext: ['groups' => ['document_template_catalog:read']],
)]
final class DocumentTemplateCatalog
{
    #[ApiProperty(identifier: true)]
    #[Groups(['document_template_catalog:read'])]
    public string $id = 'document_template_catalog';

    /**
     * @var list<array<string, mixed>>
     */
    #[Groups(['document_template_catalog:read'])]
    public array $templates = [];
}
