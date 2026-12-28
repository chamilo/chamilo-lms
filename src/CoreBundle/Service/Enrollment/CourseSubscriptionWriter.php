<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Enrollment;

use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\CourseUserSubscriptionCheckEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseUserLimitHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestSettings;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateInterval;
use DateTime;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Subscribes users to the courses, and unsubscribes them.
 *
 * Except subscribeCurrentUser(), it does not check who asks for it: that is up to the caller.
 */
final class CourseSubscriptionWriter
{
    // The human resources managers of a course are not its students nor its teachers.
    private const int RELATION_TYPE_HRM = 1;

    /**
     * What the user has in the course, besides his subscription.
     */
    private const array USER_TABLES = ['c_group_rel_user', 'c_group_rel_tutor', 'c_forum_notification', 'c_forum_mailcue'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseRepository $courseRepository,
        private readonly UserRepository $userRepository,
        private readonly ExtraFieldValuesRepository $extraFieldValuesRepository,
        private readonly SessionSubscriptionWriter $sessionSubscriptions,
        private readonly CourseSubscriptionNotifier $notifier,
        private readonly CourseUserLimitHelper $courseUserLimitHelper,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly UserHelper $userHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly SubscriptionRequestSettings $subscriptionRequestSettings,
    ) {}

    /**
     * Subscribes the user to the course or, with a session, to the course of that session, always as a student there.
     *
     * @param int  $status           CourseRelUser::STUDENT or TEACHER
     * @param int  $courseCategoryId category of the user in which the course is shown to him
     * @param bool $checkSubscribe   true to refuse the subscription when the course does not allow it, unless the
     *                               current user manages the course
     * @param bool $notify           true to send the e-mails set in the course; the session has its own ones
     */
    public function subscribe(
        int $userId,
        int $courseId,
        int $status = CourseRelUser::STUDENT,
        int $sessionId = 0,
        int $courseCategoryId = 0,
        bool $checkSubscribe = true,
        bool $notify = true
    ): CourseSubscriptionResult {
        if ($userId <= 0 || $courseId <= 0) {
            return $this->refuse('Unexpected error while subscribing the user');
        }
        $course = $this->courseRepository->find($courseId);
        if (null === $course) {
            return $this->refuse('This course doesn\'t exist');
        }
        $user = $this->userRepository->find($userId);
        if (null === $user) {
            return $this->refuse('This user doesn\'t exist');
        }

        $isStudent = CourseRelUser::TEACHER !== $status;
        if ($isStudent) {
            $check = new CourseUserSubscriptionCheckEvent(
                ['course_id' => $courseId, 'user_ids' => [$userId], 'status' => CourseRelUser::STUDENT, 'session_id' => $sessionId],
                AbstractEvent::TYPE_PRE
            );
            $this->eventDispatcher->dispatch($check, Events::COURSE_USER_SUBSCRIPTION_CHECK);
            if (!$check->isAllowed()) {
                return new CourseSubscriptionResult(false, $check->getMessage() ?: $this->translator->trans('Subscription not allowed'));
            }
        }

        $done = new CourseSubscriptionResult(true, \sprintf(
            $this->translator->trans('User %s has been registered to course %s'),
            $this->nameConventionHelper->getCompleteName($user, true),
            $course->getTitle()
        ));
        if ($sessionId > 0) {
            if ($this->needsSubscriptionRequest($userId, $sessionId)) {
                return $this->refuse('Subscription not allowed');
            }

            $denial = $this->sessionSubscriptions->subscribeStudentsToCourse([$userId], $courseId, $sessionId);

            return null === $denial ? $done : new CourseSubscriptionResult(false, $denial);
        }

        if ($this->isSubscribed($userId, $courseId)) {
            return $this->refuse('Already registered in course');
        }
        if ($checkSubscribe && !$course->getSubscribe() && !$this->isCurrentUserCourseManager()) {
            return $this->refuse('Subscription not allowed');
        }
        if ($isStudent) {
            if (!$this->userHelper->isPlatformAdmin() && $this->courseUserLimitHelper->wouldExceed($courseId, [$userId])) {
                return new CourseSubscriptionResult(false, $this->courseUserLimitHelper->getExceededMessage($courseId));
            }
            if ($this->isFull($courseId)) {
                return $this->refuse('The maximum number of student has already been reached, it is not possible to subscribe more student.');
            }
        }

        $course->addSubscription(
            (new CourseRelUser())
                ->setUser($user)
                ->setStatus($isStudent ? CourseRelUser::STUDENT : CourseRelUser::TEACHER)
                ->setSort($user->getMaxSortValue() + 1)
                ->setUserCourseCat($courseCategoryId)
        );
        $this->entityManager->persist($course);
        $this->entityManager->flush();
        Event::logSubscribedUserInCourse($user, $course);

        if ($notify) {
            $this->notifier->notify($user, $course);
        }

        return $done;
    }

    /**
     * Subscribes the current user to the course, if its visibility and its settings allow it.
     *
     * With the setting "course_subscription_in_user_s_session" the course is added to a session of his own, that is
     * created the first time, in place of subscribing him to the course.
     */
    public function subscribeCurrentUser(int $courseId, int $status = CourseRelUser::STUDENT, int $sessionId = 0): CourseSubscriptionResult
    {
        $user = $this->userHelper->getCurrent();
        $course = $this->courseRepository->find($courseId);
        if (null === $user || $this->userHelper->isAnonymous() || null === $course) {
            return new CourseSubscriptionResult(false);
        }

        $visibility = $course->getVisibility();
        if (\in_array($visibility, [Course::CLOSED, Course::HIDDEN], true)
            || (Course::REGISTERED === $visibility && !$course->getSubscribe())
        ) {
            return $this->refuse('Subscribing not allowed');
        }

        if (!$this->isSubscriptionInOwnSession()) {
            return $this->subscribe((int) $user->getId(), $courseId, $status, $sessionId);
        }

        $session = $user->getCurrentlyAccessibleSessions()[0] ?? null;
        if (null === $session) {
            if ([] !== $user->getSessionsAsStudent()) {
                return $this->refuse('You cannot subscribe to the course any more because your session has expired.');
            }
            $session = $this->createOwnSession($user);
        }
        $session->addCourse($course);
        $this->entityManager->persist($session);
        $this->entityManager->flush();

        $denial = $this->sessionSubscriptions->subscribeStudentsToCourse([(int) $user->getId()], $courseId, (int) $session->getId());

        return new CourseSubscriptionResult(null === $denial, $denial ?? '');
    }

    /**
     * Whether the current user, who is not in the course yet, can subscribe himself to it.
     */
    public function canCurrentUserSubscribe(Course $course): bool
    {
        $user = $this->userHelper->getCurrent();
        if (null === $user || $this->userHelper->isAnonymous()
            || !$course->getSubscribe() || \in_array($course->getVisibility(), [Course::CLOSED, Course::HIDDEN], true)
        ) {
            return false;
        }

        foreach ($this->entityManager->getRepository(CourseRelUser::class)->findBy(['user' => $user, 'course' => $course]) as $relation) {
            if (self::RELATION_TYPE_HRM !== $relation->getRelationType()) {
                return false;
            }
        }
        if ($this->isFull((int) $course->getId())) {
            return false;
        }

        return !$this->isSubscriptionInOwnSession()
            || [] !== $user->getCurrentlyAccessibleSessions()
            || [] === $user->getSessionsAsStudent();
    }

    /**
     * Unsubscribes the users from the course or, with a session, from the course of that session, and from the
     * session when it was the last course they had in it.
     *
     * They also leave the groups and the forum notifications of the course. The human resources managers stay.
     *
     * @param array<int> $userIds
     */
    public function unsubscribe(array $userIds, Course $course, int $sessionId = 0): void
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ([] === $userIds) {
            return;
        }

        $courseId = (int) $course->getId();
        $connection = $this->entityManager->getConnection();
        foreach (self::USER_TABLES as $table) {
            $connection->createQueryBuilder()
                ->delete($table)
                ->where('c_id = :course')
                ->andWhere('user_id IN (:users)')
                ->setParameter('course', $courseId)
                ->setParameter('users', $userIds, ArrayParameterType::INTEGER)
                ->executeStatement()
            ;
        }

        if ($sessionId > 0) {
            foreach ($userIds as $userId) {
                $this->sessionSubscriptions->unsubscribeUserFromCourse($userId, $courseId, $sessionId);
                $criteria = ['session' => $sessionId, 'user' => $userId];
                if (0 === $this->entityManager->getRepository(SessionRelCourseRelUser::class)->count($criteria)) {
                    $this->sessionSubscriptions->unsubscribeUser($sessionId, $userId);
                }
            }
            Event::addEvent(LOG_UNSUBSCRIBE_USER_FROM_COURSE, LOG_COURSE_CODE, $course->getCode(), null, null, $courseId, $sessionId);
        } else {
            $connection->createQueryBuilder()
                ->delete('course_rel_user')
                ->where('c_id = :course')
                ->andWhere('user_id IN (:users)')
                ->andWhere('relation_type <> :relationType')
                ->setParameter('course', $courseId)
                ->setParameter('users', $userIds, ArrayParameterType::INTEGER)
                ->setParameter('relationType', self::RELATION_TYPE_HRM)
                ->executeStatement()
            ;
            Event::addEvent(LOG_UNSUBSCRIBE_USER_FROM_COURSE, LOG_COURSE_CODE, $course->getCode(), null, null, $courseId);
            foreach ($userIds as $userId) {
                Event::addEvent(LOG_UNSUBSCRIBE_USER_FROM_COURSE, LOG_USER_OBJECT, api_get_user_info($userId), null, null, $courseId);
            }
        }

        if ($this->isSubscriptionInOwnSession()) {
            $this->removeFromOwnSessions($userIds, $course);
        }
    }

    /**
     * Makes the users teachers of the course. Those already in it with another status get this one.
     *
     * @param array<int> $userIds
     */
    public function assignTeachers(array $userIds, int $courseId): void
    {
        $connection = $this->entityManager->getConnection();
        foreach ($userIds as $userId) {
            $relation = ['c_id' => $courseId, 'user_id' => $userId];
            if ($this->entityManager->getRepository(CourseRelUser::class)->count(['course' => $courseId, 'user' => $userId]) > 0) {
                $connection->update('course_rel_user', ['status' => CourseRelUser::TEACHER], $relation);

                continue;
            }

            $connection->insert('course_rel_user', $relation + [
                'status' => CourseRelUser::TEACHER,
                'is_tutor' => 0,
                'sort' => 0,
                'relation_type' => 0,
                'user_course_cat' => 0,
                'progress' => 0,
            ]);
        }
    }

    /**
     * Marks the user of the course as an assistant of the teacher, or not any more.
     *
     * @return bool false when nothing changed
     */
    public function setTutor(int $userId, int $courseId, bool $isTutor): bool
    {
        // Only the rows that change are counted: MySQL does that by itself, the other database platforms count every
        // row the WHERE clause finds.
        return $this->entityManager->getConnection()->executeStatement(
            'UPDATE course_rel_user SET is_tutor = ? WHERE user_id = ? AND c_id = ? AND (is_tutor IS NULL OR is_tutor <> ?)',
            [(int) $isTutor, $userId, $courseId, (int) $isTutor]
        ) > 0;
    }

    private function refuse(string $message): CourseSubscriptionResult
    {
        return new CourseSubscriptionResult(false, $this->translator->trans($message));
    }

    /**
     * A learner cannot enter by themselves, through one of its courses, a session that has to be requested.
     */
    private function needsSubscriptionRequest(int $userId, int $sessionId): bool
    {
        if ($userId !== $this->userHelper->getCurrentId() || $this->userHelper->isPlatformAdmin()) {
            return false;
        }

        $session = $this->entityManager->find(Session::class, $sessionId);
        $user = $this->userRepository->find($userId);

        return null !== $session && null !== $user
            && $this->subscriptionRequestSettings->requiresRequest($session)
            && !$session->hasUserInSession($user, Session::STUDENT);
    }

    private function isSubscribed(int $userId, int $courseId): bool
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(CourseRelUser::class, 'r')
            ->where('r.user = :user')
            ->andWhere('r.course = :course')
            ->andWhere('r.relationType <> :relationType')
            ->setParameter('user', $userId)
            ->setParameter('course', $courseId)
            ->setParameter('relationType', self::RELATION_TYPE_HRM)
            ->getQuery()
            ->getSingleScalarResult() > 0
        ;
    }

    private function isCurrentUserCourseManager(): bool
    {
        $user = $this->userHelper->getCurrent();

        return $this->userHelper->isPlatformAdmin()
            || (null !== $user
                && ($user->hasRole('ROLE_CURRENT_COURSE_TEACHER') || $user->hasRole('ROLE_CURRENT_COURSE_SESSION_TEACHER')));
    }

    /**
     * Whether the course has as many students as its extra field "max_subscribed_students" allows.
     */
    private function isFull(int $courseId): bool
    {
        $maxStudents = $this->extraFieldValuesRepository
            ->getValueByVariableAndItem('max_subscribed_students', $courseId, ExtraField::COURSE_FIELD_TYPE)
            ?->getFieldValue()
        ;
        if (null === $maxStudents || '' === $maxStudents) {
            return false;
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(DISTINCT u.id)')
            ->from(CourseRelUser::class, 'r')
            ->innerJoin('r.user', 'u')
            ->where('r.course = :course')
            ->andWhere('r.status = :status')
            ->andWhere('r.relationType <> :relationType')
            ->andWhere('u.active <> :deleted')
            ->setParameter('course', $courseId)
            ->setParameter('status', CourseRelUser::STUDENT)
            ->setParameter('relationType', self::RELATION_TYPE_HRM)
            ->setParameter('deleted', User::SOFT_DELETED)
        ;
        if ($this->accessUrlHelper->isMultiple()) {
            $qb->innerJoin(AccessUrlRelUser::class, 'a', 'WITH', 'a.user = u AND a.url = :url')
                ->setParameter('url', $this->accessUrlHelper->getCurrent())
            ;
        }

        return (int) $qb->getQuery()->getSingleScalarResult() >= (int) $maxStudents;
    }

    private function isSubscriptionInOwnSession(): bool
    {
        return 'true' === $this->settingsManager->getSetting('catalog.course_subscription_in_user_s_session', true);
    }

    /**
     * Creates the session of a user who has none, open from now on for the days set in the platform.
     */
    private function createOwnSession(User $user): Session
    {
        $days = max(0, (int) $this->settingsManager->getSetting('session.user_s_session_duration', true));
        $endDate = (new DateTime())->add(new DateInterval('P'.$days.'D'));
        $administrator = $this->userRepository->find(
            (int) $this->settingsManager->getSetting('session.session_automatic_creation_user_id', true)
        );

        $session = (new Session())
            ->setTitle(\sprintf($this->translator->trans('Courses of %s %s'), $user->getFirstname(), $user->getLastname()))
            ->setAccessEndDate($endDate)
            ->setCoachAccessEndDate($endDate)
            ->setDisplayEndDate($endDate)
            ->setSendSubscriptionNotification(false)
        ;
        if (null !== $administrator) {
            $session->addSessionAdmin($administrator);
        }
        $session->addUserInSession(Session::STUDENT, $user);
        $this->entityManager->persist($session);
        $this->entityManager->flush();

        $this->entityManager->persist(
            (new AccessUrlRelSession())->setUrl($this->accessUrlHelper->getCurrent())->setSession($session)
        );
        $this->entityManager->flush();

        return $session;
    }

    /**
     * @param list<int> $userIds
     */
    private function removeFromOwnSessions(array $userIds, Course $course): void
    {
        foreach ($this->userRepository->findBy(['id' => $userIds]) as $user) {
            foreach ($user->getCurrentlyAccessibleSessions() as $session) {
                $session->removeCourse($course);
                $this->sessionSubscriptions->unsubscribeUserFromCourse(
                    (int) $user->getId(),
                    (int) $course->getId(),
                    (int) $session->getId()
                );
            }
        }
        $this->entityManager->flush();
    }
}
