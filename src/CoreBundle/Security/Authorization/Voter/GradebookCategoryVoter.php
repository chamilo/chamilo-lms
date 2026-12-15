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
 * @extends Voter<'VIEW', GradebookCategory>
 */
class GradebookCategoryVoter extends Voter
{
    public const VIEW = 'VIEW';

    public function __construct(
        private readonly Security $security,
    ) {}

    protected function supports(string $attribute, $subject): bool
    {
        return self::VIEW === $attribute && $subject instanceof GradebookCategory;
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
        $course = $category->getCourse();

        if ($course->hasUserAsTeacher($user)) {
            return true;
        }

        $session = $category->getSession();

        // Only the coaches read the gradebook of a Closed course.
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
