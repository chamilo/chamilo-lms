<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository\Node;

use Chamilo\CoreBundle\Doctrine\Dbal\IdentityInsert;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ChamiloHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use RuntimeException;
use Throwable;

/**
 * Class CourseRepository.
 *
 * The functions inside this class should return an instance of QueryBuilder.
 *
 * @extends ResourceRepository<Course>
 */
class CourseRepository extends ResourceRepository
{
    private const string DELETED_CODE_PREFIX = '_DELETED_';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Course::class);
    }

    /**
     * Deletes a course but keeps its row, so that its id is never given to another course and the
     * logs that still point to it (track_e_default, ...) never attach to a new course. Only the id
     * is reserved: the code is released so that a new course can use it again.
     *
     * The course goes through the normal ORM removal, so every cascade still runs exactly as for a
     * hard delete: ORM cascades and entity listeners, and the database ON DELETE CASCADE / SET NULL
     * of the tables that point to the course (subscriptions, URL links, resource node and content,
     * gradebook, ...). In the same transaction, the row is then written back with the same id and
     * title, a placeholder code, without resource node, and with deleted_at set. DeletedCourseFilter
     * hides it from the ORM.
     */
    public function deleteCourse(Course $course): void
    {
        $em = $this->getEntityManager();
        $connection = $em->getConnection();
        $courseId = (int) $course->getId();

        $row = $connection->fetchAssociative('SELECT * FROM course WHERE id = ?', [$courseId]);
        if (false === $row) {
            throw new RuntimeException('Course '.$courseId.' not found.');
        }

        // The code column is unique and not nullable: a placeholder frees the real code. The leading
        // underscore cannot come out of the code slug, so it never collides with a real course.
        $row['code'] = self::DELETED_CODE_PREFIX.$courseId;
        $row['visual_code'] = null;
        $row['resource_node_id'] = null;
        $row['deleted_at'] = gmdate('Y-m-d H:i:s');

        $connection->beginTransaction();

        try {
            $em->remove($course);
            $em->flush();
            IdentityInsert::insert($connection, 'course', $row);
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }

        $em->clear();
    }

    public function findOneByCode(string $code): ?Course
    {
        return $this->findOneBy([
            'code' => $code,
        ]);
    }

    /**
     * Get course user relationship based in the course_rel_user table.
     *
     * @return array<int, CourseRelUser>
     */
    public function getCoursesByUser(User $user, AccessUrl $url): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb
            ->select('courseRelUser')
            ->from(CourseRelUser::class, 'courseRelUser')
            ->innerJoin('courseRelUser.course', 'c')
            ->innerJoin('c.urls', 'accessUrlRelCourse')
            ->where('courseRelUser.user = :user')
            ->andWhere('accessUrlRelCourse.url = :url')
            ->setParameter('user', (int) $user->getId())
            ->setParameter('url', (int) $url->getId())
        ;

        $query = $qb->getQuery();

        return $query->getResult();
    }

    /**
     * Get info from courses where the user has the given role.
     *
     * @return Course[]
     */
    /**
     * @return array<int, array{id: int, title: string, code: string}>
     */
    public function getCoursesInfoByUser(User $user, AccessUrl $url, int $status, string $keyword = ''): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb->select('DISTINCT c.id, c.title, c.code')
            ->from(Course::class, 'c')
            ->innerJoin('c.users', 'courseRelUser')
            ->innerJoin('c.urls', 'accessUrlRelCourse')
            ->where('accessUrlRelCourse.url = :url')
            ->andWhere('courseRelUser.user = :user')
            ->andWhere('courseRelUser.status = :status')
            ->setParameter('user', (int) $user->getId())
            ->setParameter('url', (int) $url->getId())
            ->setParameter('status', $status)
        ;

        if (!empty($keyword)) {
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->like('c.title', ':keyword'),
                $qb->expr()->like('c.code', ':keyword')
            ))
                ->setParameter('keyword', '%'.$keyword.'%')
            ;
        }

        $query = $qb->getQuery();

        return $query->getArrayResult();
    }

    /**
     * Courses the user teaches and, when $includeSessionCoaching is true, the session courses they coach.
     * A student subscription never counts.
     *
     * @return array<int, array{id: int, title: string}>
     */
    public function getCoursesManagedByUser(int $userId, int $accessUrlId, bool $includeSessionCoaching): array
    {
        $em = $this->getEntityManager();

        $qb = $this->createQueryBuilder('c')
            ->select('DISTINCT c.id, c.title')
            ->innerJoin('c.urls', 'accessUrlRelCourse')
            ->where('accessUrlRelCourse.url = :url')
            ->orderBy('c.title')
            ->setParameter('url', $accessUrlId)
            ->setParameter('user', $userId)
            ->setParameter('teacher', CourseRelUser::TEACHER)
        ;

        $managed = $qb->expr()->orX(
            $qb->expr()->in(
                'c.id',
                $em->createQueryBuilder()
                    ->select('IDENTITY(cru.course)')
                    ->from(CourseRelUser::class, 'cru')
                    ->where('cru.user = :user')
                    ->andWhere('cru.status = :teacher')
                    ->getDQL()
            )
        );

        if ($includeSessionCoaching) {
            $managed->add(
                $qb->expr()->in(
                    'c.id',
                    $em->createQueryBuilder()
                        ->select('IDENTITY(srcru.course)')
                        ->from(SessionRelCourseRelUser::class, 'srcru')
                        ->where('srcru.user = :user')
                        ->andWhere('srcru.status = :courseCoach')
                        ->getDQL()
                )
            );
            $managed->add(
                $qb->expr()->in(
                    'c.id',
                    $em->createQueryBuilder()
                        ->select('IDENTITY(src.course)')
                        ->from(SessionRelCourse::class, 'src')
                        ->innerJoin(SessionRelUser::class, 'sru', Join::ON, 'sru.session = src.session')
                        ->where('sru.user = :user')
                        ->andWhere('sru.relationType = :generalCoach')
                        ->getDQL()
                )
            );
            $qb
                ->setParameter('courseCoach', Session::COURSE_COACH)
                ->setParameter('generalCoach', Session::GENERAL_COACH)
            ;
        }

        $qb->andWhere($managed);

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'title' => (string) $row['title']],
            $qb->getQuery()->getArrayResult()
        );
    }

    /**
     * Get all users that are registered in the course. No matter the status.
     *
     * @return QueryBuilder
     */
    public function getSubscribedUsers(Course $course)
    {
        return $this->subscribedUsersQuery($course, null);
    }

    /**
     * Gets students subscribed in the course.
     *
     * @return QueryBuilder
     */
    public function getSubscribedStudents(Course $course)
    {
        return $this->getSubscribedUsersByStatus($course, STUDENT);
    }

    /**
     * Gets the students subscribed in the course.
     *
     * @return QueryBuilder
     */
    public function getSubscribedCoaches(Course $course)
    {
        return $this->getSubscribedUsers($course);
    }

    /**
     * Gets the teachers subscribed in the course.
     *
     * @return QueryBuilder
     */
    public function getSubscribedTeachers(Course $course)
    {
        return $this->getSubscribedUsersByStatus($course, ChamiloHelper::COURSE_MANAGER);
    }

    /**
     * @param int $status use legacy chamilo constants COURSEMANAGER|STUDENT
     *
     * @return QueryBuilder
     */
    public function getSubscribedUsersByStatus(Course $course, int $status)
    {
        return $this->subscribedUsersQuery($course, $status);
    }

    public function courseCodeExists(string $code): bool
    {
        $qb = $this->createQueryBuilder('c')
            ->select('count(c.id)')
            ->where('c.code = :code OR c.visualCode = :code')
            ->setParameter('code', $code)
            ->getQuery()
        ;

        return (int) $qb->getSingleScalarResult() > 0;
    }

    public function findCourseAsArray($id)
    {
        $qb = $this->createQueryBuilder('c')
            ->select('c.id, c.code, c.title, c.visualCode, language.isocode AS courseLanguage, c.departmentUrl, c.departmentName')
            ->innerJoin('c.courseLanguageEntity', 'language')
            ->where('c.id = :id')
            ->setParameter('id', $id)
        ;

        $query = $qb->getQuery();

        return $query->getOneOrNullResult(AbstractQuery::HYDRATE_ARRAY);
    }

    public function getPersonalSessionCourses(
        User $user,
        AccessUrl $url,
        bool $isAllowedToCreateCourse,
        ?int $sessionLimit = null,
    ): array {
        $em = $this->getEntityManager();

        /** @var SessionRepository $sessionRepo */
        $sessionRepo = $em->getRepository(Session::class);
        $sessionCourseUserRepo = $em->getRepository(SessionRelCourseRelUser::class);

        $qb = $em->createQueryBuilder();

        $courseListSqlResult = $qb
            ->select('c.id AS cid')
            ->from(CourseRelUser::class, 'cru')
            ->leftJoin('cru.course', 'c')
            ->leftJoin('c.urls', 'urc')
            ->where($qb->expr()->eq('cru.user', ':user'))
            ->andWhere($qb->expr()->neq('cru.relationType', ':relationType'))
            ->andWhere($qb->expr()->eq('urc.url', ':url'))
            ->setParameter('user', $user->getId())
            ->setParameter('relationType', COURSE_RELATION_TYPE_HRM)
            ->setParameter('url', $url->getId())
            ->getQuery()
            ->getResult()
        ;

        $personalCourseList = $courseListSqlResult;

        $sessionListFromCourseCoach = [];
        // Getting sessions that are related to a coach in the session_rel_course_rel_user table
        if ($isAllowedToCreateCourse) {
            $sessionListFromCourseCoach = array_map(
                fn (SessionRelCourseRelUser $srcru) => $srcru->getSession()->getId(),
                $sessionCourseUserRepo->findBy(['user' => $user->getId(), 'status' => Session::COURSE_COACH])
            );
        }

        // Get the list of sessions where the user is subscribed
        // This is divided into two different queries
        /** @var array<int, Session> $sessions */
        $sessions = [];

        $qb = $sessionRepo->createQueryBuilder('s');
        $qbParams = [
            'user' => $user->getId(),
            'relationType' => Session::STUDENT,
        ];

        $qb
            ->innerJoin('s.users', 'su')
            ->where(
                $qb->expr()->andX(
                    $qb->expr()->eq('su.user', ':user'),
                    $qb->expr()->neq('su.relationType', ':relationType')
                )
            )
        ;

        if ($sessionListFromCourseCoach) {
            $qb->orWhere($qb->expr()->in('s.id', ':sessionListFromCourseCoach'));

            $qbParams['coachCourseConditions'] = $sessionListFromCourseCoach;
        }

        $result = $qb
            ->orderBy('s.accessStartDate')
            ->addOrderBy('s.accessEndDate')
            ->addOrderBy('s.title')
            ->setMaxResults($sessionLimit)
            ->setParameters(new ArrayCollection(array_map(static fn ($name, $value) => new Parameter($name, $value), array_keys($qbParams), array_values($qbParams))))
            ->getQuery()
            ->getResult()
        ;

        /** @var Session $row */
        foreach ($result as $row) {
            $row->setAccessVisibilityByUser($user);

            $sessions[$row->getId()] = $row;
        }

        $qb = $sessionRepo->createQueryBuilder('s');
        $qbParams = [
            'user' => $user->getId(),
            'relationType' => Session::GENERAL_COACH,
        ];

        $qb
            ->innerJoin('s.users', 'sru')
            ->where(
                $qb->expr()->andX(
                    $qb->expr()->eq('sru.user', ':user'),
                    $qb->expr()->neq('sru.relationType', ':relationType')
                )
            )
        ;

        if ($sessionListFromCourseCoach) {
            $qb->orWhere($qb->expr()->in('s.id', ':sessionListFromCourseCoach'));

            $qbParams['coachCourseConditions'] = $sessionListFromCourseCoach;
        }

        $result = $qb
            ->orderBy('s.accessStartDate')
            ->addOrderBy('s.accessEndDate')
            ->addOrderBy('s.title')
            ->setParameters(new ArrayCollection(array_map(static fn ($name, $value) => new Parameter($name, $value), array_keys($qbParams), array_values($qbParams))))
            ->getQuery()
            ->getResult()
        ;

        /** @var Session $row */
        foreach ($result as $row) {
            $row->setAccessVisibilityByUser($user);

            $sessions[$row->getId()] = $row;
        }

        if ($isAllowedToCreateCourse) {
            foreach ($sessions as $enreg) {
                if (Session::INVISIBLE == $enreg->getAccessVisibility()) {
                    continue;
                }

                $coursesAsGeneralCoach = $sessionRepo->getSessionCoursesByStatusInUserSubscription(
                    $user,
                    $enreg,
                    Session::GENERAL_COACH,
                    $url
                );
                $coursesAsCourseCoach = $sessionRepo->getSessionCoursesByStatusInCourseSubscription(
                    $user,
                    $enreg,
                    Session::COURSE_COACH,
                    $url
                );

                // This query is horribly slow when more than a few thousand
                // users and just a few sessions to which they are subscribed
                $coursesInSession = array_merge($coursesAsGeneralCoach, $coursesAsCourseCoach);

                /** @var SessionRelCourse $resultRow */
                foreach ($coursesInSession as $resultRow) {
                    $sid = $resultRow->getSession()->getId();
                    $cid = $resultRow->getCourse()->getId();

                    $personalCourseList["$sid - $cid"] = [
                        'cid' => $cid,
                        'sid' => $sid,
                    ];
                }
            }
        }

        foreach ($sessions as $enreg) {
            if (Session::INVISIBLE == $enreg->getAccessVisibility()) {
                continue;
            }

            // This query is very similar to the above query,
            // but it will check the session_rel_course_user table if there are courses registered to our user or not */
            $qb = $sessionCourseUserRepo->createQueryBuilder('scu');

            $result = $qb
                ->select('c.id as cid', 's.id AS sid')
                ->innerJoin('scu.course', 'c', Join::WITH, 'scu.session = :session')
                ->innerJoin('scu.session', 's')
                ->leftJoin('scu.user', 'u')
                ->where($qb->expr()->eq('scu.user', ':user'))
                ->orderBy('c.title')
                ->setParameter('session', $enreg->getId())
                ->setParameter('user', $user->getId())
                ->getQuery()
                ->getResult()
            ;

            foreach ($result as $resultRow) {
                $key = $resultRow['sid'].' - '.$resultRow['cid'];

                if (!isset($personalCourseList[$key])) {
                    $personalCourseList[$key] = $resultRow;
                }
            }
        }

        return $personalCourseList;
    }

    /**
     * Returns all courses assigned to a specific AccessUrl.
     *
     * @return Course[]
     */
    public function getCoursesByAccessUrl(AccessUrl $url): array
    {
        return $this->createQueryBuilder('c')
            ->addSelect('cat')
            ->innerJoin('c.urls', 'u')
            ->leftJoin('c.categories', 'cat')
            ->where('u.url = :url')
            ->setParameter('url', (int) $url->getId())
            ->orderBy('c.title', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Courses of the access URL (of every URL when null) whose title or code contains the keyword, optionally only
     * those of one category.
     *
     * @return Course[]
     */
    public function findByAccessUrlAndKeyword(?AccessUrl $url, string $keyword = '', ?string $categoryCode = null): array
    {
        $qb = $this->createQueryBuilder('c')
            ->orderBy('c.title', 'ASC')
        ;

        if (null !== $url) {
            $qb->innerJoin('c.urls', 'u')
                ->andWhere('u.url = :url')
                ->setParameter('url', (int) $url->getId())
            ;
        }

        if ('' !== $keyword) {
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->like('c.title', ':keyword'),
                $qb->expr()->like('c.code', ':keyword')
            ))
                ->setParameter('keyword', '%'.$keyword.'%')
            ;
        }

        if (null !== $categoryCode) {
            $qb->innerJoin('c.categories', 'cat')
                ->andWhere('cat.code = :categoryCode')
                ->setParameter('categoryCode', $categoryCode)
            ;
        }

        return $qb->getQuery()->getResult();
    }

    public function getUsersByCourse(Course $course): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb
            ->select('DISTINCT user')
            ->from(User::class, 'user')
            ->innerJoin(CourseRelUser::class, 'courseRelUser', Join::ON, 'courseRelUser.user = user.id')
            ->where('courseRelUser.course = :course')
            ->setParameter('course', (int) $course->getId())
            ->orderBy('user.lastname', 'ASC')
            ->addOrderBy('user.firstname', 'ASC')
        ;

        $query = $qb->getQuery();

        return $query->getResult();
    }

    /**
     * Courses (not deleted) with the sessions they are used in, for the special documents export.
     * With $sessionIds the result is limited to those sessions and to the courses they contain
     * (what a session administrator manages); null means every course and every session.
     *
     * @param list<int>|null $sessionIds
     *
     * @return array<int, array{id: int, title: string, code: string, directory: string, sessions: array<int, string>}>
     */
    public function getCoursesWithSessionsForExport(?array $sessionIds = null): array
    {
        if (null !== $sessionIds && [] === $sessionIds) {
            return [];
        }

        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('c.id AS courseId', 'c.title AS courseTitle', 'c.code AS courseCode', 'c.directory AS courseDirectory')
            ->addSelect('s.id AS sessionId', 's.title AS sessionTitle')
            ->from(Course::class, 'c')
            ->leftJoin(SessionRelCourse::class, 'src', Join::ON, 'src.course = c')
            ->leftJoin('src.session', 's')
            ->where('c.deletedAt IS NULL')
            ->orderBy('c.title', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->addOrderBy('s.title', 'ASC')
        ;

        if (null !== $sessionIds) {
            $qb
                ->andWhere('s.id IN (:sessionIds)')
                ->setParameter('sessionIds', $sessionIds, ArrayParameterType::INTEGER)
            ;
        }

        $courses = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $courseId = (int) $row['courseId'];
            $courses[$courseId] ??= [
                'id' => $courseId,
                'title' => (string) $row['courseTitle'],
                'code' => (string) $row['courseCode'],
                'directory' => (string) ($row['courseDirectory'] ?? ''),
                'sessions' => [],
            ];
            if (null !== $row['sessionId']) {
                $courses[$courseId]['sessions'][(int) $row['sessionId']] = (string) $row['sessionTitle'];
            }
        }

        return $courses;
    }

    /**
     * Every course of the platform, without the deleted ones.
     *
     * @return list<array{id: int, title: string}> by title
     */
    public function getTitles(): array
    {
        return $this->createQueryBuilder('c')
            ->select('c.id', 'c.title')
            ->where('c.deletedAt IS NULL')
            ->orderBy('c.title')
            ->addOrderBy('c.id')
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * Courses whose visual code starts with the letters.
     *
     * @param int|null $accessUrlId null for the courses of every URL
     *
     * @return list<array{code: string, visual_code: string|null, title: string}> by visual code
     */
    public function getPickerRows(string $firstLetters, ?int $accessUrlId = null): array
    {
        $qb = $this->createQueryBuilder('c')
            ->select('c.code', 'c.visualCode AS visual_code', 'c.title')
            ->where('c.deletedAt IS NULL')
            ->andWhere('c.visualCode LIKE :letters')
            ->setParameter('letters', addcslashes($firstLetters, '%_\\').'%')
            ->orderBy('c.visualCode')
            ->addOrderBy('c.id')
        ;
        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelCourse::class, 'rel', Join::WITH, 'rel.course = c')
                ->andWhere('rel.url = :url')
                ->setParameter('url', $accessUrlId)
            ;
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * The users subscribed to the course (with this status, when given), selected by "id in the subscriptions" and
     * not by a DISTINCT join: a user subscribed twice shows once, and Oracle cannot take the DISTINCT of an entity
     * that has CLOB columns.
     */
    private function subscribedUsersQuery(Course $course, ?int $status): QueryBuilder
    {
        $subscriptions = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(subscription.user)')
            ->from(CourseRelUser::class, 'subscription')
            ->where('subscription.course = :course')
        ;
        if (null !== $status) {
            $subscriptions->andWhere('subscription.status = :status');
        }

        $queryBuilder = $this->getEntityManager()->createQueryBuilder()
            ->select('user')
            ->from(User::class, 'user')
            ->where('user.id IN ('.$subscriptions->getDQL().')')
            ->setParameter('course', (int) $course->getId())
        ;
        if (null !== $status) {
            $queryBuilder->setParameter('status', $status);
        }

        $queryBuilder->orderBy(Container::$container->get(NameConventionHelper::class)->isFirstNameFirst() ? 'user.firstname' : 'user.lastname', Criteria::ASC);

        return $queryBuilder;
    }
}
