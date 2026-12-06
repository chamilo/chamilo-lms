<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\ApiResource\Document;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use ArrayObject;
use Chamilo\CoreBundle\State\Document\DocumentTemplateProcessor;
use Chamilo\CoreBundle\State\Document\DocumentTemplateStatusProvider;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/document-templates/{documentId}/is-template',
            uriVariables: ['documentId' => new Link(identifiers: ['documentId'])],
            requirements: ['documentId' => '\d+'],
            security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER')",
            name: 'get_document_template_status',
            provider: DocumentTemplateStatusProvider::class,
            parameters: [
                'cid' => new QueryParameter(schema: ['type' => 'integer'], required: true),
                'sid' => new QueryParameter(schema: ['type' => 'integer']),
                'gid' => new QueryParameter(schema: ['type' => 'integer']),
            ],
        ),
        new Post(
            uriTemplate: '/document-templates',
            status: 204,
            openapi: new Operation(
                summary: 'Create a template from an HTML document in the current course',
                requestBody: new RequestBody(
                    content: new ArrayObject([
                        'multipart/form-data' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'refDoc' => ['type' => 'integer'],
                                    'title' => ['type' => 'string'],
                                    'thumbnail' => ['type' => 'string', 'format' => 'binary'],
                                ],
                                'required' => ['refDoc', 'title', 'thumbnail'],
                            ],
                        ],
                    ]),
                    required: true,
                ),
            ),
            security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER')",
            read: false,
            deserialize: false,
            input: false,
            output: false,
            name: 'post_document_template',
            processor: DocumentTemplateProcessor::class,
            parameters: [
                'cid' => new QueryParameter(schema: ['type' => 'integer'], required: true),
                'sid' => new QueryParameter(schema: ['type' => 'integer']),
                'gid' => new QueryParameter(schema: ['type' => 'integer']),
            ],
        ),
        new Delete(
            uriTemplate: '/document-templates/{documentId}',
            uriVariables: ['documentId' => new Link(identifiers: ['documentId'])],
            requirements: ['documentId' => '\d+'],
            status: 204,
            security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER')",
            read: false,
            output: false,
            name: 'delete_document_template',
            processor: DocumentTemplateProcessor::class,
            parameters: [
                'cid' => new QueryParameter(schema: ['type' => 'integer'], required: true),
                'sid' => new QueryParameter(schema: ['type' => 'integer']),
                'gid' => new QueryParameter(schema: ['type' => 'integer']),
            ],
        ),
    ],
    normalizationContext: ['groups' => ['document_template_status:read']],
)]
final class DocumentTemplateStatus
{
    #[ApiProperty(identifier: true)]
    #[Groups(['document_template_status:read'])]
    public int $documentId;

    #[Groups(['document_template_status:read'])]
    public bool $isTemplate = false;
}
