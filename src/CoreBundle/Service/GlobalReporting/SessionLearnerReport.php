<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use CourseManager;
use SessionManager;
use Tracking;

/**
 * The results of a learner in the courses of a session, for the attestation of attendance and the certificate of
 * achievement (1.11 mySpace/session.php?action=export_to_pdf).
 */
final readonly class SessionLearnerReport
{
    public function __construct(
        private CourseRepository $courseRepository,
        private UserRepository $userRepository,
    ) {}

    /**
     * Administrators, session administrators and human resources managers export any session. A teacher only a
     * session that they coach, or one with a course that they teach.
     */
    public function canExportSession(GlobalReportingContext $context, Session $session): bool
    {
        if ($context->isAdministrator || $context->isSessionAdministrator || $context->isHumanResourcesManager) {
            return true;
        }
        if (!$context->canViewGlobalReports) {
            return false;
        }
        if ($session->hasCoach($context->currentUser)) {
            return true;
        }

        foreach ($this->getCourseIds($session) as $courseId) {
            if (CourseManager::isCourseTeacher($context->currentUserId(), $courseId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Teachers only export the learners of the session.
     */
    public function canExportLearner(GlobalReportingContext $context, Session $session, int $userId): bool
    {
        return $this->canExportSession($context, $session)
            && (
                $context->isAdministrator
                || $context->isSessionAdministrator
                || $context->isHumanResourcesManager
                || SessionManager::isUserSubscribedAsStudent((int) $session->getId(), $userId)
            );
    }

    /**
     * @return User[]
     */
    public function getLearners(Session $session): array
    {
        $ids = array_unique(array_map(
            'intval',
            array_column(SessionManager::get_users_by_session((int) $session->getId(), 0), 'user_id')
        ));

        return array_values(array_filter(array_map(fn (int $id): ?User => $this->userRepository->find($id), $ids)));
    }

    /**
     * @return array{seconds: int, visits: int, progress: float, first: string, last: string, courses: array<int, array{id: int, title: string, url: string, seconds: int, visits: int, first: string, last: string, progress: float, score: float}>, totals: array{seconds: int, progress: float, score: float}}
     */
    public function build(Session $session, User $learner): array
    {
        $userId = (int) $learner->getId();
        $sessionId = (int) $session->getId();
        $courseIds = $this->getCourseIds($session);
        $courseCount = max(1, \count($courseIds));

        $seconds = 0;
        $visits = 0;
        $progressSum = 0.0;
        $courses = [];
        foreach ($courseIds as $courseId) {
            $course = $this->courseRepository->find($courseId);
            if (null === $course) {
                continue;
            }

            $courseSeconds = max(0, (int) Tracking::get_time_spent_on_the_course($userId, $courseId, $sessionId));
            $progress = (float) Tracking::get_avg_student_progress($userId, $course, [], $session);
            $seconds += $courseSeconds;
            $courseVisits = Tracking::countCourseAccesses($userId, $courseId, $sessionId);
            $visits += $courseVisits;
            $progressSum += $progress;

            // Only the courses where the learner is subscribed are listed.
            if (!CourseManager::is_user_subscribed_in_course($userId, $course->getCode(), true, $sessionId)) {
                continue;
            }

            $score = Tracking::get_avg_student_score($userId, $course, [], $session, false, false, true);
            $first = Tracking::get_first_connection_date_on_the_course($userId, $courseId, $sessionId);
            // The converted date comes with the HTML of a reminder link.
            $last = Tracking::get_last_connection_date_on_the_course($userId, ['real_id' => $courseId], $sessionId, false);
            $courses[] = [
                'id' => $courseId,
                'title' => $course->getTitle(),
                'url' => (string) api_get_course_url($courseId, $sessionId),
                'seconds' => $courseSeconds,
                'visits' => $courseVisits,
                'first' => (string) ($first ?: ''),
                'last' => $last ? (string) api_convert_and_format_date($last, DATE_FORMAT_SHORT) : '',
                'progress' => $progress,
                'score' => is_numeric($score) ? (float) $score : 0.0,
            ];
        }

        return [
            'seconds' => $seconds,
            'visits' => $visits,
            'progress' => round($progressSum / $courseCount, 1),
            'first' => (string) (Tracking::get_first_connection_date($userId) ?: ''),
            'last' => (string) (Tracking::get_last_connection_date($userId) ?: ''),
            'courses' => $courses,
            // The averages count every course of the session.
            'totals' => [
                'seconds' => array_sum(array_column($courses, 'seconds')),
                'progress' => array_sum(array_column($courses, 'progress')) / $courseCount,
                'score' => array_sum(array_column($courses, 'score')) / $courseCount,
            ],
        ];
    }

    /**
     * @return int[]
     */
    private function getCourseIds(Session $session): array
    {
        return array_map('intval', array_values(array_column(
            Tracking::get_courses_list_from_session((int) $session->getId()),
            'c_id'
        )));
    }
}
