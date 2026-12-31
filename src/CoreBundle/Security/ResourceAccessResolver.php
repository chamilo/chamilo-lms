<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\SessionVisibilityHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGroup;
use Doctrine\Common\Collections\Criteria;

use const FILTER_VALIDATE_BOOLEAN;

/**
 * Answers who takes part in the courses a resource node is linked to, from the node's own links.
 *
 * Unlike the ROLE_CURRENT_COURSE_* roles, it does not depend on the course context of the request,
 * so it also serves requests that carry no cid (e.g. the files of a SCORM package).
 */
final class ResourceAccessResolver
{
    public function __construct(
        private readonly SettingsManager $settingsManager,
        private readonly CourseStudentAccessChecker $studentAccessChecker,
        private readonly SessionVisibilityHelper $sessionVisibility,
    ) {}

    /**
     * A course open to the world opens its published base-course content for reading only. A draft
     * or pending link, or one scoped to a session, group or single user, stays private.
     */
    public function isOpenToVisitors(ResourceLink $link): bool
    {
        $course = $link->getCourse();

        return $course instanceof Course
            && $course->isPublic()
            && ResourceLink::VISIBILITY_PUBLISHED === $link->getVisibility()
            && !$link->getSession() instanceof Session
            && !$link->getGroup() instanceof CGroup
            && null === $link->getUser();
    }

    /**
     * VISIBILITY_PUBLISHED means published inside its own course, never portal-wide: the course's
     * own visibility answers that. A course link therefore needs an open course or a real
     * subscription to it.
     */
    public function mayReadPublishedLink(ResourceLink $link, ?User $user): bool
    {
        $linkCourse = $link->getCourse();
        if (!$linkCourse instanceof Course) {
            return true;
        }

        // A hidden course is not visible to anyone except admins, who are granted earlier.
        if ($linkCourse->isHidden()) {
            return $user instanceof User && $this->mayReadThroughOtherCourse($link, $user);
        }

        if ($linkCourse->isPublic()) {
            return true;
        }

        // A Closed course is only read by its teachers and coaches, unless the resource is also
        // published in another course that is not closed and that the user can read.
        if (Course::CLOSED === $linkCourse->getVisibility()) {
            return $user instanceof User
                && ($this->belongsToLink($link, $user) || $this->mayReadThroughOtherCourse($link, $user));
        }

        // An OPEN_PLATFORM course opens its contents to every registered user, unless the
        // administrator requires a subscription first. CourseVoter reads the same pair.
        if ($user instanceof User
            && Course::OPEN_PLATFORM === $linkCourse->getVisibility()
            && !filter_var(
                $this->settingsManager->getSetting('course.block_registered_users_access_to_open_course_contents', true),
                FILTER_VALIDATE_BOOLEAN,
            )
        ) {
            return true;
        }

        // The subscription must be to this link's course or session: a member of another course
        // the resource is shared with does not read it through this link.
        return $user instanceof User && $this->belongsToLink($link, $user);
    }

    /**
     * Whether the user takes part in one of the courses the resource is linked to,
     * as a real subscription rather than as a visitor of an open course.
     */
    public function belongsToResourceCourse(ResourceNode $resourceNode, User $user): bool
    {
        foreach ($resourceNode->getResourceLinks() as $link) {
            if ($this->belongsToLink($link, $user)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user takes part in the course, or the session of the course, this one link
     * points to, or is the user the link was sent to.
     */
    public function belongsToLink(ResourceLink $link, User $user): bool
    {
        // A hidden course is closed to everyone but the admins, who are granted earlier.
        $linkCourse = $link->getCourse();
        if ($linkCourse instanceof Course && $linkCourse->isHidden()) {
            return false;
        }

        // Corrections and feedback are linked to the student they were sent to.
        $linkUser = $link->getUser();
        if ($linkUser instanceof User && $linkUser->getId() === $user->getId()) {
            return true;
        }

        if (!$linkCourse instanceof Course) {
            return false;
        }

        // Only the teachers and coaches take part in a Closed course.
        if (Course::CLOSED === $linkCourse->getVisibility()) {
            return $this->isTeacherOrCoachOfLink($link, $linkCourse, $user);
        }

        $linkSession = $link->getSession();
        if ($linkSession instanceof Session) {
            return $linkSession->hasUserAsGeneralCoach($user)
                || $linkSession->hasCourseCoachInCourse($user, $linkCourse)
                || $linkSession->hasUserInCourse($user, $linkCourse, Session::STUDENT)
                || ($linkSession->hasUserAsHrManager($user) && $linkSession->hasCourse($linkCourse));
        }

        return $linkCourse->hasUserAsTeacher($user)
            || $linkCourse->hasSubscriptionByUser($user)
            || $this->isSubscribedToCourseThroughSession($user, $linkCourse);
    }

    /**
     * The teaching half of belongsToResourceCourse(): the course the resource belongs to, not the
     * one the request carries, and without the student terms that method also accepts.
     */
    public function teachesResourceCourse(ResourceNode $resourceNode, User $user): bool
    {
        foreach ($resourceNode->getResourceLinks() as $link) {
            $linkCourse = $link->getCourse();
            if (!$linkCourse instanceof Course || $linkCourse->isHidden()) {
                continue;
            }

            $linkSession = $link->getSession();
            if ($linkSession instanceof Session) {
                if ($linkSession->hasUserAsGeneralCoach($user)
                    || $linkSession->hasCourseCoachInCourse($user, $linkCourse)
                ) {
                    return true;
                }

                continue;
            }

            if ($linkCourse->hasUserAsTeacher($user)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Base-course content is shared with every session of the course, so a user enrolled in the
     * course only through a session (student or course coach, or general coach or HR manager of a
     * session holding it) takes part in it too — the same terms CourseAccessResolver grants the session
     * context roles on.
     */
    private function isSubscribedToCourseThroughSession(User $user, Course $course): bool
    {
        $criteria = Criteria::create()->where(Criteria::expr()->eq('course', $course));
        if ($user->getSessionRelCourseRelUsers()->matching($criteria)->count() > 0) {
            return true;
        }

        $sessions = $user->getSessionsAsGeneralCoach();
        if ($user->isHRM()) {
            $sessions = [...$sessions, ...$user->getSessions(Session::HRM)];
        }

        foreach ($sessions as $session) {
            if ($session->hasCourse($course)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The coaches of the sessions of the course read its base content too, as every session shares it,
     * while their session is open to them.
     */
    private function isTeacherOrCoachOfLink(ResourceLink $link, Course $course, User $user): bool
    {
        $session = $link->getSession();
        if ($session instanceof Session) {
            return $session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course);
        }

        if ($course->hasUserAsTeacher($user)) {
            return true;
        }

        $criteria = Criteria::create()
            ->where(Criteria::expr()->eq('course', $course))
            ->andWhere(Criteria::expr()->eq('status', Session::COURSE_COACH))
        ;

        foreach ($user->getSessionRelCourseRelUsers()->matching($criteria) as $subscription) {
            if ($this->isSessionOpenTo($subscription->getSession(), $user)) {
                return true;
            }
        }

        foreach ($user->getSessionsAsGeneralCoach() as $coachedSession) {
            if ($coachedSession->hasCourse($course) && $this->isSessionOpenTo($coachedSession, $user)) {
                return true;
            }
        }

        return false;
    }

    private function isSessionOpenTo(Session $session, User $user): bool
    {
        return !\in_array(
            $this->sessionVisibility->getSessionVisibility($session, $user),
            [Session::INVISIBLE, Session::LIST_ONLY],
            true
        );
    }

    /**
     * A resource of a hidden or Closed course stays readable through another course that also shares it with
     * all its members. A link to a group, a class or a user is read in its own context only, a link to a
     * session needs a subscription to it, a Closed course is only open to its teachers and coaches, and a
     * suspended learner reads nothing through that course.
     */
    private function mayReadThroughOtherCourse(ResourceLink $link, User $user): bool
    {
        foreach ($link->getResourceNode()->getResourceLinks() as $other) {
            $otherCourse = $other->getCourse();
            if ($other === $link
                || !$otherCourse instanceof Course
                || $otherCourse->isHidden()
                || ResourceLink::VISIBILITY_PUBLISHED !== $other->getVisibility()
                || null !== $other->getGroup()
                || null !== $other->getUserGroup()
                || null !== $other->getUser()
                || $this->studentAccessChecker->isDisabled($user, $otherCourse, $other->getSession())
            ) {
                continue;
            }

            // belongsToLink() does not come back here, so two Closed courses do not call each other.
            $mayRead = $other->getSession() instanceof Session || Course::CLOSED === $otherCourse->getVisibility()
                ? $this->belongsToLink($other, $user)
                : $this->mayReadPublishedLink($other, $user);
            if ($mayRead) {
                return true;
            }
        }

        return false;
    }
}
