<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\ApiResource\LearningPath;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use Chamilo\CoreBundle\State\LearningPath\LearningPathCompletionNotificationProcessor;
use Chamilo\CoreBundle\State\LearningPath\LearningPathCompletionNotificationProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/learning_paths/completion-notification',
            name: 'get_learning_path_completion_notification',
            security: "is_granted('ROLE_USER') and (is_granted('ROLE_CURRENT_COURSE_STUDENT') or is_granted('ROLE_CURRENT_COURSE_SESSION_STUDENT'))",
            parameters: [
                'cid' => new QueryParameter(schema: ['type' => 'integer'], required: true),
                'sid' => new QueryParameter(schema: ['type' => 'integer']),
                'gid' => new QueryParameter(schema: ['type' => 'integer']),
            ],
            provider: LearningPathCompletionNotificationProvider::class,
        ),
        new Post(
            uriTemplate: '/learning_paths/completion-notification',
            name: 'send_learning_path_completion_notification',
            security: "is_granted('ROLE_USER') and (is_granted('ROLE_CURRENT_COURSE_STUDENT') or is_granted('ROLE_CURRENT_COURSE_SESSION_STUDENT'))",
            parameters: [
                'cid' => new QueryParameter(schema: ['type' => 'integer'], required: true),
                'sid' => new QueryParameter(schema: ['type' => 'integer']),
                'gid' => new QueryParameter(schema: ['type' => 'integer']),
            ],
            status: Response::HTTP_NO_CONTENT,
            read: false,
            input: false,
            output: false,
            processor: LearningPathCompletionNotificationProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => ['lp_completion_notification:read']],
)]
final class LearningPathCompletionNotification
{
    #[Groups(['lp_completion_notification:read'])]
    public bool $visible = false;

    #[Groups(['lp_completion_notification:read'])]
    public bool $canSend = false;
}
