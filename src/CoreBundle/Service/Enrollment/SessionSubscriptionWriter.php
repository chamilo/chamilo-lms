<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Enrollment;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\CourseUserSubscriptionCheckEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRelCourseRelUserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\CourseSettingPolicyManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Forum\ForumNotificationHelperTrait;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Repository\CForumRepository;
use Database;
use DateTimeInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Subscribes users and courses to the sessions, and unsubscribes them.
 *
 * It does not check who asks for it, nor the number of users allowed in a course: that is up to the caller.
 *
 * The counters and most of the relations are written with queries, so an entity of the session loaded before a call
 * can be outdated after it.
 */
final class SessionSubscriptionWriter
{
    use ForumNotificationHelperTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SessionRepository $sessionRepository,
        private readonly SessionRelCourseRelUserRepository $courseUserRepository,
        private readonly CourseRepository $courseRepository,
        private readonly UserRepository $userRepository,
        private readonly CForumRepository $forumRepository,
        private readonly SessionSubscriptionNotifier $notifier,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly EventDispatcherInterface $eventDispatcher,
        // Read by ForumNotificationHelperTrait.
        private readonly CourseSettingPolicyManager $courseSettingPolicyManager,
    ) {}

    /**
     * Subscribes the students to the session and, unless told otherwise, to all of its courses.
     *
     * @param array<int> $userIds
     * @param int|null   $visibility Session::READ_ONLY, VISIBLE or INVISIBLE; null for the one of the session
     * @param bool       $replace    true to unsubscribe the students that are not in the list
     */
    public function subscribeStudents(
        int $sessionId,
        array $userIds,
        ?int $visibility = null,
        bool $replace = false,
        bool $inAllCourses = true
    ): bool {
        $session = $this->sessionRepository->find($sessionId);
        if (null === $session) {
            return false;
        }

        $userIds = $this->cleanIds($userIds);
        if (empty($visibility)) {
            $visibility = $session->getVisibility() ?: Session::READ_ONLY;
        } elseif (!\in_array($visibility, [Session::READ_ONLY, Session::VISIBLE, Session::INVISIBLE], true)) {
            $visibility = Session::READ_ONLY;
        }
        $courseIds = $this->getCourseIds($sessionId);

        $this->notifier->notifyStudents($session, $userIds);
        $this->notifier->notifyBosses($session, $userIds);

        if ($inAllCourses) {
            foreach ($courseIds as $courseId) {
                $existingIds = $this->courseUserRepository->getUserIds($sessionId, $courseId, Session::STUDENT);
                if ($replace) {
                    foreach (array_diff($existingIds, $userIds) as $userId) {
                        $this->unsubscribeUserFromCourse($userId, $courseId, $sessionId);
                    }
                }
                $this->addStudentsToCourse(array_diff($userIds, $existingIds), $courseId, $sessionId, $visibility);
            }
        }

        if ($replace) {
            $this->removeOtherStudents($sessionId, $userIds);
        }

        foreach ($userIds as $userId) {
            if (!$this->sessionRepository->isStudentInSession($sessionId, $userId)) {
                $hasDuration = $session->getDuration() > 0;
                $this->addUserToSession(
                    $sessionId,
                    $userId,
                    Session::STUDENT,
                    $hasDuration ? [] : [
                        'access_start_date' => $this->formatDate($session->getAccessStartDate()),
                        'access_end_date' => $this->formatDate($session->getAccessEndDate()),
                    ]
                );
                Event::addEvent(LOG_SESSION_ADD_USER, LOG_USER_ID, $userId, null, null, null, $sessionId);
            }
        }

        $this->entityManager->getConnection()->createQueryBuilder()
            ->update('session')
            ->set('nbr_users', '(SELECT COUNT(user_id) FROM session_rel_user WHERE session_id = :session)')
            ->where('id = :session')
            ->setParameter('session', $sessionId)
            ->executeStatement()
        ;

        return true;
    }

    /**
     * Subscribes the students to one course of the session and, when they are not in it yet, to the session.
     *
     * @param array<int> $userIds
     * @param bool       $replace true to unsubscribe from the course the students that are not in the list
     *
     * @return string|null why the subscription is refused, null when it is done
     */
    public function subscribeStudentsToCourse(
        array $userIds,
        int $courseId,
        int $sessionId,
        int $visibility = Session::READ_ONLY,
        bool $replace = false
    ): ?string {
        $userIds = $this->cleanIds($userIds);
        if ($replace) {
            $this->removeUsersFromCourse(
                array_diff($this->courseUserRepository->getUserIds($sessionId, $courseId, Session::STUDENT), $userIds),
                $courseId,
                $sessionId,
                Session::STUDENT
            );
        }
        if ([] === $userIds) {
            return null;
        }

        $check = new CourseUserSubscriptionCheckEvent(
            ['course_id' => $courseId, 'user_ids' => $userIds, 'status' => STUDENT, 'session_id' => $sessionId],
            AbstractEvent::TYPE_PRE
        );
        $this->eventDispatcher->dispatch($check, Events::COURSE_USER_SUBSCRIPTION_CHECK);
        if (!$check->isAllowed()) {
            return $check->getMessage() ?: $this->translator->trans('Subscription not allowed');
        }

        $this->addStudentsToCourse($userIds, $courseId, $sessionId, $visibility, true, true);

        return null;
    }

    /**
     * Adds the students to the course of the session, without asking the plugins that can refuse a subscription.
     *
     * @param array<int> $userIds
     * @param bool       $inSession true to add them to the session too
     * @param bool       $notify    true to send them a message
     */
    public function addStudentsToCourse(
        array $userIds,
        int $courseId,
        int $sessionId,
        int $visibility = 0,
        bool $inSession = false,
        bool $notify = false
    ): void {
        $userIds = $this->cleanIds($userIds);
        if ([] === $userIds) {
            return;
        }
        $course = $this->courseRepository->find($courseId);
        $session = $this->sessionRepository->find($sessionId);
        if (null === $course || null === $session) {
            return;
        }

        $addedUsers = [];
        foreach ($userIds as $userId) {
            $user = $this->userRepository->find($userId);
            // Null when the student already is in the course.
            $subscription = null === $user ? null : $session->addUserInCourse(Session::STUDENT, $user, $course);
            if (null === $user || null === $subscription) {
                continue;
            }

            $subscription->setVisibility($visibility);
            Event::logUserSubscribedInCourseSession($user, $course, $session);
            if ($inSession && !$session->hasUserInSession($user, Session::STUDENT)) {
                $session->addUserInSession(Session::STUDENT, $user);
            }
            $addedUsers[] = $user;
        }
        if ([] === $addedUsers) {
            return;
        }

        $this->entityManager->persist($session);
        $this->entityManager->flush();

        $this->subscribeToForums(array_map(static fn ($user): int => (int) $user->getId(), $addedUsers), $course, $session);

        if ($notify) {
            foreach ($addedUsers as $user) {
                $this->notifier->notifyCourseSubscription($user, $course, $session);
            }
        }
    }

    /**
     * Unsubscribes the user from the session, whatever he is in it, and from all of its courses.
     */
    public function unsubscribeUser(int $sessionId, int $userId): void
    {
        $connection = $this->entityManager->getConnection();
        $removed = $connection->delete('session_rel_user', ['session_id' => $sessionId, 'user_id' => $userId]);
        // The counter would go below zero with a user who was not in the session.
        if ($removed > 0) {
            $connection->createQueryBuilder()
                ->update('session')
                ->set('nbr_users', 'nbr_users - 1')
                ->where('id = :session')
                ->setParameter('session', $sessionId)
                ->executeStatement()
            ;
        }
        Event::addEvent(LOG_SESSION_DELETE_USER, LOG_USER_ID, $userId, null, null, null, $sessionId);

        foreach ($this->getCourseIds($sessionId) as $courseId) {
            $this->unsubscribeUserFromCourse($userId, $courseId, $sessionId);
        }
    }

    /**
     * Unsubscribes the user, student or tutor, from one course of the session. He stays in the session.
     */
    public function unsubscribeUserFromCourse(int $userId, int $courseId, int $sessionId): void
    {
        $connection = $this->entityManager->getConnection();
        $removed = $connection->delete(
            'session_rel_course_rel_user',
            ['session_id' => $sessionId, 'c_id' => $courseId, 'user_id' => $userId]
        );
        if ($removed > 0) {
            $connection->createQueryBuilder()
                ->update('session_rel_course')
                ->set('nbr_users', 'nbr_users - 1')
                ->where('session_id = :session')
                ->andWhere('c_id = :course')
                ->setParameter('session', $sessionId)
                ->setParameter('course', $courseId)
                ->executeStatement()
            ;
        }
        Event::addEvent(LOG_SESSION_DELETE_USER_COURSE, LOG_USER_ID, $userId, null, null, $courseId, $sessionId);
    }

    /**
     * Removes the users from one course of the session, and counts its students again. They stay in the session.
     *
     * @param array<int> $userIds
     * @param int|null   $status      Session::STUDENT or COURSE_COACH; null for any
     * @param bool       $updateTotal false to leave the counter of students of the course
     */
    public function removeUsersFromCourse(
        array $userIds,
        int $courseId,
        int $sessionId,
        ?int $status = null,
        bool $updateTotal = true
    ): void {
        if ([] === $userIds) {
            return;
        }

        $connection = $this->entityManager->getConnection();
        $relation = ['session_id' => $sessionId, 'c_id' => $courseId];
        foreach ($userIds as $userId) {
            $connection->delete(
                'session_rel_course_rel_user',
                $relation + ['user_id' => $userId] + (null === $status ? [] : ['status' => $status])
            );
            Event::addEvent(LOG_SESSION_DELETE_USER_COURSE, LOG_USER_ID, $userId, null, null, $courseId, $sessionId);
        }

        if ($updateTotal) {
            $total = $this->entityManager->getRepository(SessionRelCourseRelUser::class)
                ->count(['session' => $sessionId, 'course' => $courseId, 'status' => Session::STUDENT])
            ;
            $connection->update('session_rel_course', ['nbr_users' => $total], $relation);
        }
    }

    /**
     * Makes the teacher a tutor of the course in the session, to which the course is added if needed. A teacher who
     * is a student of that course becomes its tutor.
     *
     * It can clear the entity manager: load again the entities needed after it.
     *
     * @return bool false when nothing changed: the user is not a teacher, or he already is a tutor of the course
     */
    public function assignCourseCoach(int $userId, int $courseId, int $sessionId): bool
    {
        if (true !== $this->userRepository->find($userId)?->isTeacher()) {
            return false;
        }

        $relation = ['session_id' => $sessionId, 'c_id' => $courseId, 'user_id' => $userId];
        if ($this->entityManager->getRepository(SessionRelCourseRelUser::class)
            ->count(['session' => $sessionId, 'course' => $courseId, 'user' => $userId]) > 0
        ) {
            return $this->entityManager->getConnection()
                ->update('session_rel_course_rel_user', ['status' => Session::COURSE_COACH], $relation) > 0
            ;
        }

        // The relations of the session can have been changed by queries since it was loaded.
        $this->entityManager->clear();
        $session = $this->sessionRepository->find($sessionId);
        $course = $this->courseRepository->find($courseId);
        $user = $this->userRepository->find($userId);
        if (null === $session || null === $course || null === $user) {
            return false;
        }
        if (!$session->hasCourse($course)) {
            $session->addCourse($course);
        }
        $this->sessionRepository->addUserInCourse(Session::COURSE_COACH, $user, $course, $session);
        $this->sessionRepository->update($session);

        return true;
    }

    /**
     * Removes the tutor from the course of the session, and from the session when it was his last course in it.
     *
     * @return bool false when he was not a tutor of the course
     */
    public function removeCourseCoach(int $userId, int $courseId, int $sessionId): bool
    {
        if (true !== $this->userRepository->find($userId)?->isTeacher()) {
            return false;
        }

        $connection = $this->entityManager->getConnection();
        $relation = ['session_id' => $sessionId, 'user_id' => $userId];
        $removed = $connection->delete(
            'session_rel_course_rel_user',
            $relation + ['c_id' => $courseId, 'status' => Session::COURSE_COACH]
        );
        $remaining = $this->entityManager->getRepository(SessionRelCourseRelUser::class)
            ->count(['session' => $sessionId, 'user' => $userId, 'status' => Session::COURSE_COACH])
        ;
        if (0 === $remaining) {
            $connection->delete('session_rel_user', $relation + ['relation_type' => Session::COURSE_COACH]);
        }

        return $removed > 0;
    }

    /**
     * Takes the course out of the session, with the subscriptions of its users.
     *
     * @return bool false when the course was not in the session
     */
    public function removeCourse(int $sessionId, int $courseId): bool
    {
        $connection = $this->entityManager->getConnection();
        $relation = ['c_id' => $courseId, 'session_id' => $sessionId];
        $removed = (int) $connection->delete('session_rel_course', $relation);
        $connection->delete('session_rel_course_rel_user', $relation);
        Event::addEvent(LOG_SESSION_DELETE_COURSE, LOG_COURSE_ID, $courseId, null, null, $courseId, $sessionId);
        if (0 === $removed) {
            return false;
        }

        $connection->createQueryBuilder()
            ->update('session')
            ->set('nbr_courses', 'nbr_courses - :removed')
            ->where('id = :session')
            ->setParameter('removed', $removed)
            ->setParameter('session', $sessionId)
            ->executeStatement()
        ;

        return true;
    }

    /**
     * Same as removeCourse() for several courses, without trace in the log of events.
     *
     * @param array<int> $courseIds
     */
    public function removeCourses(int $sessionId, array $courseIds): void
    {
        $removed = 0;
        foreach ([SessionRelCourse::class, SessionRelCourseRelUser::class] as $relationClass) {
            $deleted = (int) $this->entityManager->createQueryBuilder()
                ->delete($relationClass, 'r')
                ->where('r.session = :session')
                ->andWhere('r.course IN (:courses)')
                ->setParameter('session', $sessionId)
                ->setParameter('courses', $courseIds)
                ->getQuery()
                ->execute()
            ;
            if (SessionRelCourse::class === $relationClass) {
                $removed = $deleted;
            }
        }

        // Never below zero: DQL has no GREATEST().
        $this->entityManager->createQueryBuilder()
            ->update(Session::class, 's')
            ->set('s.nbrCourses', 'CASE WHEN s.nbrCourses > :removed THEN s.nbrCourses - :removed ELSE 0 END')
            ->where('s.id = :session')
            ->setParameter('removed', $removed)
            ->setParameter('session', $sessionId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Makes the user the human resources manager of the sessions.
     *
     * @param array<int> $sessionIds
     */
    public function assignHrm(int $userId, array $sessionIds): void
    {
        foreach ($sessionIds as $sessionId) {
            $this->addUserToSession($sessionId, $userId, Session::HRM);
        }
    }

    /**
     * @param array<int>|null $sessionIds null for all of his sessions
     */
    public function unassignHrm(int $userId, ?array $sessionIds = null): void
    {
        if ([] === $sessionIds) {
            return;
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->delete(SessionRelUser::class, 'r')
            ->where('r.user = :user')
            ->andWhere('r.relationType = :relationType')
            ->setParameter('user', $userId)
            ->setParameter('relationType', Session::HRM)
        ;
        if (null !== $sessionIds) {
            $qb->andWhere('r.session IN (:sessions)')->setParameter('sessions', $sessionIds);
        }
        $qb->getQuery()->execute();
    }

    /**
     * @param array<int> $sessionIds
     * @param int|null   $categoryId null to leave them without category
     */
    public function setCategory(array $sessionIds, ?int $categoryId): void
    {
        if ([] === $sessionIds) {
            return;
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->update(Session::class, 's')
            ->where('s.id IN (:sessions)')
            ->setParameter('sessions', $sessionIds)
        ;
        if (null === $categoryId) {
            $qb->set('s.category', 'NULL');
        } else {
            $qb->set('s.category', ':category')->setParameter('category', $categoryId);
        }
        $qb->getQuery()->execute();
    }

    /**
     * @param list<int> $keptUserIds
     */
    private function removeOtherStudents(int $sessionId, array $keptUserIds): void
    {
        $qb = $this->entityManager->getConnection()->createQueryBuilder()
            ->delete('session_rel_user')
            ->where('session_id = :session')
            ->andWhere('relation_type = :relationType')
            ->setParameter('session', $sessionId)
            ->setParameter('relationType', Session::STUDENT)
        ;
        // Those who stay keep their date of registration.
        if ([] !== $keptUserIds) {
            $qb->andWhere('user_id NOT IN (:kept)')->setParameter('kept', $keptUserIds, ArrayParameterType::INTEGER);
        }
        Event::addEvent(LOG_SESSION_DELETE_USER, LOG_USER_ID, 'all', null, null, null, $sessionId);
        $qb->executeStatement();
    }

    /**
     * @param array<string, string|null> $dates
     */
    private function addUserToSession(int $sessionId, int $userId, int $relationType, array $dates = []): void
    {
        Database::insertIfAbsent(
            'session_rel_user',
            [
                'relation_type' => $relationType,
                'session_id' => $sessionId,
                'user_id' => $userId,
                'duration' => 0,
                'registered_at' => gmdate('Y-m-d H:i:s'),
            ] + $dates,
            ['session_id', 'user_id', 'relation_type']
        );
    }

    /**
     * Subscribes the users to the forums of the course in the session, when the course asks for it.
     *
     * @param list<int> $userIds
     */
    private function subscribeToForums(array $userIds, Course $course, Session $session): void
    {
        if (!$this->isCourseSettingEnabled($this->entityManager, $course, 'subscribe_users_to_forum_notifications')) {
            return;
        }

        $sessions = [$session];
        if ('true' === $this->settingsManager->getSetting('forum.subscribe_users_to_forum_notifications_also_in_base_course', true)) {
            $sessions[] = null;
        }
        $forumIds = [];
        foreach ($sessions as $forumSession) {
            /** @var CForum $forum */
            foreach ($this->forumRepository->getResourcesByCourse($course, $forumSession)->getQuery()->getResult() as $forum) {
                $forumIds[(int) $forum->getIid()] = true;
            }
        }

        foreach ($userIds as $userId) {
            foreach (array_keys($forumIds) as $forumId) {
                $this->addForumSubscriptionForUserId($this->entityManager, $course, $userId, $forumId);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * @return list<int>
     */
    private function getCourseIds(int $sessionId): array
    {
        return array_map('intval', $this->entityManager->getConnection()->createQueryBuilder()
            ->select('c_id')
            ->from('session_rel_course')
            ->where('session_id = :session')
            ->setParameter('session', $sessionId)
            ->executeQuery()
            ->fetchFirstColumn());
    }

    private function formatDate(?DateTimeInterface $date): ?string
    {
        return $date?->format('Y-m-d H:i:s');
    }

    /**
     * @param array<int> $userIds
     *
     * @return list<int>
     */
    private function cleanIds(array $userIds): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $userIds))));
    }
}
