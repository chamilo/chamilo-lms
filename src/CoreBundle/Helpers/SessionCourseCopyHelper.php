<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Rules of the copy of a session course into the same course in another session, which
 * session.allow_session_course_copy_for_teachers offers to session coaches.
 *
 * A destination session must contain the course and the user must coach it there, as a
 * general coach of the session or as a coach of that course: the same two terms that grant
 * ROLE_CURRENT_COURSE_SESSION_TEACHER inside a session.
 */
readonly class SessionCourseCopyHelper
{
    public function __construct(
        private SettingsManager $settingsManager,
        private Security $security,
        private IsAllowedToEditHelper $isAllowedToEditHelper,
        private EntityManagerInterface $entityManager,
    ) {}

    public function isEnabled(): bool
    {
        return 'true' === $this->settingsManager->getSetting('session.allow_session_course_copy_for_teachers', true);
    }

    /**
     * Whether the current user may copy the current course of this session to other sessions.
     */
    public function canCopyFrom(Course $course, ?Session $session): bool
    {
        return $session instanceof Session
            && $this->isEnabled()
            && $session->hasCourse($course)
            && $this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER')
            && $this->isAllowedToEditHelper->check(course: $course, session: $session);
    }

    /**
     * @return list<Session>
     */
    public function getDestinationSessions(User $user, Course $course, Session $origin, AccessUrl $url): array
    {
        $qb = $this->entityManager->createQueryBuilder();

        $generalCoach = $this->entityManager->createQueryBuilder()
            ->select('sru.id')
            ->from(SessionRelUser::class, 'sru')
            ->where('sru.session = s')
            ->andWhere('sru.user = :user')
            ->andWhere('sru.relationType = :generalCoach')
        ;

        $courseCoach = $this->entityManager->createQueryBuilder()
            ->select('srcru.id')
            ->from(SessionRelCourseRelUser::class, 'srcru')
            ->where('srcru.session = s')
            ->andWhere('srcru.course = :course')
            ->andWhere('srcru.user = :user')
            ->andWhere('srcru.status = :courseCoach')
        ;

        return $qb
            ->select('s')
            ->from(Session::class, 's')
            ->innerJoin('s.courses', 'src')
            ->innerJoin('s.urls', 'asu')
            ->where('src.course = :course')
            ->andWhere('asu.url = :url')
            ->andWhere('s.id <> :origin')
            ->andWhere($qb->expr()->orX(
                $qb->expr()->exists($generalCoach->getDQL()),
                $qb->expr()->exists($courseCoach->getDQL()),
            ))
            ->setParameter('course', (int) $course->getId())
            ->setParameter('url', (int) $url->getId())
            ->setParameter('origin', (int) $origin->getId())
            ->setParameter('user', (int) $user->getId())
            ->setParameter('generalCoach', Session::GENERAL_COACH)
            ->setParameter('courseCoach', Session::COURSE_COACH)
            ->orderBy('s.title', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    public function isValidDestination(User $user, Course $course, Session $origin, Session $destination, AccessUrl $url): bool
    {
        foreach ($this->getDestinationSessions($user, $course, $origin, $url) as $session) {
            if ($session->getId() === $destination->getId()) {
                return true;
            }
        }

        return false;
    }
}
