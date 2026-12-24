<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Whether a user is subscribed to a course. Being its HR manager is not a subscription.
 */
final class CourseMembershipHelper
{
    private const int RELATION_TYPE_HRM = 1;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SettingsManager $settingsManager,
    ) {}

    /**
     * With a session, its users in this course and its general tutor are subscribed too.
     *
     * When catalog.course_subscription_in_user_s_session is on, only the sessions the user follows as a student
     * count, whatever $sessionId is.
     */
    public function isSubscribed(int $userId, Course $course, int $sessionId = 0): bool
    {
        if ($this->onlySessionsCount()) {
            foreach ($this->entityManager->find(User::class, $userId)?->getSessionsAsStudent() ?? [] as $session) {
                if ($session->hasCourse($course)) {
                    return true;
                }
            }

            return false;
        }

        if ($this->countCourses($userId, $course) > 0) {
            return true;
        }

        if ($sessionId <= 0) {
            return false;
        }

        return $this->entityManager->getRepository(SessionRelCourseRelUser::class)->count(['user' => $userId, 'session' => $sessionId, 'course' => $course]) > 0
            || $this->entityManager->getRepository(SessionRelUser::class)->count(['user' => $userId, 'session' => $sessionId, 'relationType' => Session::GENERAL_COACH]) > 0;
    }

    /**
     * Whether the user is subscribed to some course, outside the sessions.
     */
    public function isSubscribedToAnyCourse(int $userId): bool
    {
        return !$this->onlySessionsCount() && $this->countCourses($userId) > 0;
    }

    private function countCourses(int $userId, ?Course $course = null): int
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(cru.id)')
            ->from(CourseRelUser::class, 'cru')
            ->where('cru.user = :user')
            ->andWhere('cru.relationType <> :relationType')
            ->setParameter('user', $userId)
            ->setParameter('relationType', self::RELATION_TYPE_HRM)
        ;
        if (null !== $course) {
            $qb->andWhere('cru.course = :course')->setParameter('course', $course->getId());
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    private function onlySessionsCount(): bool
    {
        return 'true' === $this->settingsManager->getSetting('catalog.course_subscription_in_user_s_session', true);
    }
}
