<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEAttemptLog;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Tells which questions of an attempt count for its score and its result page.
 *
 * A question left empty counts, with no points. Only the questions that a scenario made the learner skip do not.
 */
final readonly class ExerciseReachedQuestionResolver
{
    private const int FEEDBACK_TYPE_DIRECT = 1;
    private const int FEEDBACK_TYPE_PROGRESSIVE_ADAPTIVE = 4;
    private const int TYPE_FREE_ANSWER = 5;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ExerciseAttemptScoringService $scoringService,
    ) {}

    /**
     * @param array<int, int> $questionIds
     *
     * @return array<int, int>
     */
    public function resolve(CQuiz $quiz, TrackEExercise $attempt, array $questionIds): array
    {
        $attemptId = (int) $attempt->getExeId();
        $feedbackType = (int) $quiz->getFeedbackType();

        if (self::FEEDBACK_TYPE_PROGRESSIVE_ADAPTIVE === $feedbackType) {
            $reachedQuestionIds = $this->getAnsweredQuestionIds($attemptId);
        } elseif (self::FEEDBACK_TYPE_DIRECT === $feedbackType && $this->hasScenario($quiz)) {
            // An empty save writes no answer row, only a log entry
            $reachedQuestionIds = [
                ...$this->getAnsweredQuestionIds($attemptId),
                ...$this->getLoggedQuestionIds($attemptId),
            ];
        } else {
            return $questionIds;
        }

        if ([] === $reachedQuestionIds) {
            return $questionIds;
        }

        return array_values(array_intersect($questionIds, $reachedQuestionIds));
    }

    /**
     * The questions that count when an attempt is finished. The path is rebuilt from the stored scenario and the saved
     * answers, starting at the first question: the client's own navigation is never trusted. A path that stops on a
     * question without an answer (time out, early finish, answers given out of order) counts every remaining question.
     *
     * @param array<int, int> $questionIds the questions of the attempt, in the order they are offered
     *
     * @return array<int, int>
     */
    public function resolvePath(CQuiz $quiz, TrackEExercise $attempt, array $questionIds): array
    {
        $feedbackType = (int) $quiz->getFeedbackType();
        $isProgressive = self::FEEDBACK_TYPE_PROGRESSIVE_ADAPTIVE === $feedbackType;
        if (!$isProgressive && !(self::FEEDBACK_TYPE_DIRECT === $feedbackType && $this->hasScenario($quiz))) {
            return $questionIds;
        }

        $attemptId = (int) $attempt->getExeId();
        $answered = array_flip([
            ...$this->getAnsweredQuestionIds($attemptId),
            ...$this->getLoggedQuestionIds($attemptId),
        ]);
        $indexes = array_flip($questionIds);
        $path = [];
        $count = \count($questionIds);
        $index = 0;
        $tailFrom = $count;

        while ($index < $count) {
            $questionId = $questionIds[$index];
            if (!isset($answered[$questionId])) {
                $tailFrom = $index;

                break;
            }

            $path[$questionId] = true;
            $target = $isProgressive
                ? $this->getProgressiveTarget($quiz, $attempt, $questionIds, $questionId, $path)
                : $this->getScenarioOutcome($quiz, $attemptId, $questionId);

            if ('-1' === $target) {
                break;
            }

            if ('repeat' === $target) {
                $tailFrom = $index + 1;

                break;
            }

            $targetId = ctype_digit($target) ? (int) $target : 0;
            $next = isset($indexes[$targetId]) ? $indexes[$targetId] : $index + 1;
            if (isset($questionIds[$next], $path[$questionIds[$next]])) {
                // Sent back to a question already on the path: the loop was not left
                $tailFrom = 1 + max(array_map(static fn (int $id): int => $indexes[$id], array_keys($path)));

                break;
            }

            $index = $next;
        }

        foreach (\array_slice($questionIds, $tailFrom) as $questionId) {
            $path[$questionId] = true;
        }

        return array_values(array_filter($questionIds, static fn (int $id): bool => isset($path[$id])));
    }

    /**
     * Whether the scenario asks for a new answer to a question of a direct feedback test: its own outcome says
     * "repeat", or the outcome of this or a later question sends the learner back to it or before it.
     *
     * @param array<int, int> $questionIds the questions of the attempt, in the order they are offered
     */
    public function isRepeatAllowed(CQuiz $quiz, TrackEExercise $attempt, array $questionIds, int $questionId): bool
    {
        if (self::FEEDBACK_TYPE_DIRECT !== (int) $quiz->getFeedbackType()) {
            return false;
        }

        $indexes = array_flip($questionIds);
        if (!isset($indexes[$questionId])) {
            return false;
        }

        $attemptId = (int) $attempt->getExeId();
        foreach ($this->getAnsweredQuestionIds($attemptId) as $sourceId) {
            if (!isset($indexes[$sourceId]) || $indexes[$sourceId] < $indexes[$questionId]) {
                continue;
            }

            $target = $this->getScenarioOutcome($quiz, $attemptId, $sourceId);
            if ('repeat' === $target && $sourceId === $questionId) {
                return true;
            }

            $targetId = ctype_digit($target) ? (int) $target : 0;
            if (isset($indexes[$targetId])
                && $indexes[$targetId] <= $indexes[$sourceId]
                && $indexes[$targetId] <= $indexes[$questionId]
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Destination category rules are stored as "threshold:category" pairs separated by "@@". 0 ends the test.
     */
    public function resolveDestinationCategory(int $exerciseId, int $categoryId, float $scoreInCategory): int
    {
        $destinations = (string) $this->entityManager->getConnection()->fetchOne(
            'SELECT destinations FROM c_quiz_rel_category WHERE exercise_id = :exerciseId AND category_id = :categoryId',
            [
                'exerciseId' => $exerciseId,
                'categoryId' => $categoryId,
            ],
            [
                'exerciseId' => Types::INTEGER,
                'categoryId' => Types::INTEGER,
            ]
        );

        if ('' === trim($destinations)) {
            return 0;
        }

        $rules = [];
        foreach (explode('@@', $destinations) as $rule) {
            if (!str_contains($rule, ':')) {
                continue;
            }

            [$threshold, $destination] = array_pad(explode(':', $rule, 2), 2, '0');
            $rules[(int) $threshold] = max(0, (int) $destination);
        }

        ksort($rules);
        foreach ($rules as $threshold => $destinationCategoryId) {
            $matches = 100 === (int) $threshold ? $scoreInCategory <= $threshold : $scoreInCategory < $threshold;
            if ($matches) {
                return $destinationCategoryId;
            }
        }

        return 0;
    }

    /**
     * The scenario destination of a saved answer: "-1", "repeat", "url", a question id or "".
     */
    private function getScenarioOutcome(CQuiz $quiz, int $attemptId, int $questionId): string
    {
        $relation = $this->entityManager->getRepository(CQuizRelQuestion::class)->findOneBy([
            'quiz' => $quiz,
            'question' => $questionId,
        ]);
        if (!$relation instanceof CQuizRelQuestion) {
            return '';
        }

        $destination = json_decode((string) $relation->getDestination(), true);
        if (!\is_array($destination)) {
            return '';
        }

        $key = $this->isSavedAnswerCorrect($attemptId, $relation->getQuestion()) ? 'success' : 'failure';

        return trim((string) ($destination[$key]['type'] ?? ''));
    }

    /**
     * Same rule as the immediate feedback: the saved rows keep the score that was shown to the learner.
     */
    private function isSavedAnswerCorrect(int $attemptId, CQuizQuestion $question): bool
    {
        $questionId = (int) $question->getIid();
        $rows = $this->scoringService->getAttemptRows($attemptId, $questionId);
        if ([] === $rows || self::TYPE_FREE_ANSWER === (int) $question->getType()) {
            return false;
        }

        $maxScore = $this->scoringService->getQuestionWeight($question, $this->scoringService->getQuestionAnswers($questionId));

        return $maxScore > 0.0 && $rows[0]->getMarks() >= $maxScore;
    }

    /**
     * Same moves as the progressive adaptive player: the questions of a category in order, then the first question of
     * the category that its score leads to.
     *
     * @param array<int, int>  $questionIds
     * @param array<int, bool> $path
     */
    private function getProgressiveTarget(CQuiz $quiz, TrackEExercise $attempt, array $questionIds, int $questionId, array $path): string
    {
        $categories = [];
        foreach ($this->entityManager->getRepository(CQuizQuestion::class)->findBy(['iid' => $questionIds]) as $question) {
            $categories[(int) $question->getIid()] = $this->getCategoryId($question);
        }

        $categoryId = $categories[$questionId] ?? 0;
        $inCategory = array_filter($questionIds, static fn (int $id): bool => ($categories[$id] ?? 0) === $categoryId);
        if ($categoryId <= 0 || end($inCategory) !== $questionId) {
            return '';
        }

        $score = 0.0;
        $maxScore = 0.0;
        foreach ($this->getCategoryQuestions($quiz, $categoryId) as $question) {
            $id = (int) $question->getIid();
            $rows = $this->scoringService->getAttemptRows((int) $attempt->getExeId(), $id);
            $score += [] === $rows ? 0.0 : (float) $rows[0]->getMarks();
            $maxScore += $this->scoringService->getQuestionWeight($question, $this->scoringService->getQuestionAnswers($id));
        }

        $destinationId = $this->resolveDestinationCategory(
            (int) $quiz->getIid(),
            $categoryId,
            $maxScore > 0.0 ? round(($score / $maxScore) * 100, 2) : 0.0,
        );
        $destinationQuestions = $destinationId > 0 ? $this->getCategoryQuestions($quiz, $destinationId) : [];
        if ([] === $destinationQuestions) {
            return '-1';
        }

        foreach ($destinationQuestions as $question) {
            // A category is played once
            if (isset($path[(int) $question->getIid()])) {
                return '-1';
            }
        }

        return (string) $destinationQuestions[0]->getIid();
    }

    private function getCategoryId(CQuizQuestion $question): int
    {
        foreach ($question->getCategories() as $category) {
            if ($category instanceof CQuizQuestionCategory) {
                return (int) $category->getIid();
            }
        }

        return 0;
    }

    /**
     * @return array<int, CQuizQuestion>
     */
    private function getCategoryQuestions(CQuiz $quiz, int $categoryId): array
    {
        $relations = $this->entityManager->createQueryBuilder()
            ->select('relQuestion', 'question', 'category')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->innerJoin('relQuestion.question', 'question')
            ->innerJoin('question.categories', 'category')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->andWhere('category.iid = :categoryId')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->setParameter('categoryId', $categoryId, Types::INTEGER)
            ->orderBy('relQuestion.questionOrder', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        return array_map(static fn (CQuizRelQuestion $relation): CQuizQuestion => $relation->getQuestion(), $relations);
    }

    /**
     * True when an answer can send the learner to another question, to another page or to the end of the test.
     * "repeat" and an empty destination skip nothing.
     */
    private function hasScenario(CQuiz $quiz): bool
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('relQuestion.destination AS destination')
            ->from(CQuizRelQuestion::class, 'relQuestion')
            ->andWhere('IDENTITY(relQuestion.quiz) = :exerciseId')
            ->andWhere('relQuestion.destination IS NOT NULL')
            ->setParameter('exerciseId', (int) $quiz->getIid(), Types::INTEGER)
            ->getQuery()
            ->getArrayResult()
        ;

        foreach ($rows as $row) {
            $destination = json_decode((string) $row['destination'], true);
            if (!\is_array($destination)) {
                continue;
            }

            foreach (['success', 'failure'] as $outcome) {
                $type = trim((string) ($destination[$outcome]['type'] ?? ''));
                if ('' !== $type && 'repeat' !== $type) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, int>
     */
    private function getAnsweredQuestionIds(int $attemptId): array
    {
        $questionIds = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT saved.questionId')
            ->from(TrackEAttempt::class, 'saved')
            ->andWhere('IDENTITY(saved.trackExercise) = :attemptId')
            ->setParameter('attemptId', $attemptId, Types::INTEGER)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_map('intval', $questionIds);
    }

    /**
     * @return array<int, int>
     */
    private function getLoggedQuestionIds(int $attemptId): array
    {
        try {
            $questionIds = $this->entityManager->createQueryBuilder()
                ->select('DISTINCT log.questionId')
                ->from(TrackEAttemptLog::class, 'log')
                ->andWhere('IDENTITY(log.trackExercise) = :attemptId')
                ->andWhere('log.eventType IN (:eventTypes)')
                ->setParameter('attemptId', $attemptId, Types::INTEGER)
                ->setParameter('eventTypes', ['saved', 'cleared', 'uploaded'], ArrayParameterType::STRING)
                ->getQuery()
                ->getSingleColumnResult()
            ;
        } catch (TableNotFoundException) {
            // The log table comes with a migration: finishing an attempt must work until it has been applied
            return [];
        }

        return array_map('intval', $questionIds);
    }
}
