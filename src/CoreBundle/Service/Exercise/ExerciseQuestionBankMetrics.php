<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Doctrine\ORM\EntityManagerInterface;

/** Course/session-scoped usage and completed attempt metrics for the question bank. */
final readonly class ExerciseQuestionBankMetrics
{
    public const array SORT_FIELDS = ['title', 'category', 'difficulty', 'score', 'occurrences', 'correctAttempts', 'incorrectAttempts'];
    public const array METRIC_FIELDS = ['occurrences', 'correctAttempts', 'incorrectAttempts'];

    public function __construct(
        private EntityManagerInterface $entityManager
    ) {}

    /**
     * @param list<int> $ids
     */
    public function getMetrics(array $ids, Course $course, ?Session $session, ?string $sortMetric = null): array
    {
        $result = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($chunk as $id) {
                $result[$id] = ['occurrences' => 0, 'correctAttempts' => 0, 'incorrectAttempts' => 0];
            }
            if (null === $sortMetric || 'occurrences' === $sortMetric) {
                $usage = $this->entityManager->createQueryBuilder()
                    ->select('IDENTITY(relation.question) AS questionId', 'COUNT(DISTINCT quiz.iid) AS occurrences')
                    ->from(CQuizRelQuestion::class, 'relation')
                    ->innerJoin('relation.quiz', 'quiz')
                    ->innerJoin('quiz.resourceNode', 'node')
                    ->innerJoin('node.resourceLinks', 'link')
                    ->where('IDENTITY(relation.question) IN (:ids)')
                    ->andWhere('IDENTITY(link.course) = :courseId')
                    ->andWhere('link.deletedAt IS NULL AND link.endVisibilityAt IS NULL')
                    ->setParameter('ids', $chunk)
                    ->setParameter('courseId', $course->getId())
                    ->groupBy('relation.question')
                ;
                if (null === $session) {
                    $usage->andWhere('link.session IS NULL');
                } else {
                    $usage->andWhere('(link.session IS NULL OR IDENTITY(link.session) = :sessionId)')
                        ->setParameter('sessionId', $session->getId())
                    ;
                }
                foreach ($usage->getQuery()->getArrayResult() as $row) {
                    $result[(int) $row['questionId']]['occurrences'] = (int) $row['occurrences'];
                }
            }
            if ('occurrences' === $sortMetric) {
                continue;
            }

            // One observation per question and completed exercise attempt, not per answer row.
            $attempts = $this->entityManager->createQueryBuilder()
                ->select('attempt.questionId AS questionId', 'tracked.exeId AS attemptId', 'SUM(attempt.marks) AS marks', 'question.ponderation AS maxScore')
                ->from(TrackEAttempt::class, 'attempt')
                ->innerJoin('attempt.trackExercise', 'tracked')
                ->innerJoin(CQuizQuestion::class, 'question', 'ON', 'question.iid = attempt.questionId')
                ->where('attempt.questionId IN (:ids)')
                ->andWhere('IDENTITY(tracked.course) = :courseId')
                // Oracle stores the empty status as NULL.
                ->andWhere('(tracked.status IN (:completed) OR tracked.status IS NULL)')
                ->setParameter('ids', $chunk)
                ->setParameter('courseId', $course->getId())
                ->setParameter('completed', ['', 'completed'])
                ->groupBy('attempt.questionId, tracked.exeId, question.ponderation')
            ;
            if (null === $session) {
                $attempts->andWhere('tracked.session IS NULL');
            } else {
                $attempts->andWhere('IDENTITY(tracked.session) = :sessionId')
                    ->setParameter('sessionId', $session->getId())
                ;
            }
            // The questions to check are a text column: a database that cannot group by one (Oracle stores it as a
            // CLOB) gets them in a second query, by attempt, instead of in the grouped one.
            $rows = $attempts->getQuery()->getArrayResult();
            $pending = $this->pendingQuestionsByAttempt(array_values(array_unique(array_map(static fn (array $row): int => (int) $row['attemptId'], $rows))));
            foreach ($rows as $row) {
                $id = (int) $row['questionId'];
                $metric = self::classifyAttempt($id, (float) $row['marks'], (float) $row['maxScore'], $pending[(int) $row['attemptId']] ?? '');
                if (null !== $metric) {
                    ++$result[$id][$metric];
                }
            }
        }

        return $result;
    }

    /**
     * @param list<int> $attemptIds
     *
     * @return array<int, string> the questions to check of each attempt, as the comma separated list it is stored as
     */
    private function pendingQuestionsByAttempt(array $attemptIds): array
    {
        $pending = [];
        // Oracle accepts at most 1000 values in an IN list.
        foreach (array_chunk($attemptIds, 500) as $chunk) {
            $rows = $this->entityManager->createQueryBuilder()
                ->select('tracked.exeId AS attemptId', 'tracked.questionsToCheck AS pending')
                ->from(TrackEExercise::class, 'tracked')
                ->where('tracked.exeId IN (:attempts)')
                ->setParameter('attempts', $chunk)
                ->getQuery()
                ->getArrayResult()
            ;
            foreach ($rows as $row) {
                $pending[(int) $row['attemptId']] = (string) $row['pending'];
            }
        }

        return $pending;
    }

    public static function classifyAttempt(int $questionId, float $marks, float $maxScore, string $pending): ?string
    {
        if ($maxScore <= 0 || \in_array($questionId, array_map('intval', explode(',', $pending)), true)) {
            return null;
        }

        // Scores are stored to two decimal places. A partial answer is below full score.
        return round($marks, 2) >= round($maxScore, 2) ? 'correctAttempts' : 'incorrectAttempts';
    }

    /**
     * @param list<int> $ids
     */
    public static function sortIds(array $ids, array $metrics, string $field, string $direction): array
    {
        usort($ids, static function (int $left, int $right) use ($metrics, $field, $direction): int {
            $comparison = ($metrics[$left][$field] ?? 0) <=> ($metrics[$right][$field] ?? 0);

            return ('DESC' === $direction ? -$comparison : $comparison) ?: ($left <=> $right);
        });

        return $ids;
    }
}
