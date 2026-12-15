<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\ApiResource\Exercise;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\RequestBody;
use ArrayObject;
use Chamilo\CoreBundle\State\Exercise\ExerciseRuntimeCorrectionProcessor;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    shortName: 'ExerciseRuntimeCorrection',
    operations: [
        new Post(
            uriTemplate: '/exercise/runtime/{exerciseId}/attempt/{attemptId}/correction',
            uriVariables: [
                'exerciseId' => new Link(
                    identifiers: ['exerciseId'],
                    compositeIdentifier: false,
                    schema: ['type' => 'integer'],
                ),
                'attemptId' => new Link(
                    identifiers: ['attemptId'],
                    compositeIdentifier: false,
                    schema: ['type' => 'integer'],
                ),
            ],
            read: false,
            requirements: [
                'exerciseId' => '\d+',
                'attemptId' => '\d+',
            ],
            openapi: new Operation(
                summary: 'Correct a manual Vue exercise runtime answer',
                parameters: [
                    new Parameter(name: 'exerciseId', in: 'path', required: true, schema: ['type' => 'integer']),
                    new Parameter(name: 'attemptId', in: 'path', required: true, schema: ['type' => 'integer']),
                ],
            ),
            security: "is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER')",
            name: 'post_exercise_runtime_correction',
            processor: ExerciseRuntimeCorrectionProcessor::class,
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
            ],
        ),
        new Post(
            uriTemplate: '/exercise/runtime/{exerciseId}/attempt/{attemptId}/correction-audio',
            uriVariables: [
                'exerciseId' => new Link(
                    identifiers: ['exerciseId'],
                    compositeIdentifier: false,
                    schema: ['type' => 'integer'],
                ),
                'attemptId' => new Link(
                    identifiers: ['attemptId'],
                    compositeIdentifier: false,
                    schema: ['type' => 'integer'],
                ),
            ],
            read: false,
            requirements: [
                'exerciseId' => '\d+',
                'attemptId' => '\d+',
            ],
            openapi: new Operation(
                summary: 'Record the teacher audio comment of a manual Vue exercise runtime answer',
                parameters: [
                    new Parameter(name: 'exerciseId', in: 'path', required: true, schema: ['type' => 'integer']),
                    new Parameter(name: 'attemptId', in: 'path', required: true, schema: ['type' => 'integer']),
                ],
                requestBody: new RequestBody(
                    content: new ArrayObject([
                        'multipart/form-data' => [
                            'schema' => [
                                'type' => 'object',
                                'required' => ['questionId', 'audio'],
                                'properties' => [
                                    'questionId' => ['type' => 'integer'],
                                    'audio' => ['type' => 'string', 'format' => 'binary'],
                                ],
                            ],
                        ],
                    ]),
                ),
            ),
            security: "is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER')",
            deserialize: false,
            name: 'post_exercise_runtime_correction_audio',
            processor: ExerciseRuntimeCorrectionProcessor::class,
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
            ],
        ),
        new Post(
            uriTemplate: '/exercise/runtime/{exerciseId}/attempt/{attemptId}/question-score',
            uriVariables: [
                'exerciseId' => new Link(
                    identifiers: ['exerciseId'],
                    compositeIdentifier: false,
                    schema: ['type' => 'integer'],
                ),
                'attemptId' => new Link(
                    identifiers: ['attemptId'],
                    compositeIdentifier: false,
                    schema: ['type' => 'integer'],
                ),
            ],
            read: false,
            requirements: [
                'exerciseId' => '\d+',
                'attemptId' => '\d+',
            ],
            openapi: new Operation(
                summary: 'Save the score of one manually graded answer without validating the review',
                description: 'Used by the grade-by-question screen. Only the marks of the answer and the attempt total change: the teacher comment is kept, the question stays pending review and no notification is sent.',
                parameters: [
                    new Parameter(name: 'exerciseId', in: 'path', required: true, schema: ['type' => 'integer']),
                    new Parameter(name: 'attemptId', in: 'path', required: true, schema: ['type' => 'integer']),
                ],
            ),
            security: "is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER')",
            name: 'post_exercise_runtime_question_score',
            processor: ExerciseRuntimeCorrectionProcessor::class,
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
            ],
        ),
    ],
    normalizationContext: ['groups' => ['exercise_runtime_correction:read']],
    denormalizationContext: ['groups' => ['exercise_runtime_correction:write']],
)]
final class ExerciseRuntimeCorrection
{
    #[ApiProperty(identifier: true)]
    #[Groups(['exercise_runtime_correction:read', 'exercise_runtime_correction:write'])]
    public ?int $exerciseId = null;

    #[ApiProperty(identifier: true)]
    #[Groups(['exercise_runtime_correction:read', 'exercise_runtime_correction:write'])]
    public ?int $attemptId = null;

    #[Groups(['exercise_runtime_correction:read', 'exercise_runtime_correction:write'])]
    public ?int $questionId = null;

    #[Groups(['exercise_runtime_correction:read', 'exercise_runtime_correction:write'])]
    public float $marks = 0.0;

    #[Groups(['exercise_runtime_correction:read', 'exercise_runtime_correction:write'])]
    public string $teacherComment = '';

    #[Groups(['exercise_runtime_correction:write'])]
    public bool $aiAssisted = false;

    /**
     * Whether this correction is final (validated) or a draft save.
     *
     * A draft save (false) persists the entered marks/comment and keeps a history
     * entry in track_e_attempt_qualify, but with final = false, so the attempt is
     * not considered "revised" and the question stays pending review.
     */
    #[Groups(['exercise_runtime_correction:write'])]
    public bool $final = true;

    #[Groups(['exercise_runtime_correction:write'])]
    public bool $sendNotification = false;

    #[Groups(['exercise_runtime_correction:write'])]
    public string $notificationContent = '';

    #[Groups(['exercise_runtime_correction:read'])]
    public bool $success = false;

    #[Groups(['exercise_runtime_correction:read'])]
    public bool $notificationSent = false;

    #[Groups(['exercise_runtime_correction:read'])]
    public string $message = '';

    #[Groups(['exercise_runtime_correction:read'])]
    public float $score = 0.0;

    #[Groups(['exercise_runtime_correction:read'])]
    public float $maxScore = 0.0;

    /**
     * @var array<int, int>
     */
    #[Groups(['exercise_runtime_correction:read'])]
    public array $questionsToCheck = [];

    /**
     * True when the attempt total is shown before every manually graded answer has been reviewed.
     */
    #[Groups(['exercise_runtime_correction:read'])]
    public bool $scoreIsPartial = false;

    public function getExerciseId(): ?int
    {
        return $this->exerciseId;
    }
}
