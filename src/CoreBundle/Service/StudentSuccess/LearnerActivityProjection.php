<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\StudentSuccess;

/**
 * Initial learner profile: allowlisted aggregates only. Never forward a teacher payload,
 * free text, resource identifiers or scores whose visibility has not been established.
 */
final class LearnerActivityProjection
{
    private const array SECTIONS = [
        'learningPaths', 'exercises', 'forums', 'assignments', 'surveys', 'attendance',
    ];

    /**
     * @param array<string, mixed> $activity
     *
     * @return array<string, mixed>
     */
    public static function project(array $activity, bool $courseAnalysisAvailable): array
    {
        $sections = \is_array($activity['sections'] ?? null) ? $activity['sections'] : [];
        $summary = [];
        foreach (self::SECTIONS as $name) {
            $section = $sections[$name] ?? null;
            $available = \is_array($section) && true === ($section['available'] ?? false)
                && \is_array($section['items'] ?? null);
            $items = $available ? array_values(array_filter($section['items'], 'is_array')) : [];
            // A failed collector is not evidence of zero activity.
            $summary[$name] = [
                'available' => $available,
                'recordCount' => $available ? \count($items) : null,
            ];
            if ('learningPaths' === $name && $available) {
                $summary[$name]['progress'] = self::summarizeProgress($items);
            }
        }

        return [
            'version' => 1,
            'profile' => PayloadProfile::Learner->value,
            'courseAnalysis' => ['available' => $courseAnalysisAvailable],
            'studentActivity' => ['sections' => $summary],
            'privacy' => [
                'pseudonymised' => true,
                'localUserIdIncluded' => false,
                'resourceIdentifiersIncluded' => false,
                'freeTextIncluded' => false,
                'answerKeysIncluded' => false,
                'scoresIncluded' => false,
                'teacherPromptIncluded' => false,
                'courseAnalysisContentIncluded' => false,
                'activityIsSampled' => true,
            ],
        ];
    }

    /**
     * Counts observed view records, not distinct paths or the entire course.
     *
     * @param list<array<string, mixed>> $items
     *
     * @return array{notStarted: int, inProgress: int, completed: int, unknown: int}
     */
    private static function summarizeProgress(array $items): array
    {
        $counts = ['notStarted' => 0, 'inProgress' => 0, 'completed' => 0, 'unknown' => 0];
        foreach ($items as $item) {
            $progress = $item['progress'] ?? null;
            if (!\is_int($progress) || $progress < 0 || $progress > 100) {
                ++$counts['unknown'];
            } elseif (0 === $progress) {
                ++$counts['notStarted'];
            } elseif (100 === $progress) {
                ++$counts['completed'];
            } else {
                ++$counts['inProgress'];
            }
        }

        return $counts;
    }
}
