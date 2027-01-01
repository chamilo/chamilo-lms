<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Dto\Gradebook;

use Chamilo\CoreBundle\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The grades of one learner as the table of the Gradebook shows them: every category followed by its assessments.
 */
#[Exclude]
final readonly class GradebookLearnerGrades
{
    /**
     * @param list<array{depth: int, kind: string, typeLabel: string, title: string, visible: bool, weight: float, result: array<string, mixed>, level: string|null, ranking: string|null, stats: array<string, mixed>|null}> $rows
     * @param array<string, mixed>                                                                                                                                                                                            $total
     * @param array{labels: list<string>, mine: list<float>, average: list<float>}|null                                                                                                                                       $chart
     */
    public function __construct(
        public User $learner,
        public array $rows,
        public array $total,
        public string $comment,
        public ?array $chart,
    ) {}
}
