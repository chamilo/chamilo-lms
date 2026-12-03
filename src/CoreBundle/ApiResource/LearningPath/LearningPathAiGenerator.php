<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\ApiResource\LearningPath;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use Chamilo\CoreBundle\State\LearningPath\LearningPathAiGeneratorProcessor;
use Chamilo\CoreBundle\State\LearningPath\LearningPathAiGeneratorProvider;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/learning_paths/ai-generator',
            security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER')",
            name: 'get_learning_path_ai_generator',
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
            provider: LearningPathAiGeneratorProvider::class,
        ),
        new Post(
            uriTemplate: '/learning_paths/ai-generator',
            security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER')",
            read: false,
            name: 'create_learning_path_from_ai',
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
            processor: LearningPathAiGeneratorProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => ['learning_path_ai_generator:read']],
    denormalizationContext: ['groups' => ['learning_path_ai_generator:write']],
)]
final class LearningPathAiGenerator
{
    #[Groups(['learning_path_ai_generator:read'])]
    public bool $enabled = false;

    #[Groups(['learning_path_ai_generator:read'])]
    public string $language = 'en';

    /**
     * @var array<int, array{label: string, value: string}>
     */
    #[Groups(['learning_path_ai_generator:read'])]
    public array $providers = [];

    /**
     * @var array<int, array{label: string, value: string}>
     */
    #[Groups(['learning_path_ai_generator:read'])]
    public array $audioProviders = [];

    #[Groups(['learning_path_ai_generator:write'])]
    public ?string $audioProvider = null;

    #[Groups(['learning_path_ai_generator:read'])]
    public int $audioGenerated = 0;

    #[Groups(['learning_path_ai_generator:read'])]
    public int $audioFailed = 0;

    /**
     * @var array<string, mixed>
     */
    #[Groups(['learning_path_ai_generator:write'])]
    public array $lpData = [];

    #[Groups(['learning_path_ai_generator:read'])]
    public ?int $id = null;

    #[Groups(['learning_path_ai_generator:read'])]
    public string $title = '';
}
