<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\Authorization\Voter;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Grants read access to a gradebook category based on the course and session
 * the category itself belongs to, not on the ones carried by the request.
 * Keep in sync with GradebookCategoryExtension.
 *
 * @extends Voter<'VIEW'|'EDIT'|'DELETE', GradebookCategory>
 */
class GradebookCategoryVoter extends Voter
{
    public const VIEW = 'VIEW';
    public const EDIT = 'EDIT';
    public const DELETE = 'DELETE';

    public function __construct(
        private readonly Security $security,
    ) {}

    protected function supports(string $attribute, $subject): bool
    {
        return $subject instanceof GradebookCategory
            && \in_array($attribute, [self::VIEW, self::EDIT, self::DELETE], true);
    }

    protected function voteOnAttribute(string $attribute, $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();

        if (!$user instanceof User) {
            return false;
        }

        if ($this->security->isGranted('ROLE_ADMIN')) {
            return true;
        }

        /** @var GradebookCategory $category */
        $category = $subject;

        // Only the admins, granted above, change a locked category or what it contains.
        if (self::VIEW !== $attribute && 1 === (int) $category->getLocked()) {
            return false;
        }

        $course = $category->getCourse();

        // Only the admins, granted above, enter a hidden course.
        if ($course->isHidden()) {
            return false;
        }

        if ($course->hasUserAsTeacher($user)) {
            return true;
        }

        $session = $category->getSession();

        // Coach of the session the category belongs to.
        if (self::VIEW !== $attribute) {
            return null !== $session
                && ($session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course));
        }

        // As in CourseAccessResolver, only the teachers and the coaches enter a Closed course.
        if (Course::CLOSED === $course->getVisibility()) {
            return null !== $session
                && ($session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course));
        }

        if (null === $session) {
            return $course->hasSubscriptionByUser($user);
        }

        return $session->hasUserInCourse($user, $course) || $session->hasUserAsGeneralCoach($user);
    }
}
