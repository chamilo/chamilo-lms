<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers\Gradebook;

use Chamilo\CoreBundle\Dto\Gradebook\GradebookContext;
use Chamilo\CoreBundle\Dto\Gradebook\GradebookLearnerGrades;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookComment;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Gradebook\GradebookContextResolver;
use Chamilo\CoreBundle\State\Gradebook\GradebookLearnerStatisticsCalculator;
use Chamilo\CoreBundle\State\Gradebook\GradebookLinkResourceResolver;
use Chamilo\CoreBundle\State\Gradebook\GradebookScoreCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The grades of one or more learners for the "Grades from course" PDF: the table of the Gradebook, with the
 * statistics of the group and the data of the chart that compares the learner with the average.
 */
final readonly class GradebookLearnerGradesHelper
{
    public function __construct(
        private GradebookContextResolver $contextResolver,
        private GradebookScoreCalculator $scoreCalculator,
        private GradebookLearnerStatisticsCalculator $statisticsCalculator,
        private GradebookLinkResourceResolver $linkResourceResolver,
        private GradebookRankingHelper $rankingHelper,
        private GradebookScoreModelHelper $scoreModelHelper,
        private GradebookReportHelper $reportHelper,
        private SettingsManager $settingsManager,
        private EntityManagerInterface $entityManager,
        private TranslatorInterface $translator,
    ) {}

    /**
     * @param list<int> $learnerIds
     *
     * @return list<GradebookLearnerGrades>
     */
    public function build(GradebookContext $context, int $categoryId, array $learnerIds): array
    {
        $rootCategory = $context->rootCategory;
        if (!$rootCategory instanceof GradebookCategory) {
            throw new NotFoundHttpException('The Gradebook was not found.');
        }

        $course = $context->course;
        $session = $context->session;
        $category = $categoryId > 0 && $categoryId !== (int) $rootCategory->getId()
            ? $this->contextResolver->getCategoryInGradebook($categoryId, $rootCategory, $course, $session)
            : $rootCategory;
        $includeHidden = $context->canManage;
        if (!$includeHidden && $category !== $rootCategory && !$category->getVisible()) {
            throw new AccessDeniedHttpException('The requested Gradebook category is not visible.');
        }

        $students = [];
        foreach ($this->contextResolver->getStudents($course, $session) as $student) {
            $students[(int) $student->getId()] = $student;
        }
        $learners = [];
        foreach ($learnerIds as $learnerId) {
            if (!isset($students[$learnerId])) {
                throw new AccessDeniedHttpException('The requested learner is outside the current course context.');
            }
            if (!$context->canManage && $learnerId !== (int) $context->user->getId()) {
                throw new AccessDeniedHttpException('Learners can only export their own grades.');
            }
            $learners[] = $students[$learnerId];
        }

        $settings = $this->reportHelper->getExerciseScaleSettings();
        $scaleInCategories = $this->contextResolver->isSettingEnabled('gradebook.gradebook_use_exercise_score_settings_in_categories');
        $scaleInTotal = $this->contextResolver->isSettingEnabled('gradebook.gradebook_use_exercise_score_settings_in_total');
        $withStatistics = $this->contextResolver->isSettingEnabled('gradebook.gradebook_detailed_admin_view');
        $model = $this->scoreModelHelper->getModel($course);
        // The score format of the platform wins over the names of the score model.
        $levels = (int) $this->settingsManager->getSetting('exercise.exercise_score_format', true) > 0 ? null : $model;
        $ranges = $this->rankingHelper->getRanges($rootCategory);
        $comments = $this->getComments($category, $learners);

        $items = $this->getItems($category, $course, $session, $context->groupId, $includeHidden);
        // The scores of the whole group are read once, whatever the number of learners. A score model shows no figures.
        $groupResults = [];
        if (null === $model) {
            foreach ($items as $index => $item) {
                if ($withStatistics || 0 === $item['depth']) {
                    $groupResults[$index] = $this->statisticsCalculator->calculateResults(
                        $item['entity'],
                        array_values($students),
                        $course,
                        $session,
                    );
                }
            }
        }

        $totalResults = null === $model && $withStatistics
            ? $this->statisticsCalculator->calculateResults($category, array_values($students), $course, $session)
            : null;

        $grades = [];
        foreach ($learners as $learner) {
            $learnerId = (int) $learner->getId();
            $rows = [];
            $chart = ['labels' => [], 'mine' => [], 'average' => []];
            foreach ($items as $index => $item) {
                $entity = $item['entity'];
                $isCategory = $entity instanceof GradebookCategory;
                $isExercise = $entity instanceof GradebookLink
                    && GradebookLinkResourceResolver::LINK_EXERCISE === (int) $entity->getType();
                $result = $isCategory
                    ? $this->scoreCalculator->calculateCategory($entity, $learner, $course, $session, $includeHidden)
                    : $groupResults[$index][$learnerId]
                        ?? $this->statisticsCalculator->calculateItem($entity, $learner, $course, $session);
                $rawResult = $result;
                if ($isExercise || ($isCategory && $scaleInTotal)) {
                    $result = $this->reportHelper->convertScoreToExercisePlatformScale($result, $settings);
                }

                $statistics = null;
                if (isset($groupResults[$index])) {
                    $statistics = $this->statisticsCalculator->summarize($learnerId, $groupResults[$index], \count($students));
                    $groupAverage = $statistics['average'];
                    if ($isExercise || ($isCategory && $scaleInCategories)) {
                        $statistics = $this->convertStatistics($statistics, $settings);
                    }
                    if (0 === $item['depth']) {
                        $chart['labels'][] = $item['title'];
                        $chart['mine'][] = $this->chartValue($rawResult, $scaleInCategories, $settings);
                        $chart['average'][] = $this->chartValue($groupAverage, $scaleInCategories, $settings);
                    }
                }

                $percentage = is_numeric($rawResult['percentage'] ?? null) ? (float) $rawResult['percentage'] : null;
                $rows[] = [
                    'depth' => $item['depth'],
                    'kind' => $item['kind'],
                    'typeLabel' => $item['typeLabel'],
                    'title' => $item['title'],
                    'visible' => $item['visible'],
                    'weight' => (float) ($rawResult['weight'] ?? 0.0),
                    'result' => $result,
                    'level' => $this->getLevel($levels, $result),
                    'ranking' => $isCategory || true !== $rawResult['hasResult']
                        ? null
                        : $this->rankingHelper->resolve($percentage, $ranges),
                    'stats' => $withStatistics ? $statistics : null,
                ];
            }

            $total = $this->scoreCalculator->calculateCategory($category, $learner, $course, $session, $includeHidden);
            if ($scaleInTotal) {
                $total = $this->reportHelper->convertScoreToExercisePlatformScale($total, $settings);
            }
            $total['stats'] = null;
            if (null !== $totalResults) {
                $statistics = $this->statisticsCalculator->summarize($learnerId, $totalResults, \count($students));
                $total['stats'] = $scaleInTotal ? $this->convertStatistics($statistics, $settings) : $statistics;
            }
            $total['level'] = $this->getLevel($levels, $total);

            $grades[] = new GradebookLearnerGrades(
                $learner,
                $rows,
                $total,
                $comments[$learnerId] ?? '',
                [] !== $chart['labels'] ? $chart : null,
            );
        }

        return $grades;
    }

    /**
     * Every category followed by what it holds, sorted by title at each level.
     *
     * @return list<array{depth: int, kind: string, typeLabel: string, title: string, visible: bool, entity: GradebookCategory|GradebookEvaluation|GradebookLink}>
     */
    private function getItems(
        GradebookCategory $category,
        Course $course,
        ?Session $session,
        int $groupId,
        bool $includeHidden,
        int $depth = 0,
    ): array {
        $level = [];
        foreach ($category->getSubCategories() as $subCategory) {
            if ((int) $subCategory->getCourse()->getId() === (int) $course->getId()
                && (int) ($subCategory->getSession()?->getId() ?? 0) === (int) ($session?->getId() ?? 0)
            ) {
                $level[] = $this->describe($subCategory, 'category', 'Category', $subCategory->getTitle(), (bool) $subCategory->getVisible(), $depth);
            }
        }
        foreach ($category->getEvaluations() as $evaluation) {
            if ((int) $evaluation->getCourse()->getId() === (int) $course->getId()) {
                $level[] = $this->describe($evaluation, 'evaluation', 'Assessment', $evaluation->getTitle(), 1 === (int) $evaluation->getVisible(), $depth);
            }
        }
        foreach ($category->getLinks() as $link) {
            if ((int) $link->getCourse()->getId() === (int) $course->getId()) {
                $normalized = $this->linkResourceResolver->normalizeLink($link, $course, $session, $groupId, false);
                $level[] = $this->describe(
                    $link,
                    'link',
                    (string) ($normalized['linkTypeLabel'] ?? ''),
                    (string) ($normalized['title'] ?? ''),
                    1 === (int) $link->getVisible(),
                    $depth,
                );
            }
        }
        usort($level, static fn (array $left, array $right): int => strnatcasecmp($left['title'], $right['title']));

        $items = [];
        foreach ($level as $item) {
            if (!$includeHidden && !$item['visible']) {
                continue;
            }
            $items[] = $item;
            if ($item['entity'] instanceof GradebookCategory) {
                array_push($items, ...$this->getItems($item['entity'], $course, $session, $groupId, $includeHidden, $depth + 1));
            }
        }

        return $items;
    }

    /**
     * @return array{depth: int, kind: string, typeLabel: string, title: string, visible: bool, entity: GradebookCategory|GradebookEvaluation|GradebookLink}
     */
    private function describe(
        GradebookCategory|GradebookEvaluation|GradebookLink $entity,
        string $kind,
        string $typeLabel,
        string $title,
        bool $visible,
        int $depth,
    ): array {
        return [
            'depth' => $depth,
            'kind' => $kind,
            'typeLabel' => '' !== $typeLabel ? $this->translator->trans($typeLabel) : '',
            'title' => $title,
            'visible' => $visible,
            'entity' => $entity,
        ];
    }

    /**
     * @param array<string, mixed>|null $model
     * @param array<string, mixed>      $result
     */
    private function getLevel(?array $model, array $result): ?string
    {
        if (null === $model) {
            return null;
        }
        if (true !== ($result['hasResult'] ?? false) || !is_numeric($result['percentage'] ?? null)) {
            return '';
        }
        $level = $this->scoreModelHelper->resolveLevel($model, (float) $result['percentage']);

        return null === $level || '' === $level['label'] ? null : $this->translator->trans($level['label']);
    }

    /**
     * @param array{ranking: array{position: int, total: int}|null, best: array<string, mixed>|null, average: array<string, mixed>|null} $statistics
     * @param array<string, mixed>                                                                                                       $settings
     *
     * @return array{ranking: array{position: int, total: int}|null, best: array<string, mixed>|null, average: array<string, mixed>|null}
     */
    private function convertStatistics(array $statistics, array $settings): array
    {
        foreach (['best', 'average'] as $key) {
            if (null !== $statistics[$key]) {
                $statistics[$key] = $this->reportHelper->convertScoreToExercisePlatformScale($statistics[$key], $settings);
            }
        }

        return $statistics;
    }

    /**
     * @param array<string, mixed>|null $result
     * @param array<string, mixed>      $settings
     */
    private function chartValue(?array $result, bool $convert, array $settings): float
    {
        if (null === $result || true !== ($result['hasResult'] ?? false)) {
            return 0.0;
        }

        $value = $convert && null !== $settings['exerciseMaxScore']
            ? $this->reportHelper->convertScoreToExercisePlatformScale($result, $settings)['score']
            : $result['percentage'] ?? null;

        return is_numeric($value) ? round((float) $value, 2) : 0.0;
    }

    /**
     * @param list<User> $learners
     *
     * @return array<int, string> keyed by user id
     */
    private function getComments(GradebookCategory $category, array $learners): array
    {
        if ([] === $learners || !$this->contextResolver->isSettingEnabled('gradebook.allow_gradebook_comments')) {
            return [];
        }

        $comments = [];
        foreach ($this->entityManager->getRepository(GradebookComment::class)->findBy([
            'gradeBook' => $category,
            'user' => $learners,
        ]) as $comment) {
            $comments[(int) $comment->getUser()->getId()] = trim((string) $comment->getComment());
        }

        return $comments;
    }
}
