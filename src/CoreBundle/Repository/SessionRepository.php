<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Exception;

/**
 * @extends ServiceEntityRepository<Session>
 *
 * @author Julio Montoya <gugli100@gmail.com>
 */
class SessionRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly SettingsManager $settingsManager,
    ) {
        parent::__construct($registry, Session::class);
    }

    public function create(): ?Session
    {
        return new Session();
    }

    public function update(Session $session): void
    {
        $this->getEntityManager()->persist($session);
        $this->getEntityManager()->flush();
    }

    /**
     * @return array<SessionRelUser>
     */
    public function getUsersByAccessUrl(Session $session, AccessUrl $url, array $relationTypeList = []): array
    {
        if (0 === $session->getUsers()->count()) {
            return [];
        }

        $qb = $this->addSessionRelUserFilterByUrl($session, $url);
        $qb->orderBy('sru.relationType');

        if ($relationTypeList) {
            $qb->andWhere(
                $qb->expr()->in('sru.relationType', $relationTypeList)
            );
        }

        return $qb->getQuery()->getResult();
    }

    public function getSessionsByUser(User $user, AccessUrl $url): QueryBuilder
    {
        $qb = $this->createQueryBuilder('s');
        $qb
            ->innerJoin('s.users', 'sru')
            ->leftJoin('s.urls', 'urls')
            ->where($qb->expr()->eq('sru.user', ':user'))
            ->andWhere($qb->expr()->eq('urls.url', ':url'))
            ->setParameter('user', (int) $user->getId())
            ->setParameter('url', (int) $url->getId())
        ;

        return $this->orderSessions($qb, 's');
    }

    /**
     * When manual session ordering is enabled, position is the primary sort.
     */
    private function orderSessions(QueryBuilder $qb, string $alias): QueryBuilder
    {
        if ('true' === $this->settingsManager->getSetting('session.session_list_order')) {
            return $qb->orderBy($alias.'.position', 'ASC')
                ->addOrderBy($alias.'.category', 'ASC')
                ->addOrderBy($alias.'.title', 'ASC')
            ;
        }

        return $qb->orderBy($alias.'.category', 'ASC')
            ->addOrderBy($alias.'.displayStartDate', 'ASC')
            ->addOrderBy($alias.'.title', 'ASC')
            ->addOrderBy($alias.'.position', 'ASC')
        ;
    }

    /**
     * The sessions that the conditions of $filtered select, each once, as a query of their own to order and to page.
     *
     * The user can have several rows in a session (learner and coach) and the filter joins them. A DISTINCT over the
     * sessions would compare every column of a session, the text columns included, which Oracle refuses (ORA-22848).
     * The filter selects the identifiers only.
     */
    private function sessionsOf(QueryBuilder $filtered): QueryBuilder
    {
        $filtered->resetDQLPart('orderBy')->select('s.id');

        return $this->createQueryBuilder('listed')
            ->where('listed.id IN ('.$filtered->getDQL().')')
            ->setParameters($filtered->getParameters())
        ;
    }

    public function getSessionsByCourse(Course $course): array
    {
        $qb = $this->createQueryBuilder('s');

        return $qb
            ->innerJoin('s.courses', 'src')
            ->where($qb->expr()->eq('src.course', ':course'))
            ->setParameter('course', (int) $course->getId())
            ->getQuery()->getResult()
        ;
    }

    /**
     * @return array<int, Session>
     *
     * @throws Exception
     */
    public function getPastSessionsOfUserInUrl(User $user, AccessUrl $url): array
    {
        $sessions = $this->getSubscribedSessionsOfUserInUrl($user, $url);
        $now = new DateTime();

        $filterPastSessions = function (Session $session) use ($user, $now): bool {
            $userIsCoach = $session->hasCoach($user);

            // Duration sessions: past only for learners when expired (coaches never see them as past)
            if ($session->getDuration() > 0) {
                if ($userIsCoach) {
                    return false;
                }

                return $session->getDaysLeftByUser($user) < 0;
            }

            // Date-based sessions: prefer coach end date (if coach), else user end date, else session end date
            $subscription = $user->getSubscriptionToSession($session);

            $effectiveEndDate = null;

            if ($userIsCoach && $session->getCoachAccessEndDate()) {
                $effectiveEndDate = $session->getCoachAccessEndDate();
            } elseif ($subscription && $subscription->getAccessEndDate()) {
                $effectiveEndDate = $subscription->getAccessEndDate();
            } else {
                $effectiveEndDate = $session->getAccessEndDate();
            }

            if (!$effectiveEndDate) {
                return false;
            }

            return $now > $effectiveEndDate;
        };

        return array_values(array_filter($sessions, $filterPastSessions));
    }

    public function getCurrentSessionsOfUserInUrl(User $user, AccessUrl $url): QueryBuilder
    {
        $qb = $this->getSessionsByUser($user, $url);

        $now = new DateTime();

        // Treat NULL duration as non-duration (same as 0)
        $nonDuration = $qb->expr()->orX(
            $qb->expr()->isNull('s.duration'),
            $qb->expr()->lte('s.duration', 0)
        );

        // Effective start date window:
        // - If user start date exists -> use it
        // - Else fallback to session start date
        // - If both NULL -> considered "open" on start side
        $startOk = $qb->expr()->orX(
            $qb->expr()->andX(
                $qb->expr()->isNull('sru.accessStartDate'),
                $qb->expr()->isNull('s.accessStartDate')
            ),
            $qb->expr()->lte('sru.accessStartDate', ':now'),
            $qb->expr()->andX(
                $qb->expr()->isNull('sru.accessStartDate'),
                $qb->expr()->lte('s.accessStartDate', ':now')
            )
        );

        // Fallback end date window (non-coach override case):
        $fallbackEndOk = $qb->expr()->orX(
            $qb->expr()->andX(
                $qb->expr()->isNull('sru.accessEndDate'),
                $qb->expr()->isNull('s.accessEndDate')
            ),
            $qb->expr()->gte('sru.accessEndDate', ':now'),
            $qb->expr()->andX(
                $qb->expr()->isNull('sru.accessEndDate'),
                $qb->expr()->gte('s.accessEndDate', ':now')
            )
        );

        // Coach override is active if relationType=coach AND session has coachAccessEndDate
        $coachOverrideActive = $qb->expr()->andX(
            $qb->expr()->eq('sru.relationType', ':coachRelationType'),
            $qb->expr()->isNotNull('s.coachAccessEndDate')
        );

        // Effective end date window:
        // - If coach override active -> use coachAccessEndDate
        // - Else fallback to (sru.accessEndDate || s.accessEndDate)
        $endOk = $qb->expr()->orX(
            $qb->expr()->andX(
                $coachOverrideActive,
                $qb->expr()->gte('s.coachAccessEndDate', ':now')
            ),
            $qb->expr()->andX(
                $qb->expr()->orX(
                    $qb->expr()->neq('sru.relationType', ':coachRelationType'),
                    $qb->expr()->isNull('s.coachAccessEndDate')
                ),
                $fallbackEndOk
            )
        );

        $dateBasedCurrent = $qb->expr()->andX($startOk, $endOk);

        $qb
            ->andWhere(
                $qb->expr()->orX(
                    // Duration sessions are candidates for "current" (provider filters expired ones via daysLeft)
                    $qb->expr()->gt('s.duration', 0),

                    // Date-based sessions must be inside the effective window
                    $qb->expr()->andX($nonDuration, $dateBasedCurrent)
                )
            )
            ->setParameter('now', $now, Types::DATETIME_MUTABLE)
            ->setParameter('coachRelationType', 3)
        ;

        // IMPORTANT: stable ordering for scan pagination in the provider. The position is already in the order of
        // orderSessions(): a column twice in ORDER BY is refused by SQL Server.
        return $this->orderSessions($this->sessionsOf($qb), 'listed')->addOrderBy('listed.id', 'ASC');
    }

    public function getUpcomingSessionsOfUserInUrl(User $user, AccessUrl $url): QueryBuilder
    {
        $qb = $this->getSessionsByUser($user, $url);
        $now = new DateTime();

        $nonDuration = $qb->expr()->orX(
            $qb->expr()->isNull('s.duration'),
            $qb->expr()->lte('s.duration', 0)
        );

        // Effective start date > now:
        // - If sru.accessStartDate exists -> use it
        // - Else fallback to s.accessStartDate
        $upcomingStart = $qb->expr()->orX(
            $qb->expr()->gt('sru.accessStartDate', ':now'),
            $qb->expr()->andX(
                $qb->expr()->isNull('sru.accessStartDate'),
                $qb->expr()->gt('s.accessStartDate', ':now')
            )
        );

        $qb->andWhere($nonDuration)
            ->andWhere($upcomingStart)
            ->setParameter('now', $now, Types::DATETIME_MUTABLE)
        ;

        $listed = $this->sessionsOf($qb);
        if ('true' === $this->settingsManager->getSetting('session.session_list_order')) {
            $listed->addOrderBy('listed.position', 'ASC');
        }

        // The order is the start date of the user in the session (the earliest one when the user has several rows in
        // it). HIDDEN keeps it out of the result.
        return $listed
            ->addSelect('(SELECT MIN(upcomingRelation.accessStartDate) FROM '.SessionRelUser::class.' upcomingRelation WHERE upcomingRelation.session = listed AND upcomingRelation.user = :user AND upcomingRelation.accessStartDate > :now) AS HIDDEN upcomingStart')
            ->addOrderBy('upcomingStart', 'ASC')
            ->addOrderBy('listed.id', 'ASC')
        ;
    }

    public function addUserInCourse(int $relationType, User $user, Course $course, Session $session): void
    {
        if (!$user->isActive()) {
            throw new Exception('User not active');
        }

        if (!$session->hasCourse($course)) {
            $msg = \sprintf('Course %s is not subscribed to the session %s', $course->getTitle(), $session->getTitle());

            throw new Exception($msg);
        }

        if (!\in_array($relationType, Session::getRelationTypeList(), true)) {
            throw new Exception(\sprintf('Cannot handle relationType %s', $relationType));
        }

        $entityManager = $this->getEntityManager();
        $existingRecord = $entityManager->getRepository(SessionRelUser::class)->findOneBy([
            'session' => $session,
            'user' => $user,
            'relationType' => $relationType,
        ]);

        if ($existingRecord) {
            $entityManager->remove($existingRecord);
            $entityManager->flush();
        }

        switch ($relationType) {
            case Session::HRM:
                if ($user->isHRM()) {
                    $session->addUserInSession(Session::HRM, $user);
                }

                break;

            case Session::STUDENT:
                $session
                    ->addUserInSession(Session::STUDENT, $user)
                    ->addUserInCourse(Session::STUDENT, $user, $course)
                ;

                break;

            case Session::COURSE_COACH:
                if ($user->isTeacher()) {
                    $session
                        ->addUserInSession(Session::COURSE_COACH, $user)
                        ->addUserInCourse(
                            Session::COURSE_COACH,
                            $user,
                            $course
                        )
                    ;
                }

                break;
        }

        $entityManager->persist($session);
        $entityManager->flush();
    }

    /**
     * @return array<SessionRelCourse>
     */
    public function getSessionCoursesByStatusInUserSubscription(User $user, Session $session, int $relationType, ?AccessUrl $url = null): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb->select('src')
            ->from(SessionRelCourse::class, 'src')
            ->innerJoin(
                SessionRelUser::class,
                'sru',
                Join::ON,
                'src.session = sru.session'
            )
            ->innerJoin('src.session', 'session')
            ->where(
                $qb->expr()->eq('session', ':session')
            )
            ->andWhere(
                $qb->expr()->eq('sru.user', ':user')
            )
            ->andWhere(
                $qb->expr()->eq('sru.relationType', ':relation_type')
            )
        ;

        $parameters = [
            'session' => $session,
            'user' => $user,
            'relation_type' => $relationType,
        ];

        if ($url) {
            $qb->innerJoin('session.urls', 'urls')
                ->andWhere(
                    $qb->expr()->eq('urls.url', ':url')
                )
            ;

            $parameters['url'] = $url;
        }

        $qb->setParameters(new ArrayCollection(array_map(static fn ($name, $value) => new Parameter($name, $value), array_keys($parameters), array_values($parameters))));

        return $qb->getQuery()->getResult();
    }

    /**
     * @return array<SessionRelCourse>
     */
    public function getSessionCoursesByStatusInCourseSubscription(User $user, Session $session, int $status, ?AccessUrl $url = null): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb->select('src')
            ->from(SessionRelCourse::class, 'src')
            ->innerJoin(
                SessionRelCourseRelUser::class,
                'srcru',
                Join::ON,
                'src.session = srcru.session AND src.course = srcru.course'
            )
            ->innerJoin('srcru.session', 'session')
            ->where(
                $qb->expr()->eq('session', ':session')
            )
            ->andWhere(
                $qb->expr()->eq('srcru.user', ':user')
            )
            ->andWhere(
                $qb->expr()->eq('srcru.status', ':status')
            )
        ;

        $parameters = [
            'session' => $session,
            'user' => $user,
            'status' => $status,
        ];

        if ($url) {
            $qb->innerJoin('session.urls', 'urls')
                ->andWhere(
                    $qb->expr()->eq('urls.url', ':url')
                )
            ;

            $parameters['url'] = $url;
        }

        $qb->setParameters(new ArrayCollection(array_map(static fn ($name, $value) => new Parameter($name, $value), array_keys($parameters), array_values($parameters))));

        return $qb->getQuery()->getResult();
    }

    private function addSessionRelUserFilterByUrl(Session $session, AccessUrl $url): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb
            ->select('sru')
            ->from(SessionRelUser::class, 'sru')
            ->innerJoin('sru.user', 'u')
            ->innerJoin('u.portals', 'p')
            ->andWhere('sru.session = :session AND p.url = :url')
            ->setParameter('session', (int) $session->getId())
            ->setParameter('url', (int) $url->getId())
        ;

        return $qb;
    }

    public function getUserFollowedSessionsInAccessUrl(User $user, AccessUrl $url): QueryBuilder
    {
        $callback = fn (Session $session) => $session->getId();

        if ($user->isHRM()) {
            $idList = array_map($callback, $user->getHRMSessions());
        } elseif ($user->isTeacher() || COURSEMANAGER === $user->getStatus()) {
            $idListAsCoach = $user
                ->getSessionsByStatusInCourseSubscription(Session::COURSE_COACH)
                ->map($callback)
                ->getValues()
            ;
            $idListAsGeneralCoach = array_map($callback, $user->getSessionsAsGeneralCoach());
            $idList = array_merge($idListAsCoach, $idListAsGeneralCoach);
        } elseif ($user->isSessionAdmin()) {
            $idList = array_map($callback, $user->getSessionsAsAdmin());
        } else {
            $idList = array_map($callback, $user->getSessionsAsStudent());
        }

        $qb = $this->createQueryBuilder('s');
        $qb
            ->innerJoin('s.urls', 'u')
            ->where($qb->expr()->eq('u.url', $url->getId()))
            ->andWhere($qb->expr()->in('s.id', ':id_list'))
            ->setParameter('id_list', $idList)
        ;

        return $qb;
    }

    /**
     * @return array<int, Session>
     *
     * @throws Exception
     */
    public function getSubscribedSessionsOfUserInUrl(
        User $user,
        AccessUrl $url,
        bool $ignoreVisibilityForAdmins = false,
    ): array {
        $sessions = $this->getSessionsByUser($user, $url)->getQuery()->getResult();

        $filterSessions = function (Session $session) use ($user, $ignoreVisibilityForAdmins) {
            $visibility = $session->setAccessVisibilityByUser($user, $ignoreVisibilityForAdmins);

            if (Session::VISIBLE !== $visibility) {
                $closedOrHiddenCourses = $session->getClosedOrHiddenCourses();

                if ($closedOrHiddenCourses->count() === $session->getCourses()->count()) {
                    $visibility = Session::INVISIBLE;
                }
            }

            switch ($visibility) {
                case Session::READ_ONLY:
                case Session::VISIBLE:
                case Session::AVAILABLE:
                    break;

                case Session::INVISIBLE:
                    if (!$ignoreVisibilityForAdmins) {
                        return false;
                    }
            }

            return true;
        };

        return array_filter($sessions, $filterSessions);
    }

    /**
     * Finds a valid child session based on access dates and reinscription days.
     */
    public function findValidChildSession(Session $session): ?Session
    {
        $childSessions = $this->findChildSessions($session);
        $now = new DateTime();

        foreach ($childSessions as $childSession) {
            $startDate = $childSession->getAccessStartDate();
            $endDate = $childSession->getAccessEndDate();
            $daysToReinscription = $childSession->getDaysToReinscription();

            if (empty($daysToReinscription) || $daysToReinscription <= 0) {
                continue;
            }

            $adjustedEndDate = (clone $endDate)->modify('-'.$daysToReinscription.' days');

            if ($startDate <= $now && $adjustedEndDate >= $now) {
                return $childSession;
            }
        }

        return null;
    }

    /**
     * Finds a valid parent session based on access dates and reinscription days.
     */
    public function findValidParentSession(Session $session): ?Session
    {
        $parentSession = $this->findParentSession($session);
        if ($parentSession) {
            $now = new DateTime();
            $startDate = $parentSession->getAccessStartDate();
            $endDate = $parentSession->getAccessEndDate();
            $daysToReinscription = $parentSession->getDaysToReinscription();

            // Return null if days to reinscription is not set
            if (null === $daysToReinscription || '' === $daysToReinscription) {
                return null;
            }

            // Adjust the end date by days to reinscription
            $endDate = $endDate->modify('-'.$daysToReinscription.' days');

            // Check if the current date falls within the session's validity period
            if ($startDate <= $now && $endDate >= $now) {
                return $parentSession;
            }
        }

        return null;
    }

    /**
     * Finds child sessions based on the parent session.
     */
    public function findChildSessions(Session $parentSession): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.parentId = :parentId')
            ->setParameter('parentId', $parentSession->getId())
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Finds the parent session for a given session.
     */
    public function findParentSession(Session $session): ?Session
    {
        if ($session->getParentId()) {
            return $this->find($session->getParentId());
        }

        return null;
    }

    /**
     * Find sessions without child and ready for repetition.
     *
     * @return Session[]
     */
    public function findSessionsWithoutChildAndReadyForRepetition()
    {
        $currentDate = new DateTime();

        $qb = $this->createQueryBuilder('s')
            ->where('s.daysToNewRepetition IS NOT NULL')
            ->andWhere('s.lastRepetition = :false')
            ->andWhere(':currentDate BETWEEN DATE_SUB(s.accessEndDate, s.daysToNewRepetition, \'DAY\') AND s.accessEndDate')
            ->andWhere('NOT EXISTS (
                SELECT 1
                FROM Chamilo\CoreBundle\Entity\Session child
                WHERE child.parentId = s.id
                AND child.accessEndDate >= :currentDate
            )')
            ->setParameter('false', false)
            ->setParameter('currentDate', $currentDate, Types::DATETIME_MUTABLE)
        ;

        return $qb->getQuery()->getResult();
    }

    public function countUsersBySession(int $sessionId, int $relationType = Session::STUDENT): int
    {
        $qb = $this->createQueryBuilder('s');
        $qb->select('COUNT(sru.id)')
            ->innerJoin('s.users', 'sru')
            ->where('s.id = :sessionId')
            ->andWhere('sru.relationType = :relationType')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('relationType', $relationType)
        ;

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Whether the user is subscribed to the session as a student.
     */
    public function isStudentInSession(int $sessionId, int $userId): bool
    {
        return $this->getEntityManager()->getRepository(SessionRelUser::class)->count([
            'session' => $sessionId,
            'user' => $userId,
            'relationType' => Session::STUDENT,
        ]) > 0;
    }

    /**
     * Learners of the session who are in the URL, or in none, without those deleted.
     *
     * @return list<int> by name
     */
    public function getStudentIdsInUrl(int $sessionId, int $accessUrlId, bool $byFirstName): array
    {
        $names = $byFirstName ? ['u.firstname', 'u.lastname'] : ['u.lastname', 'u.firstname'];
        $ids = $this->getEntityManager()->createQueryBuilder()
            ->select('u.id')
            ->from(SessionRelUser::class, 'sru')
            ->innerJoin('sru.user', 'u')
            ->leftJoin('u.portals', 'p')
            ->where('sru.session = :session')
            ->andWhere('sru.relationType = :relationType')
            ->andWhere('p.url = :url OR p.url IS NULL')
            ->andWhere('u.active <> :deleted')
            ->setParameter('session', $sessionId)
            ->setParameter('relationType', Session::STUDENT)
            ->setParameter('url', $accessUrlId)
            ->setParameter('deleted', User::SOFT_DELETED)
            ->orderBy($names[0])
            ->addOrderBy($names[1])
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_map('intval', $ids);
    }

    public function hasCourse(int $sessionId, int $courseId): bool
    {
        return $this->getEntityManager()->getRepository(SessionRelCourse::class)->count([
            'session' => $sessionId,
            'course' => $courseId,
        ]) > 0;
    }

    /**
     * @return list<int>
     */
    public function getStudentIds(int $sessionId): array
    {
        $ids = $this->getEntityManager()->createQueryBuilder()
            ->select('DISTINCT IDENTITY(sru.user)')
            ->from(SessionRelUser::class, 'sru')
            ->where('sru.session = :session')
            ->andWhere('sru.relationType = :relationType')
            ->setParameter('session', $sessionId)
            ->setParameter('relationType', Session::STUDENT)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_map('intval', $ids);
    }

    /**
     * Ids of the sessions of an access URL that contain a course.
     *
     * @return list<int>
     */
    public function getIdsByCourseInUrl(int $courseId, int $accessUrlId): array
    {
        $ids = $this->createQueryBuilder('s')
            ->select('s.id')
            ->innerJoin('s.courses', 'sc')
            ->innerJoin('s.urls', 'su')
            ->where('sc.course = :course')
            ->andWhere('su.url = :url')
            ->setParameter('course', $courseId)
            ->setParameter('url', $accessUrlId)
            ->orderBy('s.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_map('intval', $ids);
    }

    /**
     * Ids and titles of the sessions of an access URL, ordered by title.
     *
     * @return list<array{id: int, title: string}>
     */
    public function getTitlesByUrl(int $accessUrlId): array
    {
        return $this->createQueryBuilder('s')
            ->select('s.id', 's.title')
            ->innerJoin('s.urls', 'su')
            ->where('su.url = :url')
            ->setParameter('url', $accessUrlId)
            ->orderBy('s.title', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * Ids of the sessions of an access URL assigned to a human resources manager.
     *
     * @return list<int>
     */
    public function getIdsAssignedToHrm(int $userId, int $accessUrlId): array
    {
        $ids = $this->createQueryBuilder('s')
            ->select('DISTINCT s.id')
            ->innerJoin('s.users', 'sru')
            ->innerJoin('s.urls', 'su')
            ->where('sru.user = :user')
            ->andWhere('sru.relationType = :relationType')
            ->andWhere('su.url = :url')
            ->setParameter('user', $userId)
            ->setParameter('relationType', Session::HRM)
            ->setParameter('url', $accessUrlId)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_map('intval', $ids);
    }

    /**
     * @return list<int>
     */
    public function getIdsByCategory(int $categoryId): array
    {
        $ids = $this->createQueryBuilder('s')
            ->select('s.id')
            ->where('s.category = :category')
            ->setParameter('category', $categoryId)
            ->orderBy('s.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_map('intval', $ids);
    }

    /**
     * @param list<int> $sessionIds
     *
     * @return list<int> the ones that are in the URL
     */
    public function filterIdsByUrl(array $sessionIds, int $accessUrlId): array
    {
        if ([] === $sessionIds) {
            return [];
        }
        $ids = $this->createQueryBuilder('s')
            ->select('DISTINCT s.id')
            ->innerJoin('s.urls', 'su')
            ->where('su.url = :url')
            ->andWhere('s.id IN (:ids)')
            ->setParameter('url', $accessUrlId)
            ->setParameter('ids', $sessionIds)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_map('intval', $ids);
    }
}
