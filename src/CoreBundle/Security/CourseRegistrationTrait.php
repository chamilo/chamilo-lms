<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\Common\Collections\Criteria;

/**
 * Tells a registered member of a course from a guest of an open course.
 */
trait CourseRegistrationTrait
{
    private function isRegisteredInCourse(User $user, Course $course, ?Session $session = null): bool
    {
        if ($session instanceof Session) {
            return $session->hasUserInCourse($user, $course)
                || $session->hasCourseCoachInCourse($user, $course)
                || $session->hasUserAsGeneralCoach($user);
        }

        if ($course->hasUserAsTeacher($user) || $course->hasSubscriptionByUser($user)) {
            return true;
        }

        // Base-course content is shared with the sessions of the course.
        $criteria = Criteria::create()->where(Criteria::expr()->eq('course', $course));
        if ($user->getSessionRelCourseRelUsers()->matching($criteria)->count() > 0) {
            return true;
        }

        foreach ($user->getSessionsAsGeneralCoach() as $coachSession) {
            if ($coachSession->hasCourse($course)) {
                return true;
            }
        }

        return false;
    }

    private function getGuestWriteMessage(): string
    {
        return 'Editing is limited to registered users. Please make sure you officially subscribe to this course first from the courses catalogue. You are currently using it as a guest.';
    }
}
