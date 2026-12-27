<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\CourseCatalogueHelper;
use Chamilo\CoreBundle\Security\SessionAdminCourseScope;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<'CREATE'|'VIEW', CourseRelUser>
 */
class CourseRelUserVoter extends Voter
{
    public const string CREATE = 'CREATE';
    public const string VIEW = 'VIEW';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly CourseCatalogueHelper $courseCatalogueHelper,
        private readonly SessionAdminCourseScope $sessionAdminScope,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlScopeHelper $accessUrlScopeHelper,
    ) {}

    protected function supports(string $attribute, $subject): bool
    {
        return \in_array($attribute, [self::CREATE, self::VIEW], true) && $subject instanceof CourseRelUser;
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (!$user instanceof User) {
            return false;
        }

        return match ($attribute) {
            self::CREATE => $this->canCreate($token, $subject, $user),
            self::VIEW => $this->canView($token, $subject, $user),
        };
    }

    private function canCreate(TokenInterface $token, CourseRelUser $subject, User $user): bool
    {
        // Admins may subscribe any user to any course.
        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        // Teachers may subscribe any user, but only to a course where they themselves teach.
        if ($this->accessDecisionManager->decide($token, ['ROLE_TEACHER']) && $subject->getCourse()->hasUserAsTeacher($user)) {
            return true;
        }

        // Any other user may only subscribe themselves, only to a course listed in the public catalogue,
        // only when the teacher has not disabled self-subscription, and only when no registration code is
        // required (this endpoint has no field to submit one).
        $course = $subject->getCourse();

        return $subject->getUser() === $user
            && $course->getSubscribe()
            && $course->getAllowSelfSignup()
            && !$course->getRegistrationCode()
            && $this->courseCatalogueHelper->isCourseInPublicCatalogue($course);
    }

    private function canView(TokenInterface $token, CourseRelUser $subject, User $user): bool
    {
        // Same scope as the collection: the user's own subscriptions, and the ones of the courses of the current access
        // URL that they are subscribed to and can enter.
        if ($subject->getUser() === $user) {
            return true;
        }

        $course = $subject->getCourse();
        if (!$this->isInAccessUrlScope($course, $token, $user)) {
            return false;
        }

        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        $isMember = Course::CLOSED === $course->getVisibility()
            ? $course->hasUserAsTeacher($user)
            : $course->hasSubscriptionByUser($user);
        if ($isMember && $this->accessDecisionManager->decide($token, [CourseVoter::VIEW], $course)) {
            return true;
        }

        // Session admins keep the subscriptions of the courses of the sessions they manage.
        return $this->sessionAdminScope->canManageCourse($user, $course);
    }

    /**
     * With several access URLs, a global admin reads the courses of the URLs that they manage. Any other user,
     * including an admin, reads only the ones of the current URL.
     */
    private function isInAccessUrlScope(Course $course, TokenInterface $token, User $user): bool
    {
        if (!$this->accessUrlHelper->isMultiple()) {
            return true;
        }

        if ($this->accessDecisionManager->decide($token, ['ROLE_GLOBAL_ADMIN'])) {
            return $this->accessUrlScopeHelper->isCourseManaged($user, (int) $course->getId());
        }

        return $this->belongsToCurrentAccessUrl($course);
    }

    private function belongsToCurrentAccessUrl(Course $course): bool
    {
        $currentUrlId = $this->accessUrlHelper->getCurrent()?->getId();
        foreach ($course->getUrls() as $relation) {
            if (null !== $currentUrlId && $relation->getUrl()?->getId() === $currentUrlId) {
                return true;
            }
        }

        return false;
    }
}
