<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;

/**
 * The users of a course, or of a course in a session: those of the current URL when the platform has several, without
 * the deleted ones nor the human resources managers of the course.
 */
final class CourseUserListHelper
{
    private const int RELATION_TYPE_HRM = 1;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly NameConventionHelper $nameConventionHelper,
    ) {}

    /**
     * @param int|null  $status CourseRelUser::STUDENT or TEACHER, or Session::STUDENT or COURSE_COACH in a session
     * @param bool|null $active null for the active and the inactive users
     *
     * @return array<int, array{
     *     user_id: int,
     *     username: string,
     *     firstname: string|null,
     *     lastname: string|null,
     *     email: string|null,
     *     official_code: string|null,
     *     status: int,
     *     is_tutor: bool,
     *     legal_agreement: int
     * }> by user id, in the order of the names in the current language
     */
    public function getRows(Course $course, ?Session $session = null, ?int $status = null, ?bool $active = null): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select(
                'u.id AS user_id',
                'u.username',
                'u.firstname',
                'u.lastname',
                'u.email',
                'u.officialCode AS official_code',
                'u.status',
                'r.legalAgreement AS legal_agreement'
            )
            ->from(null === $session ? CourseRelUser::class : SessionRelCourseRelUser::class, 'r')
            ->innerJoin('r.user', 'u')
            ->where('r.course = :course')
            ->andWhere('u.active <> :deleted')
            ->setParameter('course', $course->getId())
            ->setParameter('deleted', User::SOFT_DELETED)
        ;
        if (null === $session) {
            $qb->addSelect('r.tutor AS is_tutor')
                ->andWhere('r.relationType <> :relationType')
                ->setParameter('relationType', self::RELATION_TYPE_HRM)
            ;
        } else {
            $qb->andWhere('r.session = :session')->setParameter('session', $session->getId());
        }
        if (null !== $status) {
            $qb->andWhere('r.status = :status')->setParameter('status', $status);
        }
        if (null !== $active) {
            $qb->andWhere('u.active = :active')->setParameter('active', (int) $active);
        }
        if ($this->accessUrlHelper->isMultiple()) {
            $qb->innerJoin(AccessUrlRelUser::class, 'a', Join::WITH, 'a.user = u AND a.url = :url')
                ->setParameter('url', $this->accessUrlHelper->getCurrentId())
            ;
        }
        $names = $this->nameConventionHelper->isFirstNameFirst()
            ? ['u.firstname', 'u.lastname']
            : ['u.lastname', 'u.firstname'];
        $qb->orderBy($names[0])->addOrderBy($names[1])->addOrderBy('u.id');

        $rows = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $row['is_tutor'] = (bool) ($row['is_tutor'] ?? false);
            $row['legal_agreement'] = (int) $row['legal_agreement'];
            $rows[(int) $row['user_id']] = $row;
        }

        return $rows;
    }
}
