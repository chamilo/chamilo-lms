<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use CourseManager;
use DateTimeImmutable;
use DateTimeZone;
use MySpace;
use SessionManager;
use Tracking;
use UserManager;

/**
 * The connections of a learner to the platform and to their courses between two days, for the certificates of
 * achievement of the learner report (1.11 mySpace/access_details_session.php).
 */
final readonly class LearnerActivityReport
{
    public function __construct(
        private CourseRepository $courseRepository,
    ) {}

    /**
     * Administrators, session administrators and human resources managers open the report of any learner. Teachers
     * and coaches only the one of a learner they follow, and a course tutor the one of a learner of the course.
     */
    public function canView(GlobalReportingContext $context, int $userId, int $courseId = 0, int $sessionId = 0): bool
    {
        if ($context->isAdministrator || $context->isSessionAdministrator || $context->isHumanResourcesManager) {
            return true;
        }

        $viewerId = $context->currentUserId();
        if (UserManager::isTeacherOfStudent($viewerId, $userId) || Tracking::is_allowed_to_coach_student($viewerId, $userId)) {
            return true;
        }

        $course = $courseId > 0 ? $this->courseRepository->find($courseId) : null;

        return null !== $course
            && 1 === (int) CourseManager::get_tutor_in_course_status($viewerId, $courseId)
            && CourseManager::is_user_subscribed_in_course($userId, $course->getCode(), $sessionId > 0, $sessionId);
    }

    /**
     * From the first start to the last end of the sessions of the learner, or the current month.
     *
     * @return array{from: string, to: string}
     */
    public function getDefaultDates(int $userId): array
    {
        $sessions = SessionManager::getSessionsFollowedByUser(
            $userId,
            null,
            null,
            null,
            false,
            false,
            false,
            ['access_end_date', 'ASC']
        );
        $starts = array_filter(array_column($sessions, 'access_start_date'));
        $ends = array_filter(array_column($sessions, 'access_end_date'));
        if ([] === $starts || [] === $ends) {
            $today = new DateTimeImmutable('today', $this->getTimezone());

            return [
                'from' => $today->modify('first day of this month')->format('Y-m-d'),
                'to' => $today->modify('last day of this month')->format('Y-m-d'),
            ];
        }

        return [
            'from' => $this->toLocal((string) min($starts))->format('Y-m-d'),
            'to' => $this->toLocal((string) max($ends))->format('Y-m-d'),
        ];
    }

    /**
     * The first and last connection, the total time and every connection to each course.
     *
     * @return array{first: ?DateTimeImmutable, last: ?DateTimeImmutable, seconds: int, courses: array<int, array{title: string, first: DateTimeImmutable, last: DateTimeImmutable, seconds: int, connections: array<int, array{login: DateTimeImmutable, logout: DateTimeImmutable, seconds: int}>}>}
     */
    public function getSummary(int $userId, string $from, string $to): array
    {
        [$start, $end] = $this->getLimits($from, $to);

        return $this->summarize($this->getCourseConnections($userId, $start, $end), $start, $end);
    }

    /**
     * For each day with a connection to the platform: its first and last connection, and the connections to the
     * courses that start and end that day.
     *
     * @return array<int, array{date: string, login: DateTimeImmutable, logout: DateTimeImmutable, seconds: int, outsideSeconds: int, courseSeconds: int, courses: array<int, array<string, mixed>>}>
     */
    public function getDays(int $userId, string $from, string $to): array
    {
        [$start, $end] = $this->getLimits($from, $to);
        $days = $this->splitByDay(Tracking::get_time_spent_on_the_platform(
            $userId,
            'wide',
            $this->toUtc($start),
            $this->toUtc($end),
            true
        ));
        ksort($days);

        $courses = $this->getCourseConnections($userId, $start, $end);
        $result = [];
        foreach ($days as $date => $day) {
            if ($date < $from || $date > $to) {
                continue;
            }

            [$dayStart, $dayEnd] = $this->getLimits($date, $date);
            $summary = $this->summarize($courses, $dayStart, $dayEnd);
            $seconds = max(0, $day['logout']->getTimestamp() - $day['login']->getTimestamp());
            $result[] = [
                'date' => $date,
                'login' => $day['login'],
                'logout' => $day['logout'],
                'seconds' => $seconds,
                'outsideSeconds' => max(0, $seconds - $summary['seconds']),
                'courseSeconds' => $summary['seconds'],
                'courses' => $summary['courses'],
            ];
        }

        return $result;
    }

    /**
     * A connection that goes past midnight belongs to each of its days: until 23:59:59, then from 00:00:00.
     *
     * @param array<int, array<string, mixed>> $logins
     *
     * @return array<string, array{login: DateTimeImmutable, logout: DateTimeImmutable}>
     */
    private function splitByDay(array $logins): array
    {
        $days = [];
        foreach ($logins as $row) {
            if (empty($row['login_date'])) {
                continue;
            }
            $login = $this->toLocal((string) $row['login_date']);
            $logout = empty($row['logout_date']) ? $login : max($login, $this->toLocal((string) $row['logout_date']));

            for ($start = $login; $start <= $logout; $start = $start->modify('tomorrow')) {
                $date = $start->format('Y-m-d');
                $dayLogout = min($logout, $start->setTime(23, 59, 59));
                $days[$date] = [
                    'login' => isset($days[$date]) ? min($days[$date]['login'], $start) : $start,
                    'logout' => isset($days[$date]) ? max($days[$date]['logout'], $dayLogout) : $dayLogout,
                ];
            }
        }

        return $days;
    }

    /**
     * The courses of the sessions of the learner, then the courses taken without a session.
     *
     * @return array<string, array{title: string, connections: array<int, array{login: DateTimeImmutable, logout: DateTimeImmutable, seconds: int}>}>
     */
    private function getCourseConnections(int $userId, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $courses = [];
        foreach (UserManager::get_sessions_by_category($userId, false) as $category) {
            foreach ($category['sessions'] ?? [] as $session) {
                foreach ($session['courses'] ?? [] as $row) {
                    $courseId = (int) $row['real_id'];
                    $sessionId = (int) $session['session_id'];
                    $title = $this->courseRepository->find($courseId)?->getTitle();
                    if (null !== $title) {
                        $courses[$sessionId.'-'.$courseId] = [$courseId, $sessionId, $title.' ('.$session['session_name'].')'];
                    }
                }
            }
        }
        foreach (CourseManager::get_courses_list_by_user_id($userId, false, true) as $row) {
            $courseId = (int) ($row['real_id'] ?? 0);
            $title = $courseId > 0 ? $this->courseRepository->find($courseId)?->getTitle() : null;
            if (null !== $title) {
                $courses['0-'.$courseId] = [$courseId, 0, $title];
            }
        }

        $result = [];
        foreach ($courses as $key => [$courseId, $sessionId, $title]) {
            $connections = [];
            // The query ends at midnight UTC of the day after the given date: summarize() applies the exact limits.
            foreach (MySpace::get_connections_to_course_by_date(
                $userId,
                ['real_id' => $courseId],
                $sessionId,
                $this->toUtc($start),
                $this->toUtc($end)
            ) as $connection) {
                $connections[] = [
                    'login' => $this->toLocal((string) $connection['login']),
                    'logout' => $this->toLocal((string) $connection['logout']),
                    'seconds' => (int) $connection['duration'],
                ];
            }
            $result[$key] = ['title' => $title, 'connections' => $connections];
        }

        return $result;
    }

    /**
     * @param array<string, array{title: string, connections: array<int, array{login: DateTimeImmutable, logout: DateTimeImmutable, seconds: int}>}> $courses
     *
     * @return array{first: ?DateTimeImmutable, last: ?DateTimeImmutable, seconds: int, courses: array<int, array{title: string, first: DateTimeImmutable, last: DateTimeImmutable, seconds: int, connections: array<int, array{login: DateTimeImmutable, logout: DateTimeImmutable, seconds: int}>}>}
     */
    private function summarize(array $courses, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $summary = ['first' => null, 'last' => null, 'seconds' => 0, 'courses' => []];
        foreach ($courses as $course) {
            $connections = array_values(array_filter(
                $course['connections'],
                static fn (array $connection): bool => $connection['login'] >= $start && $connection['logout'] <= $end,
            ));
            if ([] === $connections) {
                continue;
            }

            $first = min(array_column($connections, 'login'));
            $last = max(array_column($connections, 'logout'));
            $seconds = array_sum(array_column($connections, 'seconds'));
            $summary['first'] = null === $summary['first'] ? $first : min($summary['first'], $first);
            $summary['last'] = null === $summary['last'] ? $last : max($summary['last'], $last);
            $summary['seconds'] += $seconds;
            $summary['courses'][] = [
                'title' => $course['title'],
                'first' => $first,
                'last' => $last,
                'seconds' => $seconds,
                'connections' => $connections,
            ];
        }

        return $summary;
    }

    /**
     * The first and the last second of the days, in the time zone of the current user.
     *
     * @return array{DateTimeImmutable, DateTimeImmutable}
     */
    private function getLimits(string $from, string $to): array
    {
        $timezone = $this->getTimezone();

        return [
            new DateTimeImmutable($from.' 00:00:00', $timezone),
            new DateTimeImmutable($to.' 23:59:59', $timezone),
        ];
    }

    private function toLocal(string $utcDate): DateTimeImmutable
    {
        return (new DateTimeImmutable($utcDate, new DateTimeZone('UTC')))->setTimezone($this->getTimezone());
    }

    private function toUtc(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function getTimezone(): DateTimeZone
    {
        return new DateTimeZone(api_get_timezone());
    }
}
