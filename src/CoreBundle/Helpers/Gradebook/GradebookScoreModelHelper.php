<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers\Gradebook;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Settings\CourseSettingPolicyManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The score model of a course (exercise.score_grade_model): named levels that replace the scores.
 */
final readonly class GradebookScoreModelHelper
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SettingsManager $settingsManager,
        private CourseSettingPolicyManager $courseSettingPolicyManager,
    ) {}

    /**
     * @return array<string, mixed>|null the model, with its "score_list", or null when the platform has none
     */
    public function getModel(Course $course): ?array
    {
        $setting = $this->settingsManager->getDecodedSetting('exercise.score_grade_model');
        if (!\is_array($setting) || !isset($setting['models']) || !\is_array($setting['models']) || [] === $setting['models']) {
            return null;
        }

        $modelId = -1;
        $courseSettings = $this->entityManager->getRepository(CCourseSetting::class)->findBy(
            ['cId' => (int) $course->getId(), 'variable' => 'score_model_id'],
            ['iid' => 'ASC'],
        );
        foreach ($courseSettings as $courseSetting) {
            if (!$courseSetting instanceof CCourseSetting || null === $courseSetting->getValue()) {
                continue;
            }

            $modelId = (int) $courseSetting->getValue();

            break;
        }

        $modelId = (int) $this->courseSettingPolicyManager->effectiveValue(
            'score_model_id',
            -1 === $modelId ? null : (string) $modelId,
            '-1',
        );

        $selectedModel = $setting['models'][0];
        if (-1 !== $modelId) {
            foreach ($setting['models'] as $model) {
                if (\is_array($model) && (int) ($model['id'] ?? 0) === $modelId) {
                    $selectedModel = $model;

                    break;
                }
            }
        }

        if (!\is_array($selectedModel) || !isset($selectedModel['score_list']) || !\is_array($selectedModel['score_list'])) {
            return null;
        }

        return $selectedModel;
    }

    /**
     * The maximum score of the evaluations of the course: the one of the last level, null without a model.
     */
    public function getMaxScore(Course $course): ?float
    {
        $max = null;
        foreach ($this->getModel($course)['score_list'] ?? [] as $level) {
            if (\is_array($level) && is_numeric($level['max'] ?? null)) {
                $max = (float) $level['max'];
            }
        }

        return $max;
    }

    /**
     * The levels a teacher can choose from, with the percentage each one is worth.
     *
     * @return list<array{label: string, cssClass: string, showLabel: bool, percentage: float}>
     */
    public function getLevels(Course $course): array
    {
        $model = $this->getModel($course);
        $levels = [];
        foreach ($model['score_list'] ?? [] as $level) {
            if (\is_array($level)) {
                $levels[] = [
                    'label' => (string) ($level['name'] ?? $level['variable'] ?? ''),
                    'cssClass' => (string) ($level['css_class'] ?? ''),
                    'showLabel' => 1 === (int) ($model['display_score_name'] ?? 0),
                    'percentage' => (float) ($level['score_to_qualify'] ?? 0),
                ];
            }
        }

        return $levels;
    }

    /**
     * The level of a score, null when no level of the model holds it.
     *
     * @param array<string, mixed> $model
     *
     * @return array{label: string, cssClass: string, showLabel: bool}|null
     */
    public function resolveLevel(array $model, float $percentage): ?array
    {
        foreach ($model['score_list'] as $level) {
            if (!\is_array($level)
                || $percentage < (float) ($level['min'] ?? 0)
                || $percentage > (float) ($level['max'] ?? 0)
            ) {
                continue;
            }

            return [
                'label' => (string) ($level['name'] ?? $level['variable'] ?? ''),
                'cssClass' => (string) ($level['css_class'] ?? ''),
                'showLabel' => 1 === (int) ($model['display_score_name'] ?? 0),
            ];
        }

        return null;
    }
}
