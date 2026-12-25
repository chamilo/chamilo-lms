<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseQuestionBank;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Service\Exercise\ExerciseQuestionBankClassification;
use Chamilo\CoreBundle\Service\Exercise\ExerciseQuestionBankMetrics;
use Chamilo\CoreBundle\Service\Exercise\ExerciseQuestionBankMutationGuard;
use Chamilo\CoreBundle\Service\Exercise\SelectWordsQuestion;
use Chamilo\CoreBundle\Service\Exercise\SimpleTrueFalseQuestion;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProviderInterface<ExerciseQuestionBank>
 */
final readonly class ExerciseQuestionBankProvider implements ProviderInterface
{
    public function __construct(
        private CidReqHelper $cidReqHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private CQuizRepository $quizRepository,
        private Security $security,
        private SettingsManager $settingsManager,
        private IsAllowedToEditHelper $isAllowedToEditHelper,
        private ExerciseQuestionBankClassification $classification,
        private ExerciseQuestionBankMetrics $metrics,
        private ExerciseQuestionBankMutationGuard $mutationGuard,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ExerciseQuestionBank
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        if (!$this->isAllowedToEditHelper->check(coach: true)) {
            throw new AccessDeniedHttpException('You are not allowed to manage the question bank in this context.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $exerciseId = isset($uriVariables['exerciseId']) ? (int) $uriVariables['exerciseId'] : 0;
        $quiz = $exerciseId > 0
            ? ($this->quizRepository->findInCourseContext($exerciseId, $course, $session)
                ?? throw new NotFoundHttpException('The requested exercise was not found.'))
            : null;
        if ($quiz instanceof CQuiz && $this->isAdaptiveFeedbackExercise($quiz)) {
            throw new AccessDeniedHttpException('Question recycling is not available in adaptive/direct feedback exercises.');
        }

        $fields = $this->classification->getFields();
        $filters = $this->getFilters($request);
        $filters['questionFields'] = $this->classification->getFilters($request, $fields);
        $page = max(1, (int) $filters['page']);
        $itemsPerPage = min(100, max(5, (int) $filters['itemsPerPage']));
        $existingQuestionIds = $quiz instanceof CQuiz ? $this->getExistingQuestionIds($quiz) : [];
        $totalItems = $this->countQuestions($quiz, $course, $session, $filters);
        $items = $this->getQuestions($quiz, $course, $session, $filters, $existingQuestionIds, $page, $itemsPerPage, $fields);

        $response = new ExerciseQuestionBank();
        $response->exerciseId = $exerciseId;
        $response->title = $quiz instanceof CQuiz ? $quiz->getTitle() : 'Recycle existing questions';
        $response->items = $items;
        $response->questionFields = $this->classification->getDefinitions($fields);
        $response->exerciseQuestionCount = \count(array_unique($existingQuestionIds));
        $response->categoryOptions = $this->getCategoryOptions($course, $session);
        $response->exerciseOptions = $this->getExerciseOptions($quiz, $course, $session);
        $response->difficultyOptions = $this->getDifficultyOptions();
        $response->questionTypeOptions = $this->getQuestionTypeOptions($quiz instanceof CQuiz ? (int) $quiz->getFeedbackType() : 0);
        $response->filters = $filters;
        $response->legacyUrls = [];
        $response->page = $page;
        $response->itemsPerPage = $itemsPerPage;
        $response->totalItems = $totalItems;
        $response->canManage = true;
        $response->globalMode = !$quiz instanceof CQuiz;
        $response->canDelete = $this->canRunRestrictedAction();

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilters(Request $request): array
    {
        $sortField = $request->query->getString('sortField', 'title');
        $sortDirection = strtoupper($request->query->getString('sortDirection', 'ASC'));
        if (!\in_array($sortField, ExerciseQuestionBankMetrics::SORT_FIELDS, true) || !\in_array($sortDirection, ['ASC', 'DESC'], true)) {
            throw new BadRequestHttpException('Invalid question bank sort order.');
        }

        return [
            'sortField' => $sortField,
            'sortDirection' => $sortDirection,
            'page' => max(1, $request->query->getInt('page', 1)),
            'itemsPerPage' => max(5, $request->query->getInt('itemsPerPage', 20)),
            'search' => trim((string) $request->query->get('search', '')),
            'categoryId' => $request->query->getInt('categoryId'),
            'sourceExerciseId' => $request->query->getInt('sourceExerciseId'),
            'difficulty' => $request->query->getInt('difficulty', -1),
            'questionType' => $request->query->getInt('questionType', -1),
        ];
    }

    /**
     * @return array<int, int>
     */
    private function getExistingQuestionIds(CQuiz $quiz): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(relQuestion.question) AS questionId')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(static fn (array $row): int => (int) $row['questionId'], $rows);
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function countQuestions(?CQuiz $quiz, Course $course, ?Session $session, array $filters): int
    {
        $queryBuilder = $this->createQuestionQueryBuilder($quiz, $course, $session, $filters);
        $queryBuilder->select('COUNT(DISTINCT question.iid)');

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    /**
     * @param array<string, mixed> $filters
     * @param array<int, int>      $existingQuestionIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function getQuestions(
        ?CQuiz $quiz,
        Course $course,
        ?Session $session,
        array $filters,
        array $existingQuestionIds,
        int $page,
        int $itemsPerPage,
        array $fields,
    ): array {
        $queryBuilder = $this->createQuestionQueryBuilder($quiz, $course, $session, $filters);
        $sortField = $filters['sortField'];
        $direction = $filters['sortDirection'];
        $offset = ($page - 1) * $itemsPerPage;
        $queryBuilder->select('DISTINCT question.iid AS id');
        if (\in_array($sortField, ExerciseQuestionBankMetrics::METRIC_FIELDS, true)) {
            // Rank filtered identifiers using aggregated metrics before page slicing.
            // Do not hydrate the entire bank or issue a query for each question.
            $ids = array_map('intval', array_column($queryBuilder->getQuery()->getArrayResult(), 'id'));
            $rankingMetrics = $this->metrics->getMetrics($ids, $course, $session, $sortField);
            $ids = \array_slice(ExerciseQuestionBankMetrics::sortIds($ids, $rankingMetrics, $sortField, $direction), $offset, $itemsPerPage);
            unset($rankingMetrics);
        } else {
            if ('category' === $sortField) {
                $sortExpression = 'MIN(sortCategory.title)';
                $queryBuilder->leftJoin('question.categories', 'sortCategory')
                    ->addSelect($sortExpression.' AS HIDDEN sortValue')
                    ->groupBy('question.iid')
                    ->orderBy($sortExpression, $direction)->addOrderBy('question.iid', 'ASC')
                ;
            } elseif ('difficulty' === $sortField || 'score' === $sortField) {
                $sortExpression = 'difficulty' === $sortField
                    ? 'CASE WHEN question.level < 1 THEN 1 ELSE question.level END'
                    : 'question.ponderation';
                $queryBuilder->addSelect($sortExpression.' AS HIDDEN sortValue')
                    ->orderBy($sortExpression, $direction)->addOrderBy('question.iid', 'ASC')
                ;
            } else {
                // The text of the question is a CLOB on Oracle, which can neither be selected with DISTINCT nor sorted
                // as it is. The filters select the identifiers; the text only sorts them, in a query of its own.
                $queryBuilder = $this->entityManager->createQueryBuilder()
                    ->select('sorted.iid AS id')
                    ->from(CQuizQuestion::class, 'sorted')
                    ->where('sorted.iid IN ('.$queryBuilder->select('question.iid')->getDQL().')')
                    ->setParameters($queryBuilder->getParameters())
                    ->orderBy('sorted.question', $direction)->addOrderBy('sorted.iid', 'ASC')
                ;
            }
            $queryBuilder->setFirstResult($offset)->setMaxResults($itemsPerPage);
            $ids = array_map('intval', array_column($queryBuilder->getQuery()->getArrayResult(), 'id'));
        }
        if ([] === $ids) {
            return [];
        }
        $metrics = $this->metrics->getMetrics($ids, $course, $session);
        $categoryRows = $this->entityManager->createQueryBuilder()
            ->select('question.iid AS id', 'MIN(category.title) AS label')
            ->from(CQuizQuestion::class, 'question')
            ->leftJoin('question.categories', 'category')
            ->where('question.iid IN (:ids)')
            ->setParameter('ids', $ids)
            ->groupBy('question.iid')
            ->getQuery()->getArrayResult()
        ;
        $categoryLabels = array_column($categoryRows, 'label', 'id');
        $byId = [];
        foreach ($this->entityManager->getRepository(CQuizQuestion::class)->findBy(['iid' => $ids]) as $question) {
            $byId[(int) $question->getIid()] = $question;
        }
        $values = $this->classification->getValues($ids, $fields);
        $flags = null === $quiz && empty($this->cidReqHelper->getGroupId())
            ? $this->mutationGuard->getFlags($ids, $course, $session) : [];
        $canAssignScores = null === $quiz && $this->canRunRestrictedAction();
        $canClassify = [] !== array_filter($fields, static fn ($field): bool => true === $field->isChangeable());

        $items = [];
        foreach ($ids as $id) {
            $question = $byId[$id] ?? null;
            if (!$question instanceof CQuizQuestion || null === $question->getIid()) {
                continue;
            }

            $questionId = (int) $question->getIid();
            $type = (int) $question->getType();
            $alreadyInExercise = \in_array($questionId, $existingQuestionIds, true);
            $allowedByFeedback = $quiz instanceof CQuiz ? $this->isQuestionTypeAllowedByFeedback($type, (int) $quiz->getFeedbackType()) : true;
            $questionMetrics = $metrics[$questionId];
            $usedInActiveQuiz = $questionMetrics['occurrences'] > 0;
            $questionFlags = $flags[$questionId] ?? [];
            $items[] = [
                'id' => $questionId,
                'title' => $question->getQuestion(),
                'description' => (string) $question->getDescription(),
                'type' => $type,
                'typeLabel' => SelectWordsQuestion::isMarked($question) ? SelectWordsQuestion::LABEL : (SimpleTrueFalseQuestion::isMarked($question) ? SimpleTrueFalseQuestion::LABEL : $this->getQuestionTypeLabel($type)),
                'typeIcon' => SelectWordsQuestion::isMarked($question) ? SelectWordsQuestion::ICON : (SimpleTrueFalseQuestion::isMarked($question) ? SimpleTrueFalseQuestion::ICON : $this->getQuestionTypeIcon($type)),
                'categoryLabel' => (string) ($categoryLabels[$questionId] ?? ''),
                'difficulty' => max(1, (int) $question->getLevel()),
                'occurrences' => $questionMetrics['occurrences'],
                'correctAttempts' => $questionMetrics['correctAttempts'],
                'incorrectAttempts' => $questionMetrics['incorrectAttempts'],
                'fieldValues' => $values[$questionId] ?? [],
                'canClassify' => $canClassify && ($questionFlags['canClassify'] ?? false),
                'canAssignScores' => $canAssignScores && 1 === $type && ($questionFlags['canAssignScores'] ?? false),
                'score' => (float) $question->getPonderation(),
                'alreadyInExercise' => $alreadyInExercise,
                'usedInActiveTest' => $usedInActiveQuiz,
                'canReuse' => $quiz instanceof CQuiz && !$alreadyInExercise && $allowedByFeedback,
                'canEdit' => !($quiz instanceof CQuiz) && !$usedInActiveQuiz,
                'canDelete' => !($quiz instanceof CQuiz) && !$usedInActiveQuiz && $this->canRunRestrictedAction(),
                'blockedReason' => $allowedByFeedback ? '' : 'This question type is not compatible with the current feedback mode.',
            ];
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function createQuestionQueryBuilder(?CQuiz $quiz, Course $course, ?Session $session, array $filters): QueryBuilder
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->from(CQuizQuestion::class, 'question')
            ->leftJoin('question.resourceNode', 'questionNode')
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
        ;

        $existsQuestionLink = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(ResourceLink::class, 'questionLink')
            ->where('questionLink.resourceNode = questionNode')
            ->andWhere('IDENTITY(questionLink.course) = :courseId')
        ;
        $this->applyActiveLinkConstraints($existsQuestionLink, 'questionLink', $session, true);

        $existsViaQuiz = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(CQuizRelQuestion::class, 'scopeRelation')
            ->innerJoin('scopeRelation.quiz', 'scopeQuiz')
            ->innerJoin('scopeQuiz.resourceNode', 'scopeNode')
            ->innerJoin('scopeNode.resourceLinks', 'scopeLinks')
            ->where('scopeRelation.question = question')
            ->andWhere('IDENTITY(scopeLinks.course) = :courseId')
        ;
        $this->applyActiveLinkConstraints($existsViaQuiz, 'scopeLinks', $session, true);

        $queryBuilder->andWhere(
            $queryBuilder->expr()->orX(
                $queryBuilder->expr()->exists($existsQuestionLink->getDQL()),
                $queryBuilder->expr()->exists($existsViaQuiz->getDQL())
            )
        );

        $this->applyQuestionFilters($queryBuilder, $quiz, $course, $session, $filters);
        $this->classification->applyFilters($queryBuilder, $filters['questionFields']);

        if (null !== $session) {
            $queryBuilder->setParameter('sessionId', (int) $session->getId(), Types::INTEGER);
        }

        return $queryBuilder;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function applyQuestionFilters(QueryBuilder $queryBuilder, ?CQuiz $quiz, Course $course, ?Session $session, array $filters): void
    {
        $categoryId = (int) ($filters['categoryId'] ?? 0);
        if ($categoryId > 0) {
            $queryBuilder
                ->innerJoin('question.categories', 'category')
                ->andWhere('category.iid = :categoryId')
                ->setParameter('categoryId', $categoryId, Types::INTEGER)
            ;
        }

        $difficulty = (int) ($filters['difficulty'] ?? -1);
        if (-1 !== $difficulty) {
            $queryBuilder
                ->andWhere('question.level = :difficulty')
                ->setParameter('difficulty', $difficulty, Types::INTEGER)
            ;
        }

        $questionType = (int) ($filters['questionType'] ?? -1);
        if ($questionType > 0) {
            $queryBuilder
                ->andWhere('question.type = :questionType')
                ->setParameter('questionType', $questionType, Types::INTEGER)
            ;
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ('' !== $search) {
            if (ctype_digit($search)) {
                $queryBuilder
                    ->andWhere('(question.iid = :searchId OR question.question LIKE :searchText OR question.description LIKE :searchText)')
                    ->setParameter('searchId', (int) $search, Types::INTEGER)
                    ->setParameter('searchText', '%'.$search.'%', Types::STRING)
                ;
            } else {
                $queryBuilder
                    ->andWhere('(question.question LIKE :searchText OR question.description LIKE :searchText)')
                    ->setParameter('searchText', '%'.$search.'%', Types::STRING)
                ;
            }
        }

        $sourceExerciseId = (int) ($filters['sourceExerciseId'] ?? 0);
        if ($sourceExerciseId > 0) {
            $this->applySourceExerciseFilter($queryBuilder, $sourceExerciseId, $course, $session);
        } elseif (-1 === $sourceExerciseId) {
            $this->applyOrphanQuestionFilter($queryBuilder, $course, $session);
        }
    }

    private function applySourceExerciseFilter(QueryBuilder $queryBuilder, int $sourceExerciseId, Course $course, ?Session $session): void
    {
        $sourceFilter = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(CQuizRelQuestion::class, 'sourceRelation')
            ->innerJoin('sourceRelation.quiz', 'sourceQuiz')
            ->innerJoin('sourceQuiz.resourceNode', 'sourceNode')
            ->innerJoin('sourceNode.resourceLinks', 'sourceLinks')
            ->where('sourceRelation.question = question')
            ->andWhere('sourceQuiz.iid = :sourceExerciseId')
            ->andWhere('IDENTITY(sourceLinks.course) = :courseId')
        ;
        $this->applyActiveLinkConstraints($sourceFilter, 'sourceLinks', $session, true);

        $queryBuilder
            ->andWhere($queryBuilder->expr()->exists($sourceFilter->getDQL()))
            ->setParameter('sourceExerciseId', $sourceExerciseId, Types::INTEGER)
        ;
    }

    private function applyOrphanQuestionFilter(QueryBuilder $queryBuilder, Course $course, ?Session $session): void
    {
        $activeQuizQuestion = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from(CQuizRelQuestion::class, 'orphanRelation')
            ->innerJoin('orphanRelation.quiz', 'orphanQuiz')
            ->innerJoin('orphanQuiz.resourceNode', 'orphanNode')
            ->innerJoin('orphanNode.resourceLinks', 'orphanLinks')
            ->where('orphanRelation.question = question')
            ->andWhere('IDENTITY(orphanLinks.course) = :courseId')
        ;
        $this->applyActiveLinkConstraints($activeQuizQuestion, 'orphanLinks', $session, true);

        $queryBuilder->andWhere($queryBuilder->expr()->not($queryBuilder->expr()->exists($activeQuizQuestion->getDQL())));
    }

    private function applyActiveLinkConstraints(QueryBuilder $queryBuilder, string $alias, ?Session $session, bool $includeCourseWhenSessionSelected): void
    {
        $queryBuilder
            ->andWhere($alias.'.deletedAt IS NULL')
            ->andWhere($alias.'.endVisibilityAt IS NULL')
            ->andWhere($alias.'.visibility IN (0,2)')
        ;

        $this->applySessionFilter($queryBuilder, $alias, $session, $includeCourseWhenSessionSelected);
    }

    private function applySessionFilter(QueryBuilder $queryBuilder, string $alias, ?Session $session, bool $includeCourseWhenSessionSelected = false): void
    {
        if (null !== $session) {
            if ($includeCourseWhenSessionSelected) {
                $queryBuilder->andWhere('(IDENTITY('.$alias.'.session) = :sessionId OR '.$alias.'.session IS NULL)');

                return;
            }

            $queryBuilder->andWhere('IDENTITY('.$alias.'.session) = :sessionId');

            return;
        }

        $queryBuilder->andWhere($alias.'.session IS NULL');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getCategoryOptions(Course $course, ?Session $session): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('category')
            ->from(CQuizQuestionCategory::class, 'category')
            ->innerJoin('category.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->andWhere('IDENTITY(links.course) = :courseId')
            ->andWhere('links.deletedAt IS NULL')
            ->andWhere('links.endVisibilityAt IS NULL')
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->orderBy('category.title', 'ASC')
        ;

        $this->applySessionFilter($queryBuilder, 'links', $session);

        if (null !== $session) {
            $queryBuilder->setParameter('sessionId', (int) $session->getId(), Types::INTEGER);
        }

        $items = [['value' => 0, 'label' => 'All']];
        foreach ($queryBuilder->getQuery()->getResult() as $category) {
            if ($category instanceof CQuizQuestionCategory && null !== $category->getIid()) {
                $items[] = ['value' => (int) $category->getIid(), 'label' => $category->getTitle()];
            }
        }

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getExerciseOptions(?CQuiz $currentQuiz, Course $course, ?Session $session): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('quiz')
            ->from(CQuiz::class, 'quiz')
            ->innerJoin('quiz.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->andWhere('IDENTITY(links.course) = :courseId')
            ->andWhere('links.deletedAt IS NULL')
            ->andWhere('links.endVisibilityAt IS NULL')
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->orderBy('quiz.title', 'ASC')
        ;

        $this->applySessionFilter($queryBuilder, 'links', $session);
        if (null !== $session) {
            $queryBuilder->setParameter('sessionId', (int) $session->getId(), Types::INTEGER);
        }

        $items = [
            ['value' => 0, 'label' => 'All tests'],
            ['value' => -1, 'label' => 'Orphan questions'],
        ];
        foreach ($queryBuilder->getQuery()->getResult() as $quiz) {
            if ($quiz instanceof CQuiz && null !== $quiz->getIid()) {
                $label = $quiz->getTitle();
                if ($currentQuiz instanceof CQuiz && (int) $quiz->getIid() === (int) $currentQuiz->getIid()) {
                    $label = '> '.$label;
                }
                $items[] = ['value' => (int) $quiz->getIid(), 'label' => $label];
            }
        }

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getDifficultyOptions(): array
    {
        $items = [['value' => -1, 'label' => 'All']];
        for ($level = 0; $level <= 5; $level++) {
            $items[] = ['value' => $level, 'label' => (string) $level];
        }

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getQuestionTypeOptions(int $feedbackType): array
    {
        $items = [['value' => -1, 'label' => 'All']];
        foreach ($this->getQuestionTypeDefinitions() as $definition) {
            $type = (int) $definition['type'];
            if (8 === $type || !$this->isQuestionTypeAllowedByFeedback($type, $feedbackType)) {
                continue;
            }

            $items[] = ['value' => $type, 'label' => $definition['label']];
        }

        return $items;
    }

    private function isQuestionTypeAllowedByFeedback(int $type, int $feedbackType): bool
    {
        if (1 === $feedbackType) {
            return \in_array($type, [1, 8], true);
        }

        if (3 === $feedbackType) {
            return \in_array($type, [1, 2, 16, 18], true);
        }

        return true;
    }

    private function isAdaptiveFeedbackExercise(CQuiz $quiz): bool
    {
        return 1 === (int) $quiz->getFeedbackType();
    }

    private function canRunRestrictedAction(): bool
    {
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return true;
        }

        return !$this->isSettingEnabled('exercise.limit_exercise_teacher_access');
    }

    private function isSettingEnabled(string $name): bool
    {
        return 'true' === $this->settingsManager->getSetting($name, true);
    }

    private function getQuestionTypeLabel(int $type): string
    {
        foreach ($this->getQuestionTypeDefinitions() as $definition) {
            if ($type === (int) $definition['type']) {
                return $definition['label'];
            }
        }

        return 'Question';
    }

    private function getQuestionTypeIcon(int $type): string
    {
        foreach ($this->getQuestionTypeDefinitions() as $definition) {
            if ($type === (int) $definition['type']) {
                return $definition['icon'];
            }
        }

        return 'quiz.png';
    }

    /**
     * @return array<int, array{type: int, label: string, icon: string}>
     */
    private function getQuestionTypeDefinitions(): array
    {
        return [
            ['type' => 1, 'label' => 'Multiple choice', 'icon' => 'mcua.png'],
            ['type' => 2, 'label' => 'Multiple answer', 'icon' => 'mcma.png'],
            ['type' => 3, 'label' => 'Fill blanks or form', 'icon' => 'fill_in_blanks.png'],
            ['type' => 4, 'label' => 'Matching', 'icon' => 'matching.png'],
            ['type' => 5, 'label' => 'Open question', 'icon' => 'open_answer.png'],
            ['type' => 6, 'label' => 'Image zones', 'icon' => 'hotspot.png'],
            ['type' => 8, 'label' => 'Hotspot delineation', 'icon' => 'hotspot_delineation.png'],
            ['type' => 9, 'label' => 'Exact Selection', 'icon' => 'mcmac.png'],
            ['type' => 10, 'label' => 'Unique answer with unknown', 'icon' => 'mcuao.png'],
            ['type' => 11, 'label' => "Multiple answer true/false/don't know", 'icon' => 'mcmao.png'],
            ['type' => 12, 'label' => "Combination true/false/don't-know", 'icon' => 'mcmaco.png'],
            ['type' => 13, 'label' => 'Oral expression', 'icon' => 'audio_question.png'],
            ['type' => 14, 'label' => 'Global multiple answer', 'icon' => 'mcmagl.png'],
            ['type' => 15, 'label' => 'Media question', 'icon' => 'media.png'],
            ['type' => 16, 'label' => 'Calculated answer', 'icon' => 'calculated_answer.png'],
            ['type' => 17, 'label' => 'Unique answer with images', 'icon' => 'uaimg.png'],
            ['type' => 18, 'label' => 'Sequence ordering', 'icon' => 'ordering.png'],
            ['type' => 19, 'label' => 'Match by dragging', 'icon' => 'matchingdrag.png'],
            ['type' => 20, 'label' => 'Annotation', 'icon' => 'annotation.png'],
            ['type' => 21, 'label' => 'Reading comprehension', 'icon' => 'reading_comprehension.png'],
            ['type' => 22, 'label' => 'Multiple answer true/false with degree of certainty', 'icon' => 'mccert.png'],
            ['type' => 23, 'label' => 'Upload Answer', 'icon' => 'file_upload_question.png'],
            ['type' => 24, 'label' => 'Matching combination', 'icon' => 'matching_co.png'],
            ['type' => 25, 'label' => 'Matching draggable combination', 'icon' => 'matchingdrag_co.png'],
            ['type' => 26, 'label' => 'Hotspot combination', 'icon' => 'hotspot_co.png'],
            ['type' => 27, 'label' => 'Fill in blanks combination', 'icon' => 'fill_in_blanks_co.png'],
            ['type' => 28, 'label' => 'Multiple Answer Dropdown Combination', 'icon' => 'mcma_dropdown_co.png'],
            ['type' => 29, 'label' => 'Multiple Answer Dropdown', 'icon' => 'mcma_dropdown.png'],
            ['type' => 31, 'label' => 'Page break', 'icon' => 'page_end.png'],
        ];
    }
}
