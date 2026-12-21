<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEAttemptLog;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CourseBundle\Entity\CQuiz;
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

    public function __construct(
        private EntityManagerInterface $entityManager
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
