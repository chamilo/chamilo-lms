<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\ApiResource\Gradebook;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use Chamilo\CoreBundle\State\Gradebook\GradebookLearnerSummaryProvider;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    shortName: 'GradebookLearnerSummary',
    operations: [
        new Get(
            uriTemplate: '/gradebook/learner-summary',
            openapi: new Operation(
                summary: 'Comparison of the current learner with the group, for the assessments page of the course',
            ),
            security: "is_granted('ROLE_CURRENT_COURSE_STUDENT')
                or is_granted('ROLE_CURRENT_COURSE_SESSION_STUDENT')",
            name: 'get_gradebook_learner_summary',
            provider: GradebookLearnerSummaryProvider::class,
            // Declared here rather than in the openapi operation: a QueryParameter
            // documents AND validates, while an openapi Parameter only documents,
            // and a twin declaration there would hide this one.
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
                    description: 'Group identifier. The group must belong to the course',
                ),
                'node' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Resource node of the course, which the provider checks against the course itself',
                    required: true,
                ),
                'categoryId' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Gradebook category to compare. Defaults to the root category of the course',
                ),
            ],
        ),
    ],
    normalizationContext: ['groups' => ['gradebook_learner_summary:read']],
)]
final class GradebookLearnerSummary
{
    #[ApiProperty(identifier: true)]
    #[Groups(['gradebook_learner_summary:read'])]
    public string $id = 'gradebook_learner_summary';

    /**
     * The percentages of the learner and the average of the group, null when there is nothing to draw.
     *
     * @var array{labels: list<string>, mine: list<float>, average: list<float>}|null
     */
    #[Groups(['gradebook_learner_summary:read'])]
    public ?array $chart = null;

    /**
     * Ranking, best score and average of the total.
     *
     * @var array<string, mixed>|null
     */
    #[Groups(['gradebook_learner_summary:read'])]
    public ?array $totalStats = null;

    public function getId(): string
    {
        return $this->id;
    }
}
