<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\ApiResource\LearningPath;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\QueryParameter;
use Chamilo\CoreBundle\State\LearningPath\LearningPathBuilderMutationProcessor;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new Patch(
            uriTemplate: '/learning_path_builder_items/{itemId}/manual-validation',
            requirements: ['itemId' => '\d+'],
            status: Response::HTTP_NO_CONTENT,
            security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER')",
            output: false,
            read: false,
            name: 'update_learning_path_builder_item_manual_validation',
            parameters: [
                'cid' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Course identifier',
                    required: true,
                ),
                'sid' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Session identifier',
                ),
                'gid' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Group identifier',
                ),
            ],
            processor: LearningPathBuilderMutationProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => ['learning_path_builder_item_manual_validation:read']],
    denormalizationContext: ['groups' => ['learning_path_builder_item_manual_validation:write']],
)]
final class LearningPathBuilderItemManualValidationInput
{
    #[ApiProperty(identifier: true)]
    #[Groups(['learning_path_builder_item_manual_validation:read'])]
    public ?int $itemId = null;

    #[Groups(['learning_path_builder_item_manual_validation:write'])]
    public int $lpId = 0;

    /**
     * True turns a document item into a manual validation item, false turns it back into a document.
     */
    #[Groups(['learning_path_builder_item_manual_validation:read', 'learning_path_builder_item_manual_validation:write'])]
    public bool $manualValidation = false;

    #[Groups(['learning_path_builder_item_manual_validation:read'])]
    public string $itemType = '';

    public function getItemId(): ?int
    {
        return $this->itemId;
    }
}
