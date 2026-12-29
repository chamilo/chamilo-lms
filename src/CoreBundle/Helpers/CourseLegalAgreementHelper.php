<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Server side of the CourseLegal plugin: whether a learner still has to accept the legal agreement of a course before
 * using it. Same rule as public/plugin/CourseLegal/check.php.
 */
final readonly class CourseLegalAgreementHelper
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PluginHelper $pluginHelper,
    ) {}

    /**
     * The page where the agreement is accepted, or null when nothing is pending.
     */
    public function getPendingAgreementUrl(User $user, Course $course, int $sessionId): ?string
    {
        if (1 !== $course->getActivateLegal()
            || User::ANONYMOUS === $user->getStatus()
            || $user->isAdmin()
            || $user->hasRole('ROLE_SESSION_MANAGER')
            || $course->hasUserAsTeacher($user)
            || !$this->pluginHelper->isPluginEnabled('CourseLegal')
        ) {
            return null;
        }

        if ($sessionId > 0) {
            $session = $this->entityManager->find(Session::class, $sessionId);
            if ($session instanceof Session
                && ($session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course))
            ) {
                return null;
            }
        }

        $connection = $this->entityManager->getConnection();
        $parameters = [(int) $course->getId(), $sessionId];
        $content = $connection->fetchOne(
            'SELECT content FROM session_rel_course_legal WHERE c_id = ? AND session_id = ?',
            $parameters
        );

        if ('' === trim((string) $content)) {
            return null;
        }

        $parameters[] = (int) $user->getId();
        $agreement = $connection->fetchOne(
            'SELECT web_agreement FROM session_rel_course_rel_user_legal WHERE c_id = ? AND session_id = ? AND user_id = ?',
            $parameters
        );

        if (1 === (int) $agreement) {
            return null;
        }

        return '/main/course_info/legal.php?'.http_build_query([
            'course_code' => $course->getCode(),
            'session_id' => $sessionId,
        ]);
    }
}
