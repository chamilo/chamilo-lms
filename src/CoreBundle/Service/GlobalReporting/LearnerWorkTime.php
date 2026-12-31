<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use CourseManager;
use Event;
use learnpath;
use SessionManager;

/**
 * The time that an assignment is worth (the extra field of work.considered_working_time), which who manages the course
 * adds to the time of a learner in the course, or removes from it, with workflows.allow_working_time_edition.
 */
final readonly class LearnerWorkTime
{
    public function __construct(
        private SettingsManager $settingsManager,
        private ExtraFieldValuesRepository $extraFieldValuesRepository,
    ) {}

    public function canEdit(GlobalReportingContext $context, int $userId, int $courseId, int $sessionId): bool
    {
        if ('true' !== $this->settingsManager->getSetting('workflows.allow_working_time_edition', true)) {
            return false;
        }
        if ($context->isAdministrator) {
            return true;
        }

        // Without a session, only a direct subscription counts: a learner of one of its sessions is another case.
        $isLearner = $sessionId > 0
            ? learnpath::userIsLearnerOfCourse($userId, $courseId, $sessionId)
            : CourseManager::is_user_subscribed_in_course($userId, (string) (api_get_course_info_by_id($courseId)['code'] ?? ''), false, 0);
        $viewerId = $context->currentUserId();
        if ($viewerId === $userId || !$isLearner) {
            return false;
        }

        return CourseManager::isCourseTeacher($viewerId, $courseId)
            || 1 === (int) CourseManager::get_tutor_in_course_status($viewerId, $courseId)
            || api_is_hrm_of_course($courseId, $sessionId)
            || (
                $sessionId > 0
                && (
                    learnpath::isCoachOfLearnerInCourse($viewerId, $userId, $courseId, $sessionId)
                    || SessionManager::canManageSessionId($sessionId)
                )
            );
    }

    /**
     * The time of the assignment, as "hh:mm:ss" or a number of hours, or empty.
     */
    public function getWorkTime(int $assignmentId): string
    {
        $variable = (string) $this->settingsManager->getSetting('work.considered_working_time', true);
        if ('' === $variable) {
            return '';
        }

        $value = $this->extraFieldValuesRepository->getValueByVariableAndItem($variable, $assignmentId, ExtraField::WORK_FIELD_TYPE);

        $workTime = trim((string) $value?->getFieldValue());
        if ('0' === $workTime) {
            return '';
        }
        // The durations are stored in seconds.
        if (ctype_digit($workTime) && ExtraField::FIELD_TYPE_DURATION === $value?->getField()->getValueType()) {
            $seconds = (int) $workTime;

            return \sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
        }

        return $workTime;
    }

    /**
     * @return bool False when there is no time to add, or when it was not added before removing it
     */
    public function change(bool $add, int $assignmentId, int $userId, int $courseId, int $sessionId): bool
    {
        $workTime = $this->getWorkTime($assignmentId);
        if ('' === $workTime) {
            return false;
        }
        // A number without minutes is a number of hours.
        if (ctype_digit($workTime)) {
            $workTime .= ':00:00';
        }

        return $add
            ? Event::eventAddVirtualCourseTime($courseId, $userId, $sessionId, $workTime, $assignmentId)
            : Event::eventRemoveVirtualCourseTime($courseId, $userId, $sessionId, $workTime, $assignmentId);
    }
}
