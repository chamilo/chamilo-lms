<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Security\SessionAdminCourseScope;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<'VIEW', CourseRelUser>
 */
class CourseRelUserVoter extends Voter
{
    public const VIEW = 'VIEW';

    public function __construct(
        private readonly Security $security,
        private readonly SessionAdminCourseScope $sessionAdminScope,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    protected function supports(string $attribute, $subject): bool
    {
        return self::VIEW === $attribute && $subject instanceof CourseRelUser;
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();

        if (!$user instanceof User) {
            return false;
        }

        // Same scope as the collection: the user's own subscriptions, and the ones of the courses of the current access
        // URL that they are subscribed to and can enter.
        if ($subject->getUser() === $user || $this->security->isGranted('ROLE_ADMIN')) {
            return true;
        }

        $course = $subject->getCourse();
        if ($this->accessUrlHelper->isMultiple() && !$this->belongsToCurrentAccessUrl($course)) {
            return false;
        }

        $isMember = Course::CLOSED === $course->getVisibility()
            ? $course->hasUserAsTeacher($user)
            : $course->hasSubscriptionByUser($user);
        if ($isMember && $this->security->isGranted(CourseVoter::VIEW, $course)) {
            return true;
        }

        // Session admins keep the subscriptions of the courses of the sessions they manage.
        return $this->sessionAdminScope->canManageCourse($user, $course);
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
