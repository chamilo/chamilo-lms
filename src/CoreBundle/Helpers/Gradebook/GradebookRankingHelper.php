<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers\Gradebook;

use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookScoreDisplay;
use Chamilo\CoreBundle\State\Gradebook\GradebookContextResolver;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The name that a Gradebook gives to a score (its "Skills ranking"), e.g. "Good" from 70 to 80%.
 */
final readonly class GradebookRankingHelper
{
    public function __construct(
        private GradebookContextResolver $contextResolver,
        private EntityManagerInterface $entityManager,
    ) {}

    public function isEnabled(): bool
    {
        return $this->contextResolver->isSettingEnabled('gradebook.gradebook_score_display_custom');
    }

    /**
     * @param GradebookCategory $rootCategory the ranges belong to the whole Gradebook, not to its categories
     *
     * @return list<array{score: float, display: string}>
     */
    public function getRanges(GradebookCategory $rootCategory): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        return array_map(
            static fn (GradebookScoreDisplay $row): array => [
                'score' => (float) $row->getScore(),
                'display' => (string) $row->getDisplay(),
            ],
            array_values($this->entityManager->getRepository(GradebookScoreDisplay::class)->findBy(
                ['category' => $rootCategory],
                ['score' => 'ASC'],
            )),
        );
    }

    /**
     * @param list<array{score: float, display: string}> $ranges
     */
    public function resolve(?float $percentage, array $ranges): ?string
    {
        if (null === $percentage || [] === $ranges) {
            return null;
        }

        $upperLimitIncluded = $this->contextResolver->isSettingEnabled('gradebook.gradebook_score_display_upperlimit');
        $score = max(0.0, min(100.0, $percentage));
        foreach ($ranges as $range) {
            $limit = $range['score'];
            if (($upperLimitIncluded && $score <= $limit)
                || (!$upperLimitIncluded && ($score < $limit || 100.0 === $limit))
            ) {
                return $range['display'];
            }
        }

        return $ranges[array_key_last($ranges)]['display'];
    }
}
