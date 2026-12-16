<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\Tag;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Generator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class UserExportService
{
    public const array COLUMNS = [
        'UserId', 'LastName', 'FirstName', 'Email', 'UserName', 'AuthSource',
        'Status', 'OfficialCode', 'PhoneNumber', 'RegistrationDate', 'Active', 'ExpiryDate',
    ];

    // CourseRelUser.relationType uses 1 for HR managers (legacy COURSE_RELATION_TYPE_HRM).
    private const int HR_RELATION = 1;

    public function __construct(
        private EntityManagerInterface $em
    ) {}

    /**
     * @return array{courses: list<array{id: int, label: string}>, sessionCourses: list<array{courseId: int, sessionId: int, label: string}>}
     */
    public function options(?int $portalId): array
    {
        $courses = $this->courses($portalId)
            ->select('c.id AS id', 'c.visualCode AS code', 'c.title AS title')
            ->orderBy('c.visualCode', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()->getArrayResult()
        ;
        $sessionCourses = $this->sessionCourses($portalId)
            ->select('c.id AS courseId', 's.id AS sessionId', 'c.visualCode AS code', 'c.title AS title', 's.title AS sessionTitle')
            ->orderBy('s.title', 'ASC')
            ->addOrderBy('c.visualCode', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()->getArrayResult()
        ;

        return [
            'courses' => array_values(array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => $row['code'].' - '.$row['title'],
            ], $courses)),
            'sessionCourses' => array_values(array_map(static fn (array $row): array => [
                'courseId' => (int) $row['courseId'],
                'sessionId' => (int) $row['sessionId'],
                'label' => $row['code'].' - '.$row['title'].' ('.$row['sessionTitle'].')',
            ], $sessionCourses)),
        ];
    }

    public function assertScope(?int $portalId, int $courseId, int $sessionId): void
    {
        if (0 === $courseId) {
            return;
        }

        $qb = $sessionId > 0 ? $this->sessionCourses($portalId) : $this->courses($portalId);
        $qb->select('COUNT(c.id)')->andWhere('c.id = :course')->setParameter('course', $courseId);
        if ($sessionId > 0) {
            $qb->andWhere('s.id = :session')->setParameter('session', $sessionId);
        }
        if (0 === (int) $qb->getQuery()->getSingleScalarResult()) {
            throw new NotFoundHttpException('Course or session not found.');
        }
    }

    /**
     * @return list<ExtraField>
     */
    public function fields(): array
    {
        $fields = $this->em->getRepository(ExtraField::class)->findBy([
            'itemType' => ExtraField::USER_FIELD_TYPE,
            'visibleToSelf' => true,
        ], ['fieldOrder' => 'ASC', 'id' => 'ASC']);
        $seen = array_fill_keys(array_map('strtolower', [...self::COLUMNS, 'LastLogin', 'Password']), true);
        $result = [];
        foreach ($fields as $field) {
            $key = strtolower($field->getVariable());
            // Reserve canonical and optional columns to prevent ambiguous headers.
            if ('' !== $key && !isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $field;
            }
        }

        return $result;
    }

    /**
     * @param list<ExtraField> $fields
     *
     * @return list<string>
     */
    public function columns(array $fields, bool $includeLastLogin = false): array
    {
        $columns = self::COLUMNS;
        if ($includeLastLogin) {
            $columns[] = 'LastLogin';
        }

        return [...$columns, ...array_map(static fn (ExtraField $field): string => $field->getVariable(), $fields)];
    }

    /**
     * @param list<ExtraField> $fields
     *
     * @return Generator<int, list<string|int>>
     */
    public function rows(AccessUrl $url, ?int $portalId, int $courseId, int $sessionId, array $fields, bool $includeLastLogin = false): Generator
    {
        $qb = $this->em->createQueryBuilder()->select('u')->from(User::class, 'u')
            ->andWhere('u.status NOT IN (:systemStatuses)')
            ->setParameter('systemStatuses', [User::ANONYMOUS, User::ROLE_FALLBACK])
            ->orderBy('u.lastname', 'ASC')->addOrderBy('u.firstname', 'ASC')->addOrderBy('u.id', 'ASC')
        ;
        if (null !== $portalId) {
            $qb->innerJoin('u.portals', 'p')->andWhere('p.url = :portal')->setParameter('portal', $portalId);
        }
        if ($sessionId > 0 && 0 === $courseId) {
            // Whole-session export includes the session-level relations, not just course learners.
            $qb->innerJoin(SessionRelUser::class, 'r', 'WITH', 'r.user = u')
                ->andWhere('r.session = :session AND u.active <> :softDeleted')
                ->setParameter('session', $sessionId)->setParameter('softDeleted', User::SOFT_DELETED)
            ;
        } elseif ($sessionId > 0) {
            $qb->innerJoin(SessionRelCourseRelUser::class, 'r', 'WITH', 'r.user = u')
                ->andWhere('r.course = :course AND r.session = :session')
                ->setParameter('course', $courseId)->setParameter('session', $sessionId)
            ;
        } elseif ($courseId > 0) {
            $qb->innerJoin(CourseRelUser::class, 'r', 'WITH', 'r.user = u')
                ->andWhere('r.course = :course AND r.relationType <> :hr')
                ->setParameter('course', $courseId)->setParameter('hr', self::HR_RELATION)
            ;
        }
        $qb->distinct();
        $fieldIds = array_map(static fn (ExtraField $field): int => (int) $field->getId(), $fields);
        foreach ($qb->getQuery()->toIterable() as $user) {
            if (!$user instanceof User) {
                continue;
            }
            $id = (int) $user->getId();
            $row = [
                $id,
                (string) $user->getLastname(),
                (string) $user->getFirstname(),
                $user->getEmail(),
                $user->getUsername(),
                implode(', ', $user->getAuthSourcesAuthentications($url)),
                $user->getStatus(),
                (string) $user->getOfficialCode(),
                (string) $user->getPhone(),
                $user->getCreatedAt()?->format('Y-m-d H:i:s') ?? '',
                $user->getActive(),
                $user->getExpirationDate()?->format('Y-m-d H:i:s') ?? '',
            ];
            if ($includeLastLogin) {
                $row[] = $user->getLastLogin()?->format('Y-m-d H:i:s') ?? '';
            }
            if ([] !== $fields) {
                $values = $this->extraValues($id, $fieldIds);
                $tags = $this->tags($id, $fieldIds);
                foreach ($fields as $field) {
                    $fieldId = (int) $field->getId();
                    $row[] = ExtraField::FIELD_TYPE_TAG === $field->getValueType()
                        ? implode(', ', $tags[$fieldId] ?? [])
                        : (string) (\array_key_exists($fieldId, $values) ? $values[$fieldId] : $field->getDefaultValue());
                }
            }

            yield $row;
        }
    }

    private function courses(?int $portalId): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->from(Course::class, 'c')->andWhere('c.deletedAt IS NULL');
        if (null !== $portalId) {
            $qb->innerJoin(AccessUrlRelCourse::class, 'cp', 'WITH', 'cp.course = c AND cp.url = :portal')
                ->setParameter('portal', $portalId)
            ;
        }

        return $qb;
    }

    private function sessionCourses(?int $portalId): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->from(SessionRelCourse::class, 'sc')
            ->innerJoin('sc.course', 'c')->innerJoin('sc.session', 's')->andWhere('c.deletedAt IS NULL')
        ;
        if (null !== $portalId) {
            $qb->innerJoin(AccessUrlRelCourse::class, 'cp', 'WITH', 'cp.course = c AND cp.url = :portal')
                ->innerJoin(AccessUrlRelSession::class, 'sp', 'WITH', 'sp.session = s AND sp.url = :portal')
                ->setParameter('portal', $portalId)
            ;
        }

        return $qb;
    }

    /**
     * @param list<int> $fieldIds
     *
     * @return array<int, string|null>
     */
    private function extraValues(int $userId, array $fieldIds): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(v.field) AS fieldId', 'v.fieldValue AS value')
            ->from(ExtraFieldValues::class, 'v')
            ->where('v.itemId = :user AND v.field IN (:fields)')
            ->setParameter('user', $userId)->setParameter('fields', $fieldIds)
            ->orderBy('v.id', 'ASC')->getQuery()->getArrayResult()
        ;
        $values = [];
        foreach ($rows as $row) {
            $fieldId = (int) $row['fieldId'];
            if (!\array_key_exists($fieldId, $values)) {
                $values[$fieldId] = $row['value'];
            }
        }

        return $values;
    }

    /**
     * @param list<int> $fieldIds
     *
     * @return array<int, list<string>>
     */
    private function tags(int $userId, array $fieldIds): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(t.field) AS fieldId', 't.tag AS tag')
            ->from(Tag::class, 't')->innerJoin('t.userRelTags', 'r')
            ->where('r.user = :user AND t.field IN (:fields)')
            ->setParameter('user', $userId)->setParameter('fields', $fieldIds)
            ->orderBy('t.tag', 'ASC')->distinct()->getQuery()->getArrayResult()
        ;
        $tags = [];
        foreach ($rows as $row) {
            $tags[(int) $row['fieldId']][] = (string) $row['tag'];
        }

        return $tags;
    }
}
