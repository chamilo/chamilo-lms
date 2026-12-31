<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * Results of the tests taken inside the learning paths of a course: by learner (formerly
 * tracking/course_session_report.php) and by question (formerly tracking/question_course_report.php).
 *
 * Only the finished attempts made from a learning path count, of the given session or outside any session.
 */
final readonly class LearningPathExerciseResults
{
    private const string FINISHED_ATTEMPT = "exercise.c_id = :courseId
        AND COALESCE(exercise.session_id, 0) = :sessionId
        AND exercise.exe_exo_id IN (:quizIds)
        AND exercise.status = ''
        AND exercise.orig_lp_id <> 0
        AND exercise.orig_lp_item_id <> 0";

    public function __construct(
        private Connection $connection,
        private CLpRepository $learningPathRepository,
    ) {}

    /**
     * The average score (%) and the number of attempts of each user.
     *
     * @return array<int, array{score: float, attempts: int}>
     */
    public function getScoresByUser(Course $course, ?Session $session): array
    {
        $quizIds = $this->getQuizIds($course, $session);
        if ([] === $quizIds) {
            return [];
        }

        $scores = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT exercise.exe_user_id AS userId,
                    AVG(exercise.score * 100 / exercise.max_score) AS average,
                    COUNT(*) AS attempts
               FROM track_e_exercises exercise
              WHERE '.self::FINISHED_ATTEMPT.'
                AND exercise.max_score > 0
           GROUP BY exercise.exe_user_id',
            ...$this->attemptParameters($course, $session, $quizIds)
        ) as $row) {
            $scores[(int) $row['userId']] = [
                'score' => round((float) $row['average'], 2),
                'attempts' => (int) $row['attempts'],
            ];
        }

        return $scores;
    }

    /**
     * Every question of those tests, answered or not, with its average marks and the number of answers.
     *
     * @return list<array{id: int, title: string, weighting: float, averageMarks: float, quantity: int}>
     */
    public function getQuestions(Course $course, ?Session $session): array
    {
        $quizIds = $this->getQuizIds($course, $session);
        if ([] === $quizIds) {
            return [];
        }

        $questions = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT quiz_question.quiz_id AS quizId, question.iid AS id, question.question AS title, question.ponderation AS weighting
               FROM c_quiz_rel_question quiz_question
               INNER JOIN c_quiz_question question ON question.iid = quiz_question.question_id
              WHERE quiz_question.quiz_id IN (:quizIds)
           ORDER BY quiz_question.question_order ASC, question.iid ASC',
            ['quizIds' => $quizIds],
            ['quizIds' => ArrayParameterType::INTEGER]
        ) as $row) {
            $questions[(int) $row['quizId']][(int) $row['id']] = [
                'id' => (int) $row['id'],
                'title' => trim(html_entity_decode(strip_tags((string) $row['title']), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'weighting' => (float) $row['weighting'],
                'averageMarks' => 0.0,
                'quantity' => 0,
            ];
        }
        // In the order of the learning paths, and each question once.
        $list = [];
        foreach ($quizIds as $quizId) {
            $list += $questions[$quizId] ?? [];
        }

        // An answer with several options has several rows: the last one has the marks of the question.
        foreach ($this->connection->fetchAllAssociative(
            'SELECT attempt.question_id AS id, AVG(attempt.marks) AS averageMarks, COUNT(*) AS quantity
               FROM track_e_attempt attempt
               INNER JOIN (
                    SELECT MAX(answer.id) AS id
                      FROM track_e_attempt answer
                      INNER JOIN track_e_exercises exercise ON exercise.exe_id = answer.exe_id
                     WHERE '.self::FINISHED_ATTEMPT.'
                  GROUP BY answer.exe_id, answer.question_id
               ) last_answer ON last_answer.id = attempt.id
           GROUP BY attempt.question_id',
            ...$this->attemptParameters($course, $session, $quizIds)
        ) as $row) {
            if (isset($list[(int) $row['id']])) {
                $list[(int) $row['id']]['averageMarks'] = round((float) $row['averageMarks'], 2);
                $list[(int) $row['id']]['quantity'] = (int) $row['quantity'];
            }
        }

        return array_values($list);
    }

    /**
     * The marks of the questions of each attempt, by question category. An attempt without categories is not listed.
     *
     * @param list<int> $attemptIds
     *
     * @return array<int, list<array{title: string, score: float, maxScore: float}>>
     */
    public function getCategoryScores(array $attemptIds): array
    {
        if ([] === $attemptIds) {
            return [];
        }

        $types = ['ids' => ArrayParameterType::INTEGER];
        $questionIds = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT exercise.exe_id AS attemptId, exercise.data_tracking AS questionIds
               FROM track_e_exercises exercise
              WHERE exercise.exe_id IN (:ids)',
            ['ids' => $attemptIds],
            $types
        ) as $row) {
            $questionIds[(int) $row['attemptId']] = array_filter(array_map('intval', explode(',', (string) $row['questionIds'])));
        }

        $allQuestionIds = array_values(array_unique(array_merge(...array_values($questionIds))));
        if ([] === $allQuestionIds) {
            return [];
        }

        $categories = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT question.iid AS questionId, question.ponderation AS weighting, category.iid AS categoryId, category.title AS title
               FROM c_quiz_question question
               INNER JOIN c_quiz_question_rel_category question_category ON question_category.question_id = question.iid
               INNER JOIN c_quiz_question_category category ON category.iid = question_category.category_id
              WHERE question.iid IN (:ids)',
            ['ids' => $allQuestionIds],
            $types
        ) as $row) {
            $categories[(int) $row['questionId']][] = $row;
        }

        // An answer with several options has several rows: the last one has the marks of the question.
        $marks = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT answer.exe_id AS attemptId, answer.question_id AS questionId, answer.marks AS marks
               FROM track_e_attempt answer
              WHERE answer.exe_id IN (:ids)
           ORDER BY answer.id ASC',
            ['ids' => $attemptIds],
            $types
        ) as $row) {
            $marks[(int) $row['attemptId']][(int) $row['questionId']] = (float) $row['marks'];
        }

        $scores = [];
        foreach ($questionIds as $attemptId => $ids) {
            $attemptScores = [];
            foreach ($ids as $questionId) {
                foreach ($categories[$questionId] ?? [] as $category) {
                    $categoryId = (int) $category['categoryId'];
                    $attemptScores[$categoryId] ??= ['title' => (string) $category['title'], 'score' => 0.0, 'maxScore' => 0.0];
                    $attemptScores[$categoryId]['score'] += $marks[$attemptId][$questionId] ?? 0.0;
                    $attemptScores[$categoryId]['maxScore'] += (float) $category['weighting'];
                }
            }
            if ([] !== $attemptScores) {
                usort($attemptScores, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));
                $scores[$attemptId] = $attemptScores;
            }
        }

        return $scores;
    }

    /**
     * @return list<int>
     */
    private function getQuizIds(Course $course, ?Session $session): array
    {
        /** @var CLp[] $learningPaths */
        $learningPaths = $this->learningPathRepository->findAllByCourse($course, $session)->getQuery()->getResult();
        if ([] === $learningPaths) {
            return [];
        }

        $quizIds = [];
        foreach ($this->connection->fetchAllAssociative(
            "SELECT item.lp_id AS lpId, item.path AS path
               FROM c_lp_item item
              WHERE item.lp_id IN (:lpIds) AND item.item_type = 'quiz'
           ORDER BY item.display_order ASC, item.iid ASC",
            ['lpIds' => array_map(static fn (CLp $learningPath): int => (int) $learningPath->getIid(), $learningPaths)],
            ['lpIds' => ArrayParameterType::INTEGER]
        ) as $row) {
            $quizIds[(int) $row['lpId']][] = (int) $row['path'];
        }

        $ordered = [];
        foreach ($learningPaths as $learningPath) {
            array_push($ordered, ...($quizIds[(int) $learningPath->getIid()] ?? []));
        }

        return array_values(array_unique($ordered));
    }

    /**
     * @param list<int> $quizIds
     *
     * @return array{0: array<string, mixed>, 1: array<string, int>}
     */
    private function attemptParameters(Course $course, ?Session $session, array $quizIds): array
    {
        return [
            ['courseId' => (int) $course->getId(), 'sessionId' => (int) $session?->getId(), 'quizIds' => $quizIds],
            ['courseId' => ParameterType::INTEGER, 'sessionId' => ParameterType::INTEGER, 'quizIds' => ArrayParameterType::INTEGER],
        ];
    }
}
