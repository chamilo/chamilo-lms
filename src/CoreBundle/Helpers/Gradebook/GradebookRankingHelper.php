<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers\Gradebook;

use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookScoreDisplay;
use Chamilo\CoreBundle\Settings\SettingsManager;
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
        private SettingsManager $settingsManager,
    ) {}

    public function isEnabled(): bool
    {
        return $this->contextResolver->isSettingEnabled('gradebook.gradebook_score_display_custom');
    }

    /**
     * The ranges of the category or, when it has none, those of the category it is in: they are usually set once, on
     * the main category, for the whole Gradebook.
     *
     * @return list<array{score: float, display: string}>
     */
    public function getRanges(GradebookCategory $category): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        return array_map(
            static fn (GradebookScoreDisplay $row): array => [
                'score' => (float) $row->getScore(),
                'display' => (string) $row->getDisplay(),
            ],
            $this->getRows($category),
        );
    }

    /**
     * The percentage under which a score is shown in red, null when the platform does not colour the scores.
     */
    public function getColorSplit(GradebookCategory $category): ?float
    {
        if (!$this->contextResolver->isSettingEnabled('gradebook.my_display_coloring')) {
            return null;
        }

        if ($this->isEnabled()) {
            $rows = $this->getRows($category);
            if ([] !== $rows) {
                return (float) $rows[0]->getScoreColorPercent();
            }
        }
        $value = $this->settingsManager->getSetting('gradebook.gradebook_score_display_colorsplit', true);

        return is_numeric($value) ? (float) $value : 50.0;
    }

    /**
     * @return list<GradebookScoreDisplay>
     */
    private function getRows(GradebookCategory $category): array
    {
        $current = $category;
        $visited = [];
        while (null !== $current && !isset($visited[(int) $current->getId()])) {
            $rows = $this->entityManager->getRepository(GradebookScoreDisplay::class)->findBy(
                ['category' => $current],
                ['score' => 'ASC'],
            );
            if ([] !== $rows) {
                return array_values($rows);
            }
            $visited[(int) $current->getId()] = true;
            $current = $current->getParent();
        }

        return [];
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
