<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseQuestionBank;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Helpers\SessionContentWriteHelper;
use Chamilo\CoreBundle\Service\Exercise\ExerciseQuestionBankClassification;
use Chamilo\CoreBundle\Service\Exercise\ExerciseQuestionBankMutationGuard;
use Chamilo\CoreBundle\Service\Exercise\SimpleTrueFalseQuestion;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use const SORT_NUMERIC;

/**
 * @implements ProcessorInterface<ExerciseQuestionBank, ExerciseQuestionBank>
 */
final readonly class ExerciseQuestionBankProcessor implements ProcessorInterface
{
    private const ACTION_REUSE = 'reuse';
    private const ACTION_DELETE = 'delete';
    private const ACTION_ASSIGN_SCORES = 'assign_scores';
    private const ACTION_CLASSIFY = 'classify';
    private const LP_ITEM_TYPE_QUIZ = 'quiz';

    public function __construct(
        private CidReqHelper $cidReqHelper,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private CQuizRepository $quizRepository,
        private Security $security,
        private SettingsManager $settingsManager,
        private IsAllowedToEditHelper $isAllowedToEditHelper,
        private ExerciseQuestionBankClassification $classification,
        private ExerciseQuestionBankMutationGuard $mutationGuard,
        private SessionContentWriteHelper $sessionContentWriteHelper,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ExerciseQuestionBank
    {
        if (!$data instanceof ExerciseQuestionBank) {
            throw new BadRequestHttpException('Invalid exercise question bank action payload.');
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        if (!$this->isAllowedToEditHelper->check(coach: true)) {
            throw new AccessDeniedHttpException('You are not allowed to manage the question bank in this context.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $exerciseId = isset($uriVariables['exerciseId']) ? (int) $uriVariables['exerciseId'] : (int) ($data->exerciseId ?? 0);
        $quiz = $exerciseId > 0
            ? ($this->quizRepository->findInCourseContext($exerciseId, $course, $session)
                ?? throw new NotFoundHttpException('The requested exercise was not found.'))
            : null;
        if ($quiz instanceof CQuiz && !$this->sessionContentWriteHelper->canModify($quiz, $course, $session)) {
            throw new AccessDeniedHttpException('This exercise belongs to the base course and cannot be changed from a session.');
        }
        if ($quiz instanceof CQuiz && $this->isExerciseReadOnlyFromLearningPath((int) $quiz->getIid())) {
            throw new AccessDeniedHttpException('This exercise is read-only because it is included in a learning path.');
        }

        $action = strtolower(trim($data->action));
        if (\in_array($action, [self::ACTION_ASSIGN_SCORES, self::ACTION_CLASSIFY], true)) {
            if (null !== $quiz || isset($uriVariables['exerciseId']) || !empty($this->cidReqHelper->getGroupId())) {
                throw new AccessDeniedHttpException('Use the course question bank to update question scores or classification.');
            }

            return $this->updateBankQuestions($data, $action, $course, $session);
        }
        if (!\in_array($action, [self::ACTION_REUSE, self::ACTION_DELETE], true)) {
            throw new BadRequestHttpException('Unsupported question bank action.');
        }

        if (self::ACTION_REUSE === $action) {
            if ($quiz instanceof CQuiz && $this->isAdaptiveFeedbackExercise($quiz)) {
                throw new AccessDeniedHttpException('Question recycling is not available in adaptive/direct feedback exercises.');
            }

            [$addedCount, $skippedCount] = $this->reuseQuestions($quiz, $data, $course, $session);
        } else {
            $addedCount = $this->deleteQuestions($data, $course, $session);
            $skippedCount = 0;
        }
        $this->entityManager->flush();

        $response = new ExerciseQuestionBank();
        $response->exerciseId = $exerciseId;
        $response->action = $action;
        $response->questionId = $data->questionId;
        $response->questionIds = $data->questionIds;
        $response->success = true;
        $response->addedCount = $addedCount;
        $response->skippedCount = $skippedCount;
        if (self::ACTION_DELETE === $action) {
            $response->message = 1 === $addedCount ? 'Question deleted' : 'Questions deleted';

            return $response;
        }

        $response->message = 1 === $addedCount ? 'Question added to the test' : 'Questions added to the test';

        return $response;
    }

    private function updateBankQuestions(ExerciseQuestionBank $data, string $action, Course $course, ?Session $session): ExerciseQuestionBank
    {
        if (!array_is_list($data->questionIds) || \count($data->questionIds) > 100) {
            throw new BadRequestHttpException('Invalid question selection.');
        }
        foreach ($data->questionIds as $id) {
            if (!\is_int($id) || $id <= 0) {
                throw new BadRequestHttpException('Invalid question selection.');
            }
        }
        if (null !== $data->questionId && $data->questionId <= 0) {
            throw new BadRequestHttpException('Invalid question selection.');
        }
        $ids = $this->getSubmittedQuestionIds($data);
        $scoreAction = self::ACTION_ASSIGN_SCORES === $action;
        if ([] === $ids || \count($ids) > 100 || (!$scoreAction && 1 !== \count($ids))) {
            throw new BadRequestHttpException('Invalid question selection.');
        }
        if ($scoreAction) {
            if (!$this->canRunRestrictedAction()) {
                throw new AccessDeniedHttpException('You are not allowed to assign question scores in this context.');
            }
            ExerciseQuestionBankMutationGuard::validateScores($data->correctScore, $data->incorrectScore);
        }
        sort($ids, SORT_NUMERIC);
        $this->entityManager->getConnection()->transactional(function () use ($ids, $scoreAction, $data, $course, $session): void {
            $questions = [];
            foreach ($ids as $id) {
                // Acquire every lock before checking the mutation scope and historical usage.
                $question = $this->entityManager->find(CQuizQuestion::class, $id, LockMode::PESSIMISTIC_WRITE);
                if (!$question instanceof CQuizQuestion) {
                    throw new NotFoundHttpException('The requested question was not found.');
                }
                $questions[$id] = $question;
            }
            foreach ($questions as $question) {
                if (!$this->isQuestionInContext($question, $course, $session)
                    || !$this->sessionContentWriteHelper->canModify($question, $course, $session)
                ) {
                    throw new AccessDeniedHttpException('The requested question does not belong to the current course context.');
                }
            }
            $flags = $this->mutationGuard->getFlags($ids, $course, $session);
            $answersByQuestion = [];
            foreach ($questions as $id => $question) {
                $flag = $scoreAction ? 'canAssignScores' : 'canClassify';
                if (!($flags[$id][$flag] ?? false)) {
                    throw new AccessDeniedHttpException('The selected question cannot be updated safely in this context.');
                }
                if ($scoreAction) {
                    $answers = $this->getAnswers($question);
                    if (1 !== (int) $question->getType() || !ExerciseQuestionBankMutationGuard::hasValidSingleAnswer($answers)) {
                        throw new BadRequestHttpException('Only unused, valid single-answer questions can receive bulk scores.');
                    }
                    if (SimpleTrueFalseQuestion::isMarked($question) && 0.0 !== (float) $data->incorrectScore) {
                        throw new BadRequestHttpException('Simple true/false questions require a zero score for the incorrect answer.');
                    }
                    $answersByQuestion[$id] = $answers;
                }
            }
            // No entity is changed until every selected question has passed validation.
            if ($scoreAction) {
                foreach ($questions as $id => $question) {
                    $question->setPonderation((float) $data->correctScore);
                    foreach ($answersByQuestion[$id] as $answer) {
                        $answer->setPonderation(1 === $answer->getCorrect() ? (float) $data->correctScore : (float) $data->incorrectScore);
                    }
                }
            } else {
                $this->classification->save($ids[0], $data->fieldValues);
            }
            $this->entityManager->flush();
        });

        $response = new ExerciseQuestionBank();
        $response->exerciseId = 0;
        $response->action = $action;
        $response->questionIds = $ids;
        $response->success = true;
        $response->updatedCount = \count($ids);
        $response->message = $scoreAction ? 'Question scores updated' : 'Question classification updated';

        return $response;
    }

    private function isExerciseReadOnlyFromLearningPath(int $exerciseId): bool
    {
        if ($this->isSettingEnabled('lp.force_edit_exercise_in_lp')) {
            return false;
        }

        return null !== $this->entityManager->createQueryBuilder()
            ->select('lpItem.iid')
            ->from(CLpItem::class, 'lpItem')
            ->andWhere('lpItem.itemType = :itemType')
            ->andWhere('lpItem.path = :exerciseId OR lpItem.ref = :exerciseId')
            ->setParameter('itemType', self::LP_ITEM_TYPE_QUIZ, Types::STRING)
            ->setParameter('exerciseId', (string) $exerciseId, Types::STRING)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function reuseQuestions(?CQuiz $quiz, ExerciseQuestionBank $data, Course $course, ?Session $session): array
    {
        if (!$quiz instanceof CQuiz) {
            throw new BadRequestHttpException('A valid exercise id is required.');
        }

        $questionIds = $this->getSubmittedQuestionIds($data);
        if ([] === $questionIds) {
            throw new BadRequestHttpException('Select at least one question.');
        }

        $addedCount = 0;
        $skippedCount = 0;
        $nextOrder = $this->getNextQuestionOrder($quiz);
        foreach ($questionIds as $questionId) {
            $question = $this->getQuestionFromCurrentContext($questionId, $course, $session);
            if (!$this->isQuestionTypeAllowedByFeedback((int) $question->getType(), (int) $quiz->getFeedbackType())) {
                $skippedCount++;

                continue;
            }

            if ($this->hasQuestion($quiz, $questionId)) {
                $skippedCount++;

                continue;
            }

            $relation = new CQuizRelQuestion();
            $relation
                ->setQuiz($quiz)
                ->setQuestion($question)
                ->setQuestionOrder($nextOrder)
            ;
            $this->entityManager->persist($relation);
            $nextOrder++;
            $addedCount++;
        }

        if (0 === $addedCount) {
            throw new BadRequestHttpException('No question was added.');
        }

        return [$addedCount, $skippedCount];
    }

    private function deleteQuestions(ExerciseQuestionBank $data, Course $course, ?Session $session): int
    {
        if (!$this->canRunRestrictedAction()) {
            throw new AccessDeniedHttpException('You are not allowed to delete questions in this context.');
        }

        $questionIds = $this->getSubmittedQuestionIds($data);
        if ([] === $questionIds) {
            throw new BadRequestHttpException('Select at least one question.');
        }

        $deletedCount = 0;
        foreach ($questionIds as $questionId) {
            $question = $this->getQuestionFromCurrentContext($questionId, $course, $session);
            if (!$this->sessionContentWriteHelper->canModify($question, $course, $session)
                || $this->isQuestionUsedInActiveQuiz($question, $course, $session)
            ) {
                continue;
            }

            foreach ($this->getAnswers($question) as $answer) {
                $this->entityManager->remove($answer);
            }
            $this->entityManager->remove($question);
            $deletedCount++;
        }

        if (0 === $deletedCount) {
            throw new BadRequestHttpException('No question was deleted.');
        }

        return $deletedCount;
    }

    /**
     * @return array<int, int>
     */
    private function getSubmittedQuestionIds(ExerciseQuestionBank $data): array
    {
        $questionIds = array_map('intval', $data->questionIds);
        if (null !== $data->questionId && (int) $data->questionId > 0) {
            $questionIds[] = (int) $data->questionId;
        }

        return array_values(array_unique(array_filter($questionIds, static fn (int $questionId): bool => $questionId > 0)));
    }

    private function getQuestionFromCurrentContext(int $questionId, Course $course, ?Session $session): CQuizQuestion
    {
        $question = $this->entityManager->getRepository(CQuizQuestion::class)->find($questionId);
        if (!$question instanceof CQuizQuestion || null === $question->getIid()) {
            throw new NotFoundHttpException('The requested question was not found.');
        }

        if ($this->isQuestionInContext($question, $course, $session)) {
            return $question;
        }

        throw new AccessDeniedHttpException('The requested question does not belong to the current course context.');
    }

    private function isQuestionInContext(CQuizQuestion $question, Course $course, ?Session $session): bool
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('question.iid')
            ->from(CQuizQuestion::class, 'question')
            ->leftJoin('question.resourceNode', 'questionNode')
            ->andWhere('question.iid = :questionId')
            ->setParameter('questionId', (int) $question->getIid())
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setMaxResults(1)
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

        if (null !== $session) {
            $queryBuilder->setParameter('sessionId', (int) $session->getId(), Types::INTEGER);
        }

        return null !== $queryBuilder->getQuery()->getOneOrNullResult();
    }

    private function hasQuestion(CQuiz $quiz, int $questionId): bool
    {
        $result = $this->entityManager->createQueryBuilder()
            ->select('relQuestion.iid')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->andWhere('IDENTITY(relQuestion.question) = :questionId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('questionId', $questionId, Types::INTEGER)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        return null !== $result;
    }

    private function getNextQuestionOrder(CQuiz $quiz): int
    {
        $maxOrder = $this->entityManager->createQueryBuilder()
            ->select('MAX(relQuestion.questionOrder)')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return max(1, (int) $maxOrder + 1);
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

    /**
     * @return array<int, CQuizAnswer>
     */
    private function getAnswers(CQuizQuestion $question): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('answer')
            ->from(CQuizAnswer::class, 'answer')
            ->andWhere('IDENTITY(answer.question) = :questionId')
            ->setParameter('questionId', (int) $question->getIid(), Types::INTEGER)
            ->getQuery()
            ->getResult()
        ;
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

    private function isQuestionUsedInActiveQuiz(CQuizQuestion $question, Course $course, ?Session $session): bool
    {
        $questionId = (int) ($question->getIid() ?? 0);
        if ($questionId <= 0) {
            return false;
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('relQuestion.iid')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->innerJoin('relQuestion.quiz', 'quiz')
            ->innerJoin('quiz.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->andWhere('IDENTITY(relQuestion.question) = :questionId')
            ->andWhere('IDENTITY(links.course) = :courseId')
            ->andWhere('links.deletedAt IS NULL')
            ->andWhere('links.endVisibilityAt IS NULL')
            ->setParameter('questionId', $questionId, Types::INTEGER)
            ->setParameter('courseId', (int) $course->getId(), Types::INTEGER)
            ->setMaxResults(1)
        ;

        $this->applySessionFilter($queryBuilder, 'links', $session, true);
        if (null !== $session) {
            $queryBuilder->setParameter('sessionId', (int) $session->getId(), Types::INTEGER);
        }

        return null !== $queryBuilder->getQuery()->getOneOrNullResult();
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
}
