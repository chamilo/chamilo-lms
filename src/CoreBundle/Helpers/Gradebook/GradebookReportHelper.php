<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers\Gradebook;

use Chamilo\CoreBundle\ApiResource\Gradebook\GradebookReport;
use Chamilo\CoreBundle\Dto\Gradebook\GradebookContext;
use Chamilo\CoreBundle\Dto\Gradebook\GradebookReportCriteria;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookComment;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Gradebook\GradebookCommentActionProcessor;
use Chamilo\CoreBundle\State\Gradebook\GradebookContextResolver;
use Chamilo\CoreBundle\State\Gradebook\GradebookLinkResourceResolver;
use Chamilo\CoreBundle\State\Gradebook\GradebookScoreCalculator;
use Chamilo\CourseBundle\Entity\CLpItem;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use NumberFormatter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the read-only score matrix behind the Vue Gradebook reports.
 *
 * Shared by the report provider, the graph provider and the export controller,
 * which is why it is a helper and not a method of any of them.
 */
final readonly class GradebookReportHelper
{
    public const string HIGHLIGHT_YELLOW = 'yellow';
    public const string HIGHLIGHT_GREEN = 'green';

    /**
     * Values of gradebook.gradebook_report_score_style (SCORE_PERCENT, SCORE_BAR, SCORE_SIMPLE and SCORE_NUMERIC).
     */
    private const int SCORE_STYLE_PERCENT = 2;
    private const array SCORE_STYLES_WITHOUT_COLOR = [6, 7, 14];

    public function __construct(
        private GradebookContextResolver $contextResolver,
        private EntityManagerInterface $entityManager,
        private Security $security,
        private SettingsManager $settingsManager,
        private GradebookScoreCalculator $scoreCalculator,
        private GradebookLinkResourceResolver $linkResourceResolver,
        private ExtraFieldRepository $extraFieldRepository,
        private Connection $connection,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private GradebookRankingHelper $rankingHelper,
        private GradebookScoreModelHelper $scoreModelHelper,
        private TranslatorInterface $translator,
    ) {}

    public function buildReport(GradebookContext $resolved, GradebookReportCriteria $criteria): GradebookReport
    {
        $course = $resolved->course;
        $session = $resolved->session;
        $groupId = $resolved->groupId;
        // Not the resolver's own canManage: that one answers "may edit", which is
        // false in the student view, and this report stays readable there.
        $this->assertCanViewReport();

        $rootCategory = $resolved->rootCategory;
        if (!$rootCategory instanceof GradebookCategory) {
            return $this->emptyReport($criteria, $course, $session, $groupId);
        }

        $category = $this->selectCategory($criteria, $course, $session, $rootCategory);
        $report = new GradebookReport();
        $includeScores = $criteria->includeScores;
        $report->context = $this->buildContext($criteria, $course, $session, $groupId);
        $report->category = $this->normalizeCategory($category);
        $certificateMinScore = $this->getCertificateMinScore($category);
        $report->settings = $this->buildSettings($category);
        $scoreModel = $includeScores ? $this->scoreModelHelper->getModel($course) : null;
        $scoreFormat = (int) ($this->getNumericSetting('exercise.exercise_score_format') ?? 0);
        if (null !== $scoreModel && $scoreFormat > 0) {
            // The score format of the platform wins over the score model.
            $report->settings['reportScoreStyle'] = $scoreFormat;
        }
        if ($criteria->onlyNumbers) {
            $report->settings['reportScoreStyle'] = self::SCORE_STYLE_PERCENT;
            $report->settings['onlyNumbers'] = true;
        }
        // The exports, the printed list and the charts have one column per category, never its details.
        $detailItems = $includeScores && !$criteria->exportAll && $report->settings['detailedAdminView']
            ? $this->getDetailItems($category, $course, $session)
            : [];
        $report->columns = $includeScores
            ? $this->buildColumns($category, $course, $session, $groupId, $detailItems, null !== $scoreModel)
            : [];
        if (null !== $scoreModel && ($scoreFormat > 0 || $criteria->onlyNumbers)) {
            $scoreModel = null;
        }
        $report->extraFieldColumns = $includeScores ? $this->getExtraFieldDefinitions() : [];
        $scoreDisplayRanges = $this->rankingHelper->getRanges($category);
        $report->settings['hasScoreRanges'] = [] !== $scoreDisplayRanges;
        $colorSplit = $this->rankingHelper->getColorSplit($category);
        $upperLimitIncluded = $this->contextResolver->isSettingEnabled('gradebook.gradebook_score_display_upperlimit');
        if ($report->settings['allowComments']) {
            $report->commentCsrfToken = (string) $this->csrfTokenManager->getToken(
                GradebookCommentActionProcessor::CSRF_TOKEN_ID,
            );
        }

        $page = $criteria->page;
        $itemsPerPage = $criteria->itemsPerPage;
        $search = $criteria->search;
        $sortBy = $criteria->sortBy;
        $sortDirection = $criteria->sortDirection;
        $exportAll = $criteria->exportAll;

        $students = $this->contextResolver->getStudents($course, $session);
        if ('' !== $search) {
            $students = array_values(array_filter(
                $students,
                static function (User $student) use ($search): bool {
                    $haystack = mb_strtolower(implode(' ', [
                        $student->getUsername(),
                        (string) $student->getFirstname(),
                        (string) $student->getLastname(),
                        (string) $student->getOfficialCode(),
                    ]));

                    return str_contains($haystack, $search);
                },
            ));
        }

        $this->sortStudents($students, $sortBy, $sortDirection);

        $report->page = $exportAll ? 1 : $page;
        $report->itemsPerPage = $exportAll ? max(1, \count($students)) : $itemsPerPage;
        $report->totalItems = \count($students);
        $report->sortBy = $sortBy;
        $report->sortDirection = $sortDirection;

        if (!$exportAll) {
            $students = \array_slice($students, ($page - 1) * $itemsPerPage, $itemsPerPage);
        }
        $extraFieldValues = $this->getExtraFieldValues(
            array_map(static fn (User $student): int => (int) $student->getId(), $students),
            $report->extraFieldColumns,
        );
        $manualValidationUserIds = $this->getManualValidationUserIds(
            array_map(static fn (User $student): int => (int) $student->getId(), $students),
            $course,
            $session,
        );
        $reportItems = $includeScores
            ? array_merge($this->getReportItems($category, $course, $session), ...array_values($detailItems))
            : [];
        $commentsByUserId = $report->settings['allowComments']
            ? $this->getCommentsByUserId($category, $students)
            : [];

        foreach ($students as $student) {
            $scores = [];
            if ($includeScores) {
                foreach ($reportItems as $item) {
                    $itemResult = $this->calculateItem(
                        $item,
                        $category,
                        $student,
                        $course,
                        $session,
                    );
                    $scoreLevel = $this->resolveScoreLevel($itemResult, $scoreModel, $report->settings);
                    // The plain score of an evaluation or a link is never coloured, as in the previous list view.
                    $itemColorSplit = $item instanceof GradebookCategory
                        || !\in_array($report->settings['reportScoreStyle'], self::SCORE_STYLES_WITHOUT_COLOR, true)
                        ? $colorSplit
                        : null;
                    $itemResult = $this->applyExerciseDisplaySettings($item, $itemResult, $report->settings);
                    $scores[$this->getItemKey($item)] = $this->decorateScoreResult(
                        $itemResult,
                        $report->settings,
                        $scoreDisplayRanges,
                        $upperLimitIncluded,
                        $itemColorSplit,
                        $scoreLevel,
                    );
                }
            }

            $userId = (int) $student->getId();
            $total = $includeScores
                ? $this->scoreCalculator->calculateCategory($category, $student, $course, $session, true)
                : null;
            $reachedCertificateMinScore = $this->reachesCertificateMinScore($total, $certificateMinScore);
            if (\is_array($total)) {
                $scoreLevel = $this->resolveScoreLevel($total, $scoreModel, $report->settings);
                if (true === ($report->settings['useExerciseScoreSettingsInTotal'] ?? false)) {
                    $total = $this->convertScoreToExercisePlatformScale($total, $report->settings);
                }
                $total = $this->decorateScoreResult(
                    $total,
                    $report->settings,
                    $scoreDisplayRanges,
                    $upperLimitIncluded,
                    $colorSplit,
                    $scoreLevel,
                );
            }
            $customScore = null;
            if ($includeScores
                && true === ($report->settings['customScoreStandalone'] ?? false)
                && \is_array($total)
                && is_numeric($total['percentage'] ?? null)
            ) {
                $customScore = $this->resolveScoreDisplay(
                    (float) $total['percentage'],
                    $scoreDisplayRanges,
                    $upperLimitIncluded,
                );
            }

            $report->rows[] = [
                'user' => [
                    'id' => $userId,
                    'fullName' => $student->getFullName(),
                    'firstName' => (string) $student->getFirstname(),
                    'lastName' => (string) $student->getLastname(),
                    'username' => $student->getUsername(),
                    'officialCode' => (string) ($student->getOfficialCode() ?? ''),
                ],
                'extraFields' => $extraFieldValues[$userId] ?? [],
                'comment' => $commentsByUserId[$userId] ?? '',
                'scores' => $scores,
                'total' => $total,
                'customScore' => $customScore,
                'reachedCertificateMinScore' => $reachedCertificateMinScore,
                'manualValidation' => isset($manualValidationUserIds[$userId]),
            ];
        }

        return $report;
    }

    /**
     * Learners among $userIds whose row the list view of the gradebook of this course (and session)
     * highlights in $highlight, by the same rules as buildReport() on the root category: yellow for a
     * completed manual validation item, green for the minimum certification score when the row is not
     * yellow (yellow wins on the page). Empty when the colour is unknown or not in use there.
     *
     * @param list<int> $userIds
     *
     * @return list<int>
     */
    public function getHighlightedUserIds(string $highlight, array $userIds, Course $course, ?Session $session): array
    {
        if ([] === $userIds || !\in_array($highlight, [self::HIGHLIGHT_YELLOW, self::HIGHLIGHT_GREEN], true)) {
            return [];
        }

        $yellowUserIds = $this->getManualValidationUserIds($userIds, $course, $session);
        if (self::HIGHLIGHT_YELLOW === $highlight) {
            return array_map('intval', array_keys($yellowUserIds));
        }

        $rootCategory = $this->entityManager->getRepository(GradebookCategory::class)->findOneBy(
            ['course' => $course, 'session' => $session, 'parent' => null],
            ['id' => 'ASC'],
        );
        if (!$rootCategory instanceof GradebookCategory) {
            return [];
        }
        $certificateMinScore = $this->getCertificateMinScore($rootCategory);
        if ($certificateMinScore <= 0.0) {
            return [];
        }

        $candidateIds = array_values(array_diff($userIds, array_keys($yellowUserIds)));
        if ([] === $candidateIds) {
            return [];
        }

        $greenUserIds = [];
        foreach ($this->entityManager->getRepository(User::class)->findBy(['id' => $candidateIds]) as $user) {
            $total = $this->scoreCalculator->calculateCategory($rootCategory, $user, $course, $session, true);
            if ($this->reachesCertificateMinScore($total, $certificateMinScore)) {
                $greenUserIds[] = (int) $user->getId();
            }
        }

        return $greenUserIds;
    }

    private function assertCanViewReport(): void
    {
        if ($this->security->isGranted('ROLE_ADMIN')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_TEACHER')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER')
        ) {
            return;
        }

        if ($this->security->isGranted('ROLE_SESSION_MANAGER')
            && $this->contextResolver->isSettingEnabled('session.session_admins_edit_courses_content')
        ) {
            return;
        }

        throw new AccessDeniedHttpException('You are not allowed to view the Gradebook learner report.');
    }

    /**
     * Reproduce the current legacy flat-view column model:
     * root categories show visible weighted subcategories plus direct root items;
     * lower categories show evaluations/links recursively.
     *
     * @return list<GradebookCategory|GradebookEvaluation|GradebookLink>
     */
    private function getReportItems(GradebookCategory $category, Course $course, ?Session $session): array
    {
        $items = [];
        $subCategories = $this->getDirectSubCategories($category, $course, $session);

        if (null === $category->getParent() && [] !== $subCategories) {
            foreach ($subCategories as $subCategory) {
                if (!$subCategory->getVisible() || (float) $subCategory->getWeight() <= 0.0) {
                    continue;
                }
                $items[] = $subCategory;
            }

            foreach ($this->getDirectEvaluations($category, $course) as $evaluation) {
                $items[] = $evaluation;
            }
            foreach ($this->getDirectLinks($category, $course) as $link) {
                $items[] = $link;
            }

            return $items;
        }

        foreach ($this->getEvaluationsRecursive($category, $course, $session) as $evaluation) {
            $items[] = $evaluation;
        }
        foreach ($this->getLinksRecursive($category, $course, $session) as $link) {
            $items[] = $link;
        }

        return $items;
    }

    /**
     * The links and evaluations of each category column (gradebook.gradebook_detailed_admin_view).
     *
     * @return array<string, list<GradebookEvaluation|GradebookLink>> keyed by the key of the category column
     */
    private function getDetailItems(GradebookCategory $category, Course $course, ?Session $session): array
    {
        $details = [];
        foreach ($this->getReportItems($category, $course, $session) as $item) {
            if (!$item instanceof GradebookCategory) {
                continue;
            }
            $items = [...$this->getDirectLinks($item, $course), ...$this->getDirectEvaluations($item, $course)];
            if ([] !== $items) {
                $details[$this->getItemKey($item)] = $items;
            }
        }

        return $details;
    }

    /**
     * @return list<GradebookCategory>
     */
    private function getDirectSubCategories(GradebookCategory $category, Course $course, ?Session $session): array
    {
        $categories = [];
        foreach ($category->getSubCategories() as $subCategory) {
            if ($subCategory instanceof GradebookCategory && $this->sameCategoryContext($subCategory, $course, $session)) {
                $categories[] = $subCategory;
            }
        }

        usort($categories, static fn (GradebookCategory $left, GradebookCategory $right): int => (int) $left->getId() <=> (int) $right->getId());

        return $categories;
    }

    /**
     * @return list<GradebookEvaluation>
     */
    private function getDirectEvaluations(GradebookCategory $category, Course $course): array
    {
        $evaluations = [];
        foreach ($category->getEvaluations() as $evaluation) {
            if ($evaluation instanceof GradebookEvaluation && (int) $evaluation->getCourse()->getId() === (int) $course->getId()) {
                $evaluations[] = $evaluation;
            }
        }

        usort($evaluations, static fn (GradebookEvaluation $left, GradebookEvaluation $right): int => (int) $left->getId() <=> (int) $right->getId());

        return $evaluations;
    }

    /**
     * @return list<GradebookLink>
     */
    private function getDirectLinks(GradebookCategory $category, Course $course): array
    {
        $links = [];
        foreach ($category->getLinks() as $link) {
            if ($link instanceof GradebookLink && (int) $link->getCourse()->getId() === (int) $course->getId()) {
                $links[] = $link;
            }
        }

        usort($links, static fn (GradebookLink $left, GradebookLink $right): int => (int) $left->getId() <=> (int) $right->getId());

        return $links;
    }

    /**
     * @return list<GradebookEvaluation>
     */
    private function getEvaluationsRecursive(GradebookCategory $category, Course $course, ?Session $session): array
    {
        $evaluations = $this->getDirectEvaluations($category, $course);
        foreach ($this->getDirectSubCategories($category, $course, $session) as $subCategory) {
            foreach ($this->getEvaluationsRecursive($subCategory, $course, $session) as $evaluation) {
                $evaluations[] = $evaluation;
            }
        }

        return $evaluations;
    }

    /**
     * @return list<GradebookLink>
     */
    private function getLinksRecursive(GradebookCategory $category, Course $course, ?Session $session): array
    {
        $links = $this->getDirectLinks($category, $course);
        foreach ($this->getDirectSubCategories($category, $course, $session) as $subCategory) {
            foreach ($this->getLinksRecursive($subCategory, $course, $session) as $link) {
                $links[] = $link;
            }
        }

        return $links;
    }

    /**
     * @param array<string, list<GradebookEvaluation|GradebookLink>> $detailItems
     *
     * @return list<array<string, mixed>>
     */
    private function buildColumns(
        GradebookCategory $category,
        Course $course,
        ?Session $session,
        int $groupId,
        array $detailItems = [],
        bool $hasScoreModel = false,
    ): array {
        $items = $this->getReportItems($category, $course, $session);
        $categoryWeights = [];
        $itemWeights = [];
        foreach ($items as $item) {
            if ($item instanceof GradebookCategory) {
                $categoryWeights[] = (float) $item->getWeight();

                continue;
            }

            $itemWeights[] = (float) $item->getWeight();
        }

        $mainWeight = (float) $category->getWeight();
        $categoryWeightScale = $this->normalizeMainWeightForItems($mainWeight, $categoryWeights);
        $itemWeightScale = $this->normalizeMainWeightForItems($mainWeight, $itemWeights);

        $columns = [];
        foreach ($items as $item) {
            $kind = $this->getItemKind($item);
            $rawWeight = (float) $item->getWeight();
            $weightScale = $item instanceof GradebookCategory ? $categoryWeightScale : $itemWeightScale;
            $relativeWeight = 0.0 !== $weightScale ? round(100 * $rawWeight / $weightScale, 1) : 0.0;
            if ($hasScoreModel && !$item instanceof GradebookCategory) {
                // With a score model, the title of an evaluation or a link does not carry its weight.
                $relativeWeight = null;
            }

            $details = $detailItems[$this->getItemKey($item)] ?? [];
            foreach ($details as $detail) {
                $columns[] = [
                    'key' => $this->getItemKey($detail),
                    'id' => (int) $detail->getId(),
                    'kind' => $this->getItemKind($detail),
                    'title' => $this->getItemTitle($detail, $course, $session, $groupId),
                    'weight' => (float) $detail->getWeight(),
                    'relativeWeight' => (float) $detail->getWeight(),
                    'visible' => 1 === (int) $detail->getVisible(),
                    'categoryTitle' => $this->getItemTitle($item, $course, $session),
                ];
            }

            $columns[] = [
                'key' => $this->getItemKey($item),
                'id' => (int) $item->getId(),
                'kind' => $kind,
                'title' => $this->getItemTitle($item, $course, $session, $groupId),
                'hasDetails' => [] !== $details,
                'weight' => $item instanceof GradebookLink
                    && GradebookLinkResourceResolver::LINK_FORUM_PARTICIPATION === (int) $item->getType()
                    ? max(
                        (float) ($item->getPointsOne() ?? 0),
                        (float) (($item->getPointsMany() ?? 0) ?: ($item->getPointsOne() ?? 0)),
                    )
                    : $rawWeight,
                'relativeWeight' => $relativeWeight,
                'visible' => $item instanceof GradebookCategory
                    ? (bool) $item->getVisible()
                    : 1 === (int) $item->getVisible(),
            ];
        }

        return $columns;
    }

    /**
     * @return array<string, mixed>
     */
    private function calculateItem(
        GradebookCategory|GradebookEvaluation|GradebookLink $item,
        GradebookCategory $currentCategory,
        User $student,
        Course $course,
        ?Session $session,
    ): array {
        if ($item instanceof GradebookCategory) {
            return $this->scoreCalculator->calculateCategory($item, $student, $course, $session, true);
        }

        $configuredResult = $this->scoreCalculator->calculateConfiguredItem(
            $item,
            $currentCategory,
            $student,
            $course,
            $session,
        );
        if (null !== $configuredResult) {
            return $configuredResult;
        }

        if ($item instanceof GradebookEvaluation) {
            return $this->scoreCalculator->calculateEvaluation($item, $student);
        }

        return $this->scoreCalculator->calculateLink($item, $student, $course, $session);
    }

    private function getItemKind(GradebookCategory|GradebookEvaluation|GradebookLink $item): string
    {
        return match (true) {
            $item instanceof GradebookCategory => 'category',
            $item instanceof GradebookEvaluation => 'evaluation',
            default => 'link',
        };
    }

    private function getItemKey(GradebookCategory|GradebookEvaluation|GradebookLink $item): string
    {
        return $this->getItemKind($item).':'.(int) $item->getId();
    }

    private function getItemTitle(
        GradebookCategory|GradebookEvaluation|GradebookLink $item,
        Course $course,
        ?Session $session,
        int $groupId = 0,
    ): string {
        if ($item instanceof GradebookCategory || $item instanceof GradebookEvaluation) {
            return (string) $item->getTitle();
        }

        $normalized = $this->linkResourceResolver->normalizeLink($item, $course, $session, $groupId, false);

        return (string) ($normalized['title'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeCategory(GradebookCategory $category): array
    {
        return [
            'id' => (int) $category->getId(),
            'title' => $category->getTitle(),
            'weight' => (float) $category->getWeight(),
            'calculationMode' => $category->getCalculationMode()->value,
            'parentId' => null !== $category->getParent() ? (int) $category->getParent()->getId() : 0,
            'locked' => (bool) $category->getLocked(),
            'certificateMinScore' => $this->getCertificateMinScore($category),
        ];
    }

    /**
     * The minimum certification score of the category, as a percentage. 0 means no minimum.
     */
    private function getCertificateMinScore(GradebookCategory $category): float
    {
        return max(0.0, (float) ($category->getCertifMinScore() ?? 0));
    }

    /**
     * Whether the total of a learner reaches the minimum certification score of the category,
     * rounded as the certificate generator rounds it. Always false when the category has no
     * minimum, since every learner would reach it.
     *
     * @param array<string, mixed>|null $total the total as calculated, before any display conversion
     */
    private function reachesCertificateMinScore(?array $total, float $certificateMinScore): bool
    {
        if ($certificateMinScore <= 0.0 || true !== ($total['hasResult'] ?? false) || !is_numeric($total['percentage'] ?? null)) {
            return false;
        }

        return round((float) $total['percentage'], 2) >= $certificateMinScore;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSettings(GradebookCategory $category): array
    {
        return [
            'numberDecimals' => max(
                0,
                (int) ($this->settingsManager->getSetting('gradebook.gradebook_number_decimals', true) ?: 0),
            ),
            'calculationMode' => $category->getCalculationMode()->value,
            'allowComments' => $this->contextResolver->isSettingEnabled('gradebook.allow_gradebook_comments'),
            'allowSkillRelItems' => $this->contextResolver->isSettingEnabled('skill.allow_skill_rel_items'),
            'hideGraph' => $this->contextResolver->isSettingEnabled('gradebook.gradebook_hide_graph'),
            'hideTable' => $this->contextResolver->isSettingEnabled('gradebook.gradebook_hide_table'),
            'highlightManualValidation' => $this->contextResolver->isSettingEnabled(
                'gradebook.gradebook_highlight_manual_validation',
            ),
            'detailedAdminView' => $this->contextResolver->isSettingEnabled('gradebook.gradebook_detailed_admin_view'),
            'hidePdfReportButton' => $this->contextResolver->isSettingEnabled('gradebook.gradebook_hide_pdf_report_button'),
            'reportScoreStyle' => $this->getReportScoreStyle(),
            'customScoreStandalone' => $this->contextResolver->isSettingEnabled('gradebook.gradebook_score_display_custom_standalone')
                && $this->contextResolver->isSettingEnabled('gradebook.gradebook_score_display_custom'),
            'useExerciseScoreSettingsInCategories' => $this->contextResolver->isSettingEnabled(
                'gradebook.gradebook_use_exercise_score_settings_in_categories',
            ),
            'useExerciseScoreSettingsInTotal' => $this->contextResolver->isSettingEnabled(
                'gradebook.gradebook_use_exercise_score_settings_in_total',
            ),
            'exerciseMinScore' => $this->getNumericSetting('exercise.exercise_min_score'),
            'exerciseMaxScore' => $this->getNumericSetting('exercise.exercise_max_score'),
        ];
    }

    /**
     * @return list<array{id: int, variable: string, label: string}>
     */
    private function getExtraFieldDefinitions(): array
    {
        $setting = $this->settingsManager->getDecodedSetting('gradebook.gradebook_flatview_extrafields_columns');
        if (!\is_array($setting) || !isset($setting['variables']) || !\is_array($setting['variables'])) {
            return [];
        }

        $variables = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $setting['variables'],
        ))));
        if ([] === $variables) {
            return [];
        }

        $definitions = [];
        // Any field that the platform has chosen for this page, also those that the learner does not see in the profile.
        foreach ($this->extraFieldRepository->findBy(['itemType' => ExtraField::USER_FIELD_TYPE, 'variable' => $variables]) as $field) {
            $variable = $field->getVariable();
            $definitions[$variable] = [
                'id' => (int) $field->getId(),
                'variable' => $variable,
                'label' => (string) ($field->getDisplayText() ?: $variable),
            ];
        }

        $ordered = [];
        foreach ($variables as $variable) {
            if (isset($definitions[$variable])) {
                $ordered[] = $definitions[$variable];
            }
        }

        return $ordered;
    }

    /**
     * @param list<int>                                             $userIds
     * @param list<array{id: int, variable: string, label: string}> $fields
     *
     * @return array<int, array<string, string>>
     */
    private function getExtraFieldValues(array $userIds, array $fields): array
    {
        if ([] === $userIds || [] === $fields) {
            return [];
        }

        $fieldIds = array_map(static fn (array $field): int => $field['id'], $fields);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT
                field_values.item_id AS user_id,
                field.variable,
                field_values.field_value AS value
               FROM extra_field_values field_values
               INNER JOIN extra_field field
                   ON field.id = field_values.field_id
              WHERE field.item_type = :itemType
                AND field.id IN (:fieldIds)
                AND field_values.item_id IN (:userIds)
              ORDER BY field_values.id ASC',
            [
                'itemType' => ExtraField::USER_FIELD_TYPE,
                'fieldIds' => $fieldIds,
                'userIds' => $userIds,
            ],
            [
                'fieldIds' => ArrayParameterType::INTEGER,
                'userIds' => ArrayParameterType::INTEGER,
            ],
        );

        $result = [];
        foreach ($rows as $row) {
            $userId = (int) $row['user_id'];
            $variable = (string) $row['variable'];
            $value = trim((string) ($row['value'] ?? ''));
            if (isset($result[$userId][$variable]) && '' !== $value) {
                $result[$userId][$variable] .= ', '.$value;
            } else {
                $result[$userId][$variable] = $value;
            }
        }

        return $result;
    }

    /**
     * Learners among $userIds who completed at least one manual validation item of a learning path of the course
     * (and session), in any attempt. Empty when gradebook_highlight_manual_validation is off.
     *
     * @param list<int> $userIds
     *
     * @return array<int, true> keyed by user id
     */
    private function getManualValidationUserIds(array $userIds, Course $course, ?Session $session): array
    {
        if ([] === $userIds || !$this->contextResolver->isSettingEnabled('gradebook.gradebook_highlight_manual_validation')) {
            return [];
        }

        $params = [
            'itemType' => CLpItem::TYPE_MANUAL_VALIDATION,
            'statuses' => ['completed', 'passed', 'succeeded'],
            'courseId' => (int) $course->getId(),
            'userIds' => $userIds,
        ];
        $sessionCondition = 'view.session_id IS NULL';
        if ($session instanceof Session) {
            $sessionCondition = 'view.session_id = :sessionId';
            $params['sessionId'] = (int) $session->getId();
        }

        $userIdsDone = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT view.user_id
               FROM c_lp_item_view item_view
               INNER JOIN c_lp_item item ON item.iid = item_view.lp_item_id
               INNER JOIN c_lp_view view ON view.iid = item_view.lp_view_id
              WHERE item.item_type = :itemType
                AND item_view.status IN (:statuses)
                AND view.c_id = :courseId
                AND view.user_id IN (:userIds)
                AND '.$sessionCondition,
            $params,
            [
                'statuses' => ArrayParameterType::STRING,
                'userIds' => ArrayParameterType::INTEGER,
            ],
        );

        return array_fill_keys(array_map('intval', $userIdsDone), true);
    }

    /**
     * @param list<User> $students
     */
    private function sortStudents(array &$students, string $sortBy, string $sortDirection): void
    {
        $factor = 'desc' === $sortDirection ? -1 : 1;
        usort(
            $students,
            static function (User $left, User $right) use ($sortBy, $factor): int {
                $leftValue = match ($sortBy) {
                    'firstName' => (string) $left->getFirstname(),
                    'lastName' => (string) $left->getLastname(),
                    'username' => $left->getUsername(),
                    default => $left->getFullName(),
                };
                $rightValue = match ($sortBy) {
                    'firstName' => (string) $right->getFirstname(),
                    'lastName' => (string) $right->getLastname(),
                    'username' => $right->getUsername(),
                    default => $right->getFullName(),
                };

                return $factor * strnatcasecmp($leftValue, $rightValue);
            },
        );
    }

    /**
     * The root category is the whole Gradebook, so asking for it explicitly is
     * the same as asking for nothing.
     */
    private function selectCategory(
        GradebookReportCriteria $criteria,
        Course $course,
        ?Session $session,
        GradebookCategory $rootCategory,
    ): GradebookCategory {
        if ($criteria->categoryId <= 0 || $criteria->categoryId === (int) $rootCategory->getId()) {
            return $rootCategory;
        }

        return $this->contextResolver->getCategoryInGradebook($criteria->categoryId, $rootCategory, $course, $session);
    }

    /**
     * @return array<string, int>
     */
    private function buildContext(
        GradebookReportCriteria $criteria,
        Course $course,
        ?Session $session,
        int $groupId,
    ): array {
        return [
            'cid' => (int) $course->getId(),
            'sid' => null !== $session ? (int) $session->getId() : 0,
            'gid' => $groupId,
            'node' => $criteria->node,
        ];
    }

    /**
     * @param list<User> $students
     *
     * @return array<int, string>
     */
    private function getCommentsByUserId(GradebookCategory $category, array $students): array
    {
        $studentIds = array_fill_keys(
            array_map(static fn (User $student): int => (int) $student->getId(), $students),
            true,
        );
        if ([] === $studentIds) {
            return [];
        }

        $comments = [];
        foreach ($this->entityManager->getRepository(GradebookComment::class)->findBy(['gradeBook' => $category]) as $comment) {
            if (!$comment instanceof GradebookComment || null === $comment->getUser()->getId()) {
                continue;
            }
            $userId = (int) $comment->getUser()->getId();
            if (isset($studentIds[$userId])) {
                $comments[$userId] = (string) ($comment->getComment() ?? '');
            }
        }

        return $comments;
    }

    private function sameCategoryContext(GradebookCategory $category, Course $course, ?Session $session): bool
    {
        if ((int) $category->getCourse()->getId() !== (int) $course->getId()) {
            return false;
        }

        $categorySessionId = null !== $category->getSession() ? (int) $category->getSession()->getId() : 0;
        $sessionId = null !== $session ? (int) $session->getId() : 0;

        return $categorySessionId === $sessionId;
    }

    /**
     * Exercise results are displayed through the platform exercise score scale in legacy Gradebook.
     * Category/total conversion is controlled by the Gradebook compatibility settings.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    private function applyExerciseDisplaySettings(
        GradebookCategory|GradebookEvaluation|GradebookLink $item,
        array $result,
        array $settings,
    ): array {
        if ($item instanceof GradebookLink
            && GradebookLinkResourceResolver::LINK_EXERCISE === (int) $item->getType()
        ) {
            return $this->convertScoreToExercisePlatformScale($result, $settings);
        }

        if ($item instanceof GradebookCategory
            && true === ($settings['useExerciseScoreSettingsInTotal'] ?? false)
        ) {
            return $this->convertScoreToExercisePlatformScale($result, $settings);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    public function convertScoreToExercisePlatformScale(array $result, array $settings): array
    {
        $minimum = $settings['exerciseMinScore'] ?? null;
        $maximum = $settings['exerciseMaxScore'] ?? null;
        $score = $result['score'] ?? null;
        $weight = $result['maxScore'] ?? null;
        if (!is_numeric($minimum) || !is_numeric($maximum) || !is_numeric($score) || !is_numeric($weight)) {
            return $result;
        }

        $minimum = (float) $minimum;
        $maximum = (float) $maximum;
        $weight = (float) $weight;
        if ($maximum <= $minimum) {
            return $result;
        }

        $convertedScore = 0.0 !== $weight
            ? $minimum + (($maximum - $minimum) * (float) $score / $weight)
            : $minimum;
        $result['score'] = $convertedScore;
        $result['maxScore'] = $maximum;
        $result['percentage'] = 0.0 !== $maximum ? ($convertedScore / $maximum) * 100.0 : null;

        return $result;
    }

    /**
     * @return array{exerciseMinScore: float|null, exerciseMaxScore: float|null}
     */
    public function getExerciseScaleSettings(): array
    {
        return [
            'exerciseMinScore' => $this->getNumericSetting('exercise.exercise_min_score'),
            'exerciseMaxScore' => $this->getNumericSetting('exercise.exercise_max_score'),
        ];
    }

    private function getNumericSetting(string $name): ?float
    {
        $value = $this->settingsManager->getSetting($name, true);
        if (!\is_scalar($value) || '' === trim((string) $value) || !is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }

    private function getReportScoreStyle(): int
    {
        $value = (int) ($this->settingsManager->getSetting('gradebook.gradebook_report_score_style', true) ?: 0);

        return $value >= 1 && $value <= 14 ? $value : 7;
    }

    /**
     * @param array<string, mixed>      $result   the score as calculated, before any display conversion
     * @param array<string, mixed>|null $model
     * @param array<string, mixed>      $settings
     *
     * @return array{label: string, cssClass: string, showLabel: bool}|null
     */
    private function resolveScoreLevel(array $result, ?array $model, array $settings): ?array
    {
        if (null === $model || true !== ($result['hasResult'] ?? false)) {
            return null;
        }

        $percentage = $this->convertScoreToExercisePlatformScale($result, $settings)['percentage'] ?? null;
        $level = is_numeric($percentage) ? $this->scoreModelHelper->resolveLevel($model, (float) $percentage) : null;
        if (null !== $level && '' !== $level['label']) {
            $level['label'] = $this->translator->trans($level['label']);
        }

        return $level;
    }

    /**
     * @param array<string, mixed>                                         $result
     * @param array<string, mixed>                                         $settings
     * @param list<array{score: float, display: string}>                   $ranges
     * @param array{label: string, cssClass: string, showLabel: bool}|null $scoreLevel
     *
     * @return array<string, mixed>
     */
    private function decorateScoreResult(
        array $result,
        array $settings,
        array $ranges,
        bool $upperLimitIncluded,
        ?float $colorSplit = null,
        ?array $scoreLevel = null,
    ): array {
        $result['belowColorSplit'] = false;
        $result['scoreLevel'] = $scoreLevel;
        if (true !== ($result['hasResult'] ?? false)) {
            $result['display'] = '';
            $result['customScore'] = null;

            return $result;
        }

        $percentage = is_numeric($result['percentage'] ?? null) ? (float) $result['percentage'] : null;
        $customScore = null !== $percentage
            ? $this->resolveScoreDisplay($percentage, $ranges, $upperLimitIncluded)
            : null;
        $result['customScore'] = $customScore;
        $result['display'] = $this->formatReportScore(
            $result['score'] ?? null,
            $result['maxScore'] ?? null,
            $percentage,
            (int) ($settings['reportScoreStyle'] ?? 7),
            $customScore,
            max(0, min(6, (int) ($settings['numberDecimals'] ?? 2))),
        );
        if (null !== $scoreLevel) {
            $result['display'] = $scoreLevel['label'];
        } elseif (null !== $colorSplit && null !== $percentage) {
            $result['belowColorSplit'] = $percentage < $colorSplit;
        }

        return $result;
    }

    /**
     * @param list<array{score: float, display: string}> $ranges
     */
    private function resolveScoreDisplay(float $percentage, array $ranges, bool $upperLimitIncluded): ?string
    {
        if ([] === $ranges) {
            return null;
        }

        $score = max(0.0, min(100.0, $percentage));
        foreach ($ranges as $range) {
            $limit = $range['score'];
            if (($upperLimitIncluded && $score <= $limit)
                || (!$upperLimitIncluded && ($score < $limit || 100.0 === $limit))
            ) {
                return $range['display'];
            }
        }

        return $ranges[array_key_last($ranges)]['display'] ?? null;
    }

    private function formatReportScore(
        mixed $score,
        mixed $maxScore,
        ?float $percentage,
        int $style,
        ?string $customScore,
        int $decimals,
    ): string {
        if (null === $score && null === $percentage) {
            return '';
        }

        $scoreText = is_numeric($score) ? number_format((float) $score, $decimals, '.', '') : '';
        $maxText = is_numeric($maxScore) ? number_format((float) $maxScore, $decimals, '.', '') : '';
        $percentText = null !== $percentage ? number_format($percentage, $decimals, '.', '').'%' : '';
        $division = '' !== $scoreText && '' !== $maxText ? $scoreText.' / '.$maxText : $scoreText;
        $customSuffix = null !== $customScore && '' !== trim($customScore) ? ' - '.$customScore : '';

        return match ($style) {
            1 => $division,
            2, 4 => $percentText,
            3 => '' !== $division && '' !== $percentText ? $percentText.' ('.$division.')' : $division.$percentText,
            5 => is_numeric($score) && is_numeric($maxScore) && 0.0 !== (float) $maxScore
                ? number_format((float) $score / (float) $maxScore, $decimals, '.', '')
                : '',
            6 => $percentText,
            7, 13 => $scoreText,
            8 => '',
            9 => ('' !== $division && '' !== $percentText ? $percentText.' ('.$division.')' : $division.$percentText).$customSuffix,
            10 => $customScore ?? '',
            11 => $scoreText.$customSuffix,
            12 => $scoreText.$this->spellOut($scoreText).$customSuffix,
            14 => null !== $percentage ? (string) round($percentage) : '',
            default => $scoreText,
        };
    }

    private function spellOut(string $scoreText): string
    {
        if ('' === $scoreText) {
            return '';
        }
        $letters = (new NumberFormatter($this->translator->getLocale(), NumberFormatter::SPELLOUT))->format((float) $scoreText);

        return false === $letters ? '' : ' ('.mb_strtoupper($letters).')';
    }

    /**
     * @param list<float> $itemWeights
     */
    private function normalizeMainWeightForItems(float $mainWeight, array $itemWeights): float
    {
        if ($mainWeight <= 0.0) {
            return 1.0;
        }

        $maximum = 0.0;
        $hasFractionalRatio = false;
        foreach ($itemWeights as $itemWeight) {
            $maximum = max($maximum, $itemWeight);
            if ($itemWeight > 0.0 && ($itemWeight < 1.0 || abs($itemWeight - floor($itemWeight)) > 0.00001)) {
                $hasFractionalRatio = true;
            }
        }

        if ($mainWeight <= 1.0 && $maximum > 1.0) {
            return $mainWeight * 100.0;
        }

        if ($mainWeight > 1.0 && $maximum <= 1.0 && $hasFractionalRatio) {
            return $mainWeight / 100.0;
        }

        return $mainWeight;
    }

    private function emptyReport(
        GradebookReportCriteria $criteria,
        Course $course,
        ?Session $session,
        int $groupId,
    ): GradebookReport {
        $report = new GradebookReport();
        $report->context = $this->buildContext($criteria, $course, $session, $groupId);
        $report->settings = [
            'allowComments' => $this->contextResolver->isSettingEnabled('gradebook.allow_gradebook_comments'),
            'allowSkillRelItems' => $this->contextResolver->isSettingEnabled('skill.allow_skill_rel_items'),
            'hideGraph' => $this->contextResolver->isSettingEnabled('gradebook.gradebook_hide_graph'),
            'hideTable' => $this->contextResolver->isSettingEnabled('gradebook.gradebook_hide_table'),
            'reportScoreStyle' => $this->getReportScoreStyle(),
            'customScoreStandalone' => false,
            'useExerciseScoreSettingsInCategories' => $this->contextResolver->isSettingEnabled(
                'gradebook.gradebook_use_exercise_score_settings_in_categories',
            ),
            'useExerciseScoreSettingsInTotal' => $this->contextResolver->isSettingEnabled(
                'gradebook.gradebook_use_exercise_score_settings_in_total',
            ),
            'exerciseMinScore' => $this->getNumericSetting('exercise.exercise_min_score'),
            'exerciseMaxScore' => $this->getNumericSetting('exercise.exercise_max_score'),
        ];

        return $report;
    }
}
