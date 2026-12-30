<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\ApiResource\LearningPath\LearningPathReporting;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\State\LearningPath\LearningPathReportingProvider;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItemView;
use CourseManager;
use learnpath;
use SessionManager;
use Tracking;
use UserManager;

/**
 * The attempts of a learner in a learning path, for everyone who follows that learner in the course (formerly
 * main/my_space/lp_tracking.php). The learning path tool has the report of all its learners, for its editors only.
 */
final readonly class LearnerLearningPathReport
{
    public function __construct(
        private LearningPathReportingProvider $reportingProvider,
    ) {}

    /**
     * Administrators, the teachers of the course, the superiors and the human resources managers of the learner. A tutor
     * or an administrator of a session only sees the attempts of that session.
     */
    public function canView(GlobalReportingContext $context, int $userId, int $courseId, int $sessionId): bool
    {
        if ($context->isAdministrator) {
            return true;
        }

        $viewerId = $context->currentUserId();
        if ($viewerId === $userId || !learnpath::userIsLearnerOfCourse($userId, $courseId, $sessionId)) {
            return false;
        }

        return CourseManager::isCourseTeacher($viewerId, $courseId)
            || UserManager::userIsBossOfStudent($viewerId, $userId)
            || UserManager::is_user_followed_by_hrm($userId, $viewerId)
            || (
                $sessionId > 0
                && (
                    learnpath::isCoachOfLearnerInCourse($viewerId, $userId, $courseId, $sessionId)
                    || SessionManager::canManageSessionId($sessionId)
                )
            );
    }

    /**
     * Only who teaches the course resets a learning path.
     */
    public function canReset(GlobalReportingContext $context, int $courseId): bool
    {
        return $context->isAdministrator || CourseManager::isCourseTeacher($context->currentUserId(), $courseId);
    }

    /**
     * Who teaches the course, or coaches the learner in the session, opens the results of the tests and exports the
     * SCORM attempts.
     */
    public function canOpenResults(GlobalReportingContext $context, int $userId, int $courseId, int $sessionId): bool
    {
        return $this->canReset($context, $courseId)
            || ($sessionId > 0 && learnpath::isCoachOfLearnerInCourse($context->currentUserId(), $userId, $courseId, $sessionId));
    }

    public function getReport(
        GlobalReportingContext $context,
        CLp $lp,
        Course $course,
        ?Session $session,
        User $learner,
    ): LearningPathReporting {
        $userId = (int) $learner->getId();
        $report = $this->reportingProvider->getLearnerReport($lp, $course, $session, $learner);
        // The score of the other learner reports, which the settings of the learning path decide how to compute.
        $score = Tracking::get_avg_student_score($userId, $course, [$report->lpId], $session);
        $report->detail['score'] = is_numeric($score) ? (float) $score : null;

        $canOpenResults = $this->canOpenResults($context, $userId, $report->courseId, $report->sessionId);
        $query = http_build_query(['courseId' => $report->courseId, 'sessionId' => $report->sessionId]);
        foreach ($report->detail['items'] as &$item) {
            foreach ($item['attempts'] as &$attempt) {
                $attempt['exerciseResultUrl'] = $canOpenResults ? $attempt['exerciseResultUrl'] : '';
                $attempt['pdfUrl'] = $canOpenResults && ([] !== $attempt['interactions'] || [] !== $attempt['objectives'])
                    ? '/api/global-reporting/learners/'.$userId.'/learning-paths/'.$report->lpId.'/attempts/'.$attempt['itemViewId'].'.pdf?'.$query
                    : '';
            }
            unset($attempt);
        }
        unset($item);

        return $report;
    }

    /**
     * The questions of a SCORM attempt and how many of their options are right. As in 1.11, the first interaction is
     * the name of the candidate, a "fill-in" one is the title of a question and the "choice" and "matching" ones that
     * follow it are its options.
     *
     * @return array{candidate: string, questions: array<int, array{title: string, options: array<int, array{text: string, correct: bool}>, correct: int}>, correct: int, total: int}
     */
    public function getScormResults(LearningPathReporting $report, CLpItemView $itemView): array
    {
        $interactions = [];
        foreach ($report->detail['items'] as $item) {
            foreach ($item['attempts'] as $attempt) {
                if ($attempt['itemViewId'] === (int) $itemView->getIid()) {
                    $interactions = $attempt['interactions'];
                }
            }
        }

        $results = ['candidate' => (string) ($interactions[0]['response'] ?? ''), 'questions' => [], 'correct' => 0, 'total' => 0];
        $current = -1;
        foreach (\array_slice($interactions, 1) as $interaction) {
            if ('fill-in' === $interaction['type']) {
                $results['questions'][++$current] = ['title' => $interaction['response'], 'options' => [], 'correct' => 0];
            } elseif (\in_array($interaction['type'], ['choice', 'matching'], true)) {
                if ($current < 0) {
                    $results['questions'][++$current] = ['title' => '', 'options' => [], 'correct' => 0];
                }
                $correct = 'correct' === $interaction['result'];
                $results['questions'][$current]['options'][] = ['text' => $interaction['response'], 'correct' => $correct];
                $results['questions'][$current]['correct'] += (int) $correct;
                $results['correct'] += (int) $correct;
                $results['total']++;
            }
        }

        return $results;
    }
}
