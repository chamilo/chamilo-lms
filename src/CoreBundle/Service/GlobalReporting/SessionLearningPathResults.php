<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\Reporting\LearningPathExerciseResults;
use Chamilo\CoreBundle\State\LearningPath\LearningPathReportingProvider;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CLpRepository;
use CourseManager;
use Tracking;

/**
 * The results of a learner in the learning paths of the courses of a session, for the PDF files of the learner report
 * (1.11 mySpace/myStudents.php, actions lp_stats_to_export_pdf, cert_to_export_pdf and lp_quiz_to_export_pdf).
 */
final readonly class SessionLearningPathResults
{
    public function __construct(
        private LearningPathReportingProvider $reportingProvider,
        private LearningPathExerciseResults $exerciseResults,
        private CLpRepository $lpRepository,
    ) {}

    /**
     * The courses of the session where the learner is subscribed, with their learning paths: the ones that the learners
     * see ($published), or the ones that the learner started.
     *
     * @return list<array{title: string, learningPaths: list<array<string, mixed>>}>
     */
    public function getCourses(Session $session, User $learner, bool $published): array
    {
        $courses = [];
        foreach ($session->getCourses() as $sessionCourse) {
            $course = $sessionCourse->getCourse();
            if (!CourseManager::is_user_subscribed_in_course((int) $learner->getId(), $course->getCode(), true, (int) $session->getId())) {
                continue;
            }

            /** @var CLp[] $learningPaths */
            $learningPaths = $this->lpRepository
                ->findAllByCourse($course, $session, onlyPublished: $published)
                ->getQuery()
                ->getResult()
            ;
            // As in the tool: first the ones without category, then each category.
            usort($learningPaths, static fn (CLp $a, CLp $b): int => (int) $a->getCategory()?->getIid() <=> (int) $b->getCategory()?->getIid());

            $results = [];
            foreach ($learningPaths as $learningPath) {
                $result = $this->getLearningPath($learningPath, $course, $session, $learner);
                if ($published || $result['started']) {
                    $results[] = $result;
                }
            }
            $courses[] = ['title' => $course->getTitle(), 'learningPaths' => $results];
        }

        return $courses;
    }

    /**
     * @return array{title: string, started: bool, hideTime: bool, progress: float, score: ?float, seconds: int, items: list<array<string, mixed>>}
     */
    private function getLearningPath(CLp $learningPath, Course $course, Session $session, User $learner): array
    {
        $report = $this->reportingProvider->getLearnerReport($learningPath, $course, $session, $learner);
        $detail = $report->detail;
        $attemptIds = [];
        foreach ($detail['items'] as $item) {
            array_push($attemptIds, ...array_filter(array_column($item['attempts'], 'exerciseAttemptId')));
        }
        $categoryScores = $this->exerciseResults->getCategoryScores($attemptIds);

        $items = [];
        foreach ($detail['items'] as $item) {
            $attempts = [];
            foreach ($item['attempts'] as $attempt) {
                $attempts[] = $attempt + ['categories' => $categoryScores[(int) $attempt['exerciseAttemptId']] ?? []];
            }
            $last = [] === $attempts ? null : $attempts[\count($attempts) - 1];
            $status = (string) ($last['status'] ?? 'not attempted');
            $items[] = [
                'title' => $item['title'],
                'type' => $item['type'],
                'level' => $item['level'],
                'isSection' => \in_array($item['type'], ['dir', 'dokeos_chapter', 'dokeos_module', 'chapter'], true),
                'status' => $status,
                'done' => \in_array($status, ['completed', 'passed'], true),
                'score' => $last['score'] ?? null,
                'maxScore' => $last['maxScore'] ?? null,
                'seconds' => array_sum(array_column($attempts, 'timeSeconds')),
                'attempts' => $attempts,
            ];
        }

        $score = Tracking::get_avg_student_score((int) $learner->getId(), $course, [$report->lpId], $session);

        return [
            'title' => $report->lpTitle,
            'started' => [] !== $detail['lpAttempts'],
            'hideTime' => $report->hideTime,
            'progress' => (float) $detail['progress'],
            'score' => is_numeric($score) ? (float) $score : null,
            'seconds' => array_sum(array_column($items, 'seconds')),
            'items' => $items,
        ];
    }
}
