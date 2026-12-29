<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\TrackELogin;
use Chamilo\CoreBundle\Entity\User;
use DateTimeInterface;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Reads used by a few legacy admin pages (course edit, course/user imports, user export, data privacy list,
 * session overview) and by the zombie users report, written in DQL with bound parameters.
 */
final class AdminPageQueryHelper
{
    /**
     * course_rel_user.relation_type of a human resources manager.
     */
    private const RELATION_TYPE_RRHH = 1;

    /**
     * user.status of a teacher (COURSEMANAGER).
     */
    private const STATUS_TEACHER = 1;

    private const DATE_FORMAT = 'Y-m-d H:i:s';

    /**
     * Ids of the teachers of a course, ordered by name.
     *
     * @return list<int>
     */
    public static function getCourseTeacherIds(EntityManagerInterface $em, int $courseId, bool $firstNameFirst): array
    {
        $qb = $em->createQueryBuilder()
            ->select('u.id AS user_id')
            ->from(CourseRelUser::class, 'cu')
            ->innerJoin('cu.user', 'u')
            ->where('cu.status = :status')
            ->andWhere('IDENTITY(cu.course) = :courseId')
            ->setParameter('status', CourseRelUser::TEACHER)
            ->setParameter('courseId', $courseId)
        ;
        self::orderByName($qb, 'u', $firstNameFirst);

        return array_map(static fn (array $row): int => (int) $row['user_id'], $qb->getQuery()->getArrayResult());
    }

    /**
     * Users with the teacher status (optionally of one access URL), ordered by name.
     *
     * @return list<array{user_id: int, lastname: string, firstname: string}>
     */
    public static function getPlatformTeachers(EntityManagerInterface $em, ?int $accessUrlId, bool $firstNameFirst): array
    {
        $qb = $em->createQueryBuilder()
            ->select('u.id AS user_id', 'u.lastname', 'u.firstname')
            ->from(User::class, 'u')
            ->where('u.status = :status')
            ->setParameter('status', self::STATUS_TEACHER)
        ;
        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelUser::class, 'rel', 'WITH', 'rel.user = u')
                ->andWhere('IDENTITY(rel.url) = :urlId')
                ->setParameter('urlId', $accessUrlId)
            ;
        }
        self::orderByName($qb, 'u', $firstNameFirst);

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * Course enrolments excluding human resources managers, optionally scoped to an access URL.
     *
     * @return array<int, array{officialCode: string|null, firstname: string|null, lastname: string|null, email: string, course_status: int, user_id: int}>
     */
    public static function getUsersForCourseInformation(EntityManagerInterface $em, int $courseId, ?int $accessUrlId = null): array
    {
        $qb = $em->createQueryBuilder()
            ->select('u.officialCode', 'u.firstname', 'u.lastname', 'u.email', 'cu.status AS course_status', 'u.id AS user_id')
            ->from(CourseRelUser::class, 'cu')
            ->innerJoin('cu.user', 'u')
            ->where('IDENTITY(cu.course) = :courseId')
            ->andWhere('cu.relationType <> :rrhh')
            ->orderBy('u.id')
            ->setParameter('courseId', $courseId)
            ->setParameter('rrhh', self::RELATION_TYPE_RRHH)
        ;
        if (null !== $accessUrlId) {
            $qb->andWhere(
                'EXISTS (SELECT 1 FROM '.AccessUrlRelUser::class.' rel WHERE rel.user = u AND IDENTITY(rel.url) = :urlId)'
            )->setParameter('urlId', $accessUrlId);
        }

        return $qb->getQuery()->getArrayResult();
    }

    public static function getCourseTutorName(EntityManagerInterface $em, string $courseCode): ?string
    {
        $row = $em->createQueryBuilder()
            ->select('c.tutorName AS tutor_name')
            ->from(Course::class, 'c')
            ->where('c.code = :code')
            ->setParameter('code', $courseCode)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()
        ;

        return $row[0]['tutor_name'] ?? null;
    }

    public static function setAddTeachersToSessionsCourses(EntityManagerInterface $em, int $courseId, bool $value): void
    {
        $em->createQueryBuilder()
            ->update(Course::class, 'c')
            ->set('c.addTeachersToSessionsCourses', ':value')
            ->where('c.id = :id')
            ->setParameter('value', $value)
            ->setParameter('id', $courseId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Whether a course that is not deleted has this code.
     */
    public static function liveCourseCodeExists(EntityManagerInterface $em, string $courseCode): bool
    {
        $rows = $em->createQueryBuilder()
            ->select('c.id')
            ->from(Course::class, 'c')
            ->where('c.code = :code')
            ->andWhere('c.deletedAt IS NULL')
            ->setParameter('code', $courseCode)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()
        ;

        return [] !== $rows;
    }

    public static function getUserIdByEmail(EntityManagerInterface $em, string $email): ?int
    {
        $rows = $em->createQueryBuilder()
            ->select('u.id')
            ->from(User::class, 'u')
            ->where('u.email = :email')
            ->orderBy('u.id', 'ASC')
            ->setParameter('email', $email)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()
        ;

        return isset($rows[0]) ? (int) $rows[0]['id'] : null;
    }

    /**
     * Course subscriptions of a user, human resources manager relations left out: course id => course status.
     *
     * @return array<int, int>
     */
    public static function getUserCourseStatuses(EntityManagerInterface $em, int $userId): array
    {
        $rows = $em->createQueryBuilder()
            ->select('IDENTITY(cu.course) AS c_id', 'cu.status')
            ->from(CourseRelUser::class, 'cu')
            ->where('IDENTITY(cu.user) = :userId')
            ->andWhere('cu.relationType <> :rrhh')
            ->setParameter('userId', $userId)
            ->setParameter('rrhh', self::RELATION_TYPE_RRHH)
            ->getQuery()
            ->getArrayResult()
        ;

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['c_id']] = (int) $row['status'];
        }

        return $result;
    }

    /**
     * Courses that are not deleted (optionally of one access URL) ordered by visual code, for a select list.
     *
     * @return list<array{code: string, visual_code: string, title: string}>
     */
    public static function getCoursePickerList(EntityManagerInterface $em, ?int $accessUrlId): array
    {
        $qb = $em->createQueryBuilder()
            ->select('c.code', 'c.visualCode AS visual_code', 'c.title')
            ->from(Course::class, 'c')
            ->where('c.deletedAt IS NULL')
            ->orderBy('c.visualCode', 'ASC')
            ->addOrderBy('c.id', 'ASC')
        ;
        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelCourse::class, 'rel', 'WITH', 'rel.course = c')
                ->andWhere('IDENTITY(rel.url) = :urlId')
                ->setParameter('urlId', $accessUrlId)
            ;
        }

        return $qb->getQuery()->getArrayResult();
    }

    public static function countUsers(EntityManagerInterface $em): int
    {
        return (int) $em->createQueryBuilder()
            ->select('COUNT(u.id)')
            ->from(User::class, 'u')
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * Whether $userId is subscribed (session_rel_user) to at least one session that is itself registered on
     * $urlId (access_url_rel_session), for the session overview's "add user to this URL" action.
     */
    public static function userHasSessionInAccessUrl(EntityManagerInterface $em, int $userId, int $urlId): bool
    {
        $count = (int) $em->createQueryBuilder()
            ->select('COUNT(su.id)')
            ->from(SessionRelUser::class, 'su')
            ->innerJoin(AccessUrlRelSession::class, 'aurs', 'WITH', 'aurs.session = su.session')
            ->where('IDENTITY(su.user) = :userId')
            ->andWhere('IDENTITY(aurs.url) = :urlId')
            ->setParameter('userId', $userId)
            ->setParameter('urlId', $urlId)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return $count > 0;
    }

    /**
     * Users of a session (except human resources managers) with the access URL they are registered in, for the
     * session overview. A user with no URL has a null access_url_id; a user of several URLs only shows the
     * current one. Soft-deleted users are left out.
     *
     * @return list<array{user_id: int, lastname: string, firstname: string, username: string, access_url_id: int|null}>
     */
    public static function getSessionUsersWithAccessUrl(
        EntityManagerInterface $em,
        int $sessionId,
        int $currentUrlId,
        bool $onlyWithoutUrl,
        bool $firstNameFirst
    ): array {
        $qb = $em->createQueryBuilder()
            ->select('u.id AS user_id', 'u.lastname', 'u.firstname', 'u.username', 'IDENTITY(uu.url) AS access_url_id')
            ->from(SessionRelUser::class, 'su')
            ->innerJoin('su.user', 'u')
            ->leftJoin(AccessUrlRelUser::class, 'uu', 'WITH', 'uu.user = u')
            ->where('IDENTITY(su.session) = :sessionId')
            ->andWhere('su.relationType <> :drh')
            ->andWhere('u.active <> :softDeleted')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('drh', Session::DRH)
            ->setParameter('softDeleted', User::SOFT_DELETED)
        ;
        if ($onlyWithoutUrl) {
            $qb->andWhere('uu.id IS NULL');
        } else {
            $qb->andWhere('(IDENTITY(uu.url) = :urlId OR uu.id IS NULL)')
                ->setParameter('urlId', $currentUrlId)
            ;
        }
        self::orderByName($qb, 'u', $firstNameFirst);

        return array_map(static function (array $row): array {
            $row['user_id'] = (int) $row['user_id'];
            $row['access_url_id'] = null === $row['access_url_id'] ? null : (int) $row['access_url_id'];

            return $row;
        }, $qb->getQuery()->getArrayResult());
    }

    /**
     * Rows of the users export, ordered by last name and first name. Keys, in this order: UserId, LastName,
     * FirstName, Email, UserName, Password (only when $withPassword), Status, OfficialCode, RegistrationDate.
     *
     * $scope is one of:
     *  - ['course' => courseId]: users subscribed to the course, human resources managers left out;
     *  - ['session' => sessionId, 'course' => courseId]: users of the course inside the session;
     *  - ['session' => sessionId]: users of the session;
     *  - [] : every user.
     * $accessUrlId restricts the users to one access URL; $excludeSoftDeleted drops the deleted users.
     *
     * @param array{course?: int, session?: int} $scope
     *
     * @return list<array<string, mixed>>
     */
    public static function getUsersForExport(
        EntityManagerInterface $em,
        array $scope,
        bool $withPassword,
        bool $excludeSoftDeleted,
        ?int $accessUrlId
    ): array {
        $select = [
            'u.id AS UserId',
            'u.lastname AS LastName',
            'u.firstname AS FirstName',
            'u.email AS Email',
            'u.username AS UserName',
        ];
        if ($withPassword) {
            $select[] = 'u.password AS Password';
        }
        array_push($select, 'u.status AS Status', 'u.officialCode AS OfficialCode', 'u.createdAt AS RegistrationDate');

        $qb = $em->createQueryBuilder()->select($select)->from(User::class, 'u');

        if (isset($scope['session'], $scope['course'])) {
            $qb->innerJoin(SessionRelCourseRelUser::class, 'scu', 'WITH', 'scu.user = u')
                ->andWhere('IDENTITY(scu.course) = :courseId')
                ->andWhere('IDENTITY(scu.session) = :sessionId')
                ->setParameter('courseId', (int) $scope['course'])
                ->setParameter('sessionId', (int) $scope['session'])
            ;
        } elseif (isset($scope['course'])) {
            $qb->innerJoin(CourseRelUser::class, 'cu', 'WITH', 'cu.user = u')
                ->andWhere('IDENTITY(cu.course) = :courseId')
                ->andWhere('cu.relationType <> :rrhh')
                ->setParameter('courseId', (int) $scope['course'])
                ->setParameter('rrhh', self::RELATION_TYPE_RRHH)
            ;
        } elseif (isset($scope['session'])) {
            $qb->innerJoin(SessionRelUser::class, 'su', 'WITH', 'su.user = u')
                ->andWhere('IDENTITY(su.session) = :sessionId')
                ->setParameter('sessionId', (int) $scope['session'])
            ;
        }
        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelUser::class, 'rel', 'WITH', 'rel.user = u')
                ->andWhere('IDENTITY(rel.url) = :urlId')
                ->setParameter('urlId', $accessUrlId)
            ;
        }
        if ($excludeSoftDeleted) {
            $qb->andWhere('u.active <> :softDeleted')->setParameter('softDeleted', User::SOFT_DELETED);
        }
        $qb->orderBy('u.lastname', 'ASC')->addOrderBy('u.firstname', 'ASC')->addOrderBy('u.id', 'ASC');

        return array_map(static function (array $row): array {
            $row['RegistrationDate'] = self::formatDate($row['RegistrationDate']);

            return $row;
        }, $qb->getQuery()->getArrayResult());
    }

    /**
     * Users with a pending data privacy request (a "delete legal agreement" or "delete account" extra field value
     * set to 1) for the consent list. Criteria keys (all optional): keyword (free search); advanced (true to use
     * the field filters) with firstname, lastname, username, email, officialcode, status (a LIKE pattern, '' matches
     * nothing), admin, active, inactive; creator_id (int); access_url_id (int).
     *
     * Rows are numeric lists in the order of the legacy table: 0 id, 1 official code, 2 and 3 the two name
     * parts, 4 username, 5 email, 6 status, 7 active, 8 id, 9 created at, 10 expiration date, 11 request value id,
     * 12 extra field id, 13 extra field value update.
     *
     * @param array<string, mixed>  $criteria
     * @param array{0: int, 1: int} $extraFieldIds ids of the "delete legal" and "delete account" fields
     *
     * @return list<list<mixed>>
     */
    public static function getDataPrivacyRequests(
        EntityManagerInterface $em,
        array $criteria,
        array $extraFieldIds,
        bool $westernNameOrder,
        int $orderColumn,
        string $direction,
        int $from,
        int $limit
    ): array {
        $first = $westernNameOrder ? 'u.firstname' : 'u.lastname';
        $second = $westernNameOrder ? 'u.lastname' : 'u.firstname';

        $qb = self::dataPrivacyBase($em, $criteria, $extraFieldIds)
            ->select(
                'u.id',
                'u.officialCode',
                $first.' AS part1',
                $second.' AS part2',
                'u.username',
                'u.email',
                'u.status',
                'u.active',
                'u.createdAt AS created',
                'u.expirationDate AS expiration',
                'v.id AS requestId',
                'IDENTITY(v.field) AS fieldId',
                'v.updatedAt AS valueUpdated'
            )
        ;

        $orderMap = [
            0 => 'u.id',
            2 => 'u.officialCode',
            3 => $first,
            4 => $second,
            5 => 'u.username',
            6 => 'u.email',
            7 => 'u.status',
            8 => 'u.active',
            9 => 'u.createdAt',
            10 => 'IDENTITY(v.field)',
            11 => 'v.updatedAt',
        ];
        $qb->orderBy($orderMap[$orderColumn] ?? 'u.id', 'DESC' === $direction ? 'DESC' : 'ASC')
            ->addOrderBy('u.id', 'ASC')
            ->addOrderBy('v.id', 'ASC')
            ->setFirstResult(max(0, $from))
            ->setMaxResults(max(0, $limit))
        ;

        return array_map(static fn (array $row): array => [
            $row['id'],
            $row['officialCode'],
            $row['part1'],
            $row['part2'],
            $row['username'],
            $row['email'],
            $row['status'],
            $row['active'],
            $row['id'],
            self::formatDate($row['created']),
            self::formatDate($row['expiration']),
            $row['requestId'],
            $row['fieldId'],
            self::formatDate($row['valueUpdated']),
        ], $qb->getQuery()->getArrayResult());
    }

    /**
     * @param array<string, mixed>  $criteria      see getDataPrivacyRequests()
     * @param array{0: int, 1: int} $extraFieldIds
     */
    public static function countDataPrivacyRequests(EntityManagerInterface $em, array $criteria, array $extraFieldIds): int
    {
        return (int) self::dataPrivacyBase($em, $criteria, $extraFieldIds)
            ->select('COUNT(u.id)')
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * Users whose latest login is not after $ceiling, for the zombie users report. $column must be one of the
     * report columns (unknown ones sort by first name).
     *
     * @return list<array<string, mixed>> keys id, official_code, firstname, lastname, username, email, status,
     *                                    created_at, active, login_date
     */
    public static function getUsersLastLoggedBefore(
        EntityManagerInterface $em,
        DateTimeInterface $ceiling,
        bool $activeOnly,
        ?int $accessUrlId,
        string $column,
        string $direction,
        ?int $from,
        ?int $count
    ): array {
        $sortMap = [
            'id' => 'u.id',
            'official_code' => 'u.officialCode',
            'firstname' => 'u.firstname',
            'lastname' => 'u.lastname',
            'username' => 'u.username',
            'email' => 'u.email',
            'status' => 'u.status',
            'created_at' => 'u.createdAt',
            'active' => 'u.active',
            'login_date' => 'l.loginDate',
        ];

        $qb = $em->createQueryBuilder()
            ->select(
                'u.id',
                'u.officialCode AS official_code',
                'u.firstname',
                'u.lastname',
                'u.username',
                'u.email',
                'u.status',
                'u.createdAt AS created_at',
                'u.active',
                'l.loginDate AS login_date'
            )
            ->from(User::class, 'u')
            ->innerJoin(TrackELogin::class, 'l', 'WITH', 'l.user = u')
            ->where('l.loginDate = (SELECT MAX(a.loginDate) FROM '.TrackELogin::class.' a WHERE a.user = u)')
            ->andWhere('l.loginDate <= :ceiling')
            ->andWhere('u.active <> :softDeleted')
            ->setParameter('ceiling', $ceiling->format(self::DATE_FORMAT))
            ->setParameter('softDeleted', User::SOFT_DELETED)
        ;
        if ($activeOnly) {
            $qb->andWhere('u.active = 1');
        }
        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelUser::class, 'rel', 'WITH', 'rel.user = u')
                ->andWhere('IDENTITY(rel.url) = :urlId')
                ->setParameter('urlId', $accessUrlId)
            ;
        }
        $qb->orderBy($sortMap[$column] ?? 'u.firstname', 'ASC' === $direction ? 'ASC' : 'DESC')
            ->addOrderBy('u.id', 'ASC')
        ;
        if (null !== $from && null !== $count) {
            $qb->setFirstResult(max(0, $from))->setMaxResults(max(0, $count));
        }

        return array_map(static function (array $row): array {
            $row['created_at'] = self::formatDate($row['created_at']);
            $row['login_date'] = self::formatDate($row['login_date']);

            return $row;
        }, $qb->getQuery()->getArrayResult());
    }

    /**
     * @param array<string, mixed>  $criteria
     * @param array{0: int, 1: int} $extraFieldIds
     */
    private static function dataPrivacyBase(EntityManagerInterface $em, array $criteria, array $extraFieldIds): QueryBuilder
    {
        $qb = $em->createQueryBuilder()
            ->from(User::class, 'u')
            ->innerJoin(
                ExtraFieldValues::class,
                'v',
                'WITH',
                'v.itemId = u.id AND IDENTITY(v.field) IN (:fieldIds) AND v.fieldValue LIKE :one'
            )
            ->where('u.active <> :softDeleted')
            ->setParameter('fieldIds', array_map('intval', $extraFieldIds))
            ->setParameter('one', '1')
            ->setParameter('softDeleted', User::SOFT_DELETED)
        ;

        if (isset($criteria['access_url_id'])) {
            $qb->innerJoin(AccessUrlRelUser::class, 'rel', 'WITH', 'rel.user = u')
                ->andWhere('IDENTITY(rel.url) = :urlId')
                ->setParameter('urlId', (int) $criteria['access_url_id'])
            ;
        }
        if (!empty($criteria['exclusive_portal']) && isset($criteria['access_url_id'])) {
            $qb->andWhere('NOT EXISTS (SELECT other.id FROM '.AccessUrlRelUser::class.' other WHERE other.user = u AND IDENTITY(other.url) <> :urlId)');
        }
        if (isset($criteria['request_field_id'])) {
            $qb->andWhere('IDENTITY(v.field) = :requestFieldId')
                ->setParameter('requestFieldId', (int) $criteria['request_field_id'])
            ;
        }
        if (isset($criteria['creator_id'])) {
            $qb->andWhere('u.creatorId = :creatorId')->setParameter('creatorId', (int) $criteria['creator_id']);
        }

        if (isset($criteria['keyword']) && '' !== $criteria['keyword']) {
            $qb->andWhere(
                '(u.firstname LIKE :kw OR u.lastname LIKE :kw OR CONCAT(u.firstname, \' \', u.lastname) LIKE :kw'
                .' OR CONCAT(u.lastname, \' \', u.firstname) LIKE :kw OR u.username LIKE :kw'
                .' OR u.officialCode LIKE :kw OR u.email LIKE :kw)'
            )->setParameter('kw', '%'.$criteria['keyword'].'%');

            return $qb;
        }

        if (!empty($criteria['advanced'])) {
            $qb->andWhere('u.firstname LIKE :firstname')
                ->andWhere('u.lastname LIKE :lastname')
                ->andWhere('u.username LIKE :username')
                ->andWhere('u.email LIKE :email')
                ->setParameter('firstname', '%'.($criteria['firstname'] ?? '').'%')
                ->setParameter('lastname', '%'.($criteria['lastname'] ?? '').'%')
                ->setParameter('username', '%'.($criteria['username'] ?? '').'%')
                ->setParameter('email', '%'.($criteria['email'] ?? '').'%')
            ;
            // An empty status means any status: "LIKE ''" would match nothing.
            if ('' !== (string) ($criteria['status'] ?? '')) {
                // PostgreSQL has no LIKE on a number: the status is compared as text there.
                $statusExpression = $qb->getEntityManager()->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform ? "CONCAT(u.status, '')" : 'u.status';
                $qb->andWhere($statusExpression.' LIKE :status')->setParameter('status', (string) $criteria['status']);
            }
            if (!empty($criteria['officialcode'])) {
                $qb->andWhere('u.officialCode LIKE :officialcode')
                    ->setParameter('officialcode', '%'.$criteria['officialcode'].'%')
                ;
            }
            if (!empty($criteria['admin'])) {
                $qb->andWhere('(u.roles LIKE :roleAdmin OR u.roles LIKE :roleGlobalAdmin)')
                    ->setParameter('roleAdmin', '%ROLE_ADMIN%')
                    ->setParameter('roleGlobalAdmin', '%ROLE_GLOBAL_ADMIN%')
                ;
            }
            if (!empty($criteria['active']) && empty($criteria['inactive'])) {
                $qb->andWhere('u.active = 1');
            } elseif (!empty($criteria['inactive']) && empty($criteria['active'])) {
                $qb->andWhere('u.active = 0');
            }
        }

        return $qb;
    }

    private static function orderByName(QueryBuilder $qb, string $alias, bool $firstNameFirst): void
    {
        if ($firstNameFirst) {
            $qb->orderBy($alias.'.firstname', 'ASC')->addOrderBy($alias.'.lastname', 'ASC');
        } else {
            $qb->orderBy($alias.'.lastname', 'ASC')->addOrderBy($alias.'.firstname', 'ASC');
        }
        $qb->addOrderBy($alias.'.id', 'ASC');
    }

    private static function formatDate(mixed $value): mixed
    {
        return $value instanceof DateTimeInterface ? $value->format(self::DATE_FORMAT) : $value;
    }
}
