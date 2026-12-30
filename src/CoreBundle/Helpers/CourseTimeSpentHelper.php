<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\TrackECourseAccessRepository;
use Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * The time a user spent in a course, as the course reports count it (track_e_course_access),
 * including the part of the current access the tracking has not written yet. The time spent clock
 * and the minimum time required before a test both read it, so they always agree.
 */
final readonly class CourseTimeSpentHelper
{
    public function __construct(
        private CourseAccessActivityHelper $courseAccessActivityHelper,
        private TrackECourseAccessRepository $trackECourseAccessRepository,
        private SessionTimeLimit $sessionTimeLimit,
        private Connection $connection,
        private SettingsManager $settingsManager,
        private ExtraFieldValuesRepository $extraFieldValuesRepository,
    ) {}

    public function getTimeSpentSeconds(User $user, int $courseId, int $sessionId, ?SessionInterface $httpSession): int
    {
        $seconds = $this->getRecordedSeconds((int) $user->getId(), $courseId, $sessionId);
        $seconds += $this->getSecondsNotYetRecorded($user, $courseId, $sessionId, $httpSession);

        return max(0, $seconds);
    }

    /**
     * The time spent in a course, as the reports count it.
     *
     * @param int|int[] $userIds   the time of all of them is summed
     * @param int       $sessionId 0 for the course without session, -1 for the course and all its sessions
     */
    public function getRecordedSeconds(array|int $userIds, int $courseId, int $sessionId = 0): int
    {
        $userIds = array_filter(array_map('intval', (array) $userIds));
        if ([] === $userIds || 0 === $courseId) {
            return 0;
        }

        $isDetailed = $this->usesDetailedTracking($courseId, $sessionId);
        $sql = $isDetailed
            ? 'SELECT MIN(date_reg) AS first_date, MAX(date_reg) AS last_date FROM track_e_access_complete
               WHERE login_as = 0 AND current_id <> 0'
            : 'SELECT SUM('.$this->sessionTimeLimit->sql('login_course_date', 'logout_course_date').')
               FROM track_e_course_access WHERE logout_course_date > login_course_date';
        $sql .= ' AND c_id = :courseId AND user_id IN (:userIds)';
        $parameters = ['courseId' => $courseId, 'userIds' => $userIds];
        if (-1 !== $sessionId) {
            $sql .= ' AND session_id = :sessionId';
            $parameters['sessionId'] = $sessionId;
        }
        $types = ['userIds' => ArrayParameterType::INTEGER];
        if (!$isDetailed) {
            return (int) $this->connection->fetchOne($sql, $parameters, $types);
        }

        $seconds = 0;
        foreach ($this->connection->fetchAllAssociative($sql.' GROUP BY user_id, current_id', $parameters, $types) as $connection) {
            $seconds += (int) strtotime($connection['last_date'].' UTC') - (int) strtotime($connection['first_date'].' UTC');
        }

        return $seconds;
    }

    /**
     * Courses and sessions can count the time from each action of the learner, and not from his accesses to the course.
     */
    public function usesDetailedTracking(int $courseId, int $sessionId): bool
    {
        if ('true' !== $this->settingsManager->getSetting('lp.lp_minimum_time', true)) {
            return false;
        }

        return '1' === $this->extraFieldValuesRepository->getValueByVariableAndItem(
            'new_tracking_system',
            0 !== $sessionId ? $sessionId : $courseId,
            0 !== $sessionId ? ExtraField::SESSION_FIELD_TYPE : ExtraField::COURSE_FIELD_TYPE
        )?->getFieldValue();
    }

    /**
     * The tracking only writes the end of the current access every few minutes, so the stored
     * total lags behind. Add the part of the current access that is not written yet, capped like
     * the reporting caps each access.
     */
    private function getSecondsNotYetRecorded(User $user, int $courseId, int $sessionId, ?SessionInterface $httpSession): int
    {
        $access = $this->trackECourseAccessRepository->findExistingAccess(
            $user,
            $courseId,
            $sessionId,
            $this->courseAccessActivityHelper->getMaximumInactiveSeconds(),
        );
        if (null === $access) {
            return 0;
        }

        $maxSeconds = $this->sessionTimeLimit->getMaximumSeconds();
        $login = $access->getLoginCourseDate()->getTimestamp();
        $countableUntil = $this->courseAccessActivityHelper->getCountableUntil($httpSession, $courseId, $sessionId)->getTimestamp();

        $recorded = 0;
        $logout = $access->getLogoutCourseDate()?->getTimestamp();
        if (null !== $logout && $logout > $login) {
            $recorded = SessionTimeLimit::clampSeconds($logout - $login, $maxSeconds);
        }
        $current = SessionTimeLimit::clampSeconds($countableUntil - $login, $maxSeconds);

        return max(0, $current - $recorded);
    }
}
