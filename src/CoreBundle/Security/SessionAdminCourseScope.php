<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The courses a session admin manages: the courses of the sessions they are session admin of, or of
 * every session when the "manage all sessions" setting is on.
 */
final class SessionAdminCourseScope
{
    public function __construct(
        private readonly Security $security,
        private readonly SettingsManager $settingsManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    public function canManageCourse(User $user, Course $course): bool
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(sa_course.id)')
            ->from(Course::class, 'sa_course')
            ->where('sa_course.id = :sa_course_id')
            ->setParameter('sa_course_id', $course->getId())
        ;

        $condition = $this->condition($qb, 'sa_course', $user);

        return null !== $condition && (int) $qb->andWhere($condition)->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * DQL condition restricting a course expression to the courses the user manages as session admin,
     * or null when the user is not a session admin. The needed parameters are set on the query.
     */
    public function condition(QueryBuilder $qb, string $courseExpression, User $user): ?string
    {
        if (!$this->security->isGranted('ROLE_SESSION_MANAGER')) {
            return null;
        }

        $dql = \sprintf(
            'EXISTS (SELECT 1 FROM %s sa_src WHERE sa_src.course = %s',
            SessionRelCourse::class,
            $courseExpression,
        );

        if ('true' !== $this->settingsManager->getSetting('session.allow_session_admins_to_manage_all_sessions', true)) {
            $dql .= \sprintf(
                ' AND EXISTS (SELECT 1 FROM %s sa_sru WHERE sa_sru.session = sa_src.session AND sa_sru.user = :sa_user AND sa_sru.relationType = :sa_type)',
                SessionRelUser::class,
            );
            $qb->setParameter('sa_user', $user->getId());
            $qb->setParameter('sa_type', Session::SESSION_ADMIN);
        }

        $dql .= ')';

        if ($this->accessUrlHelper->isMultiple()) {
            $dql .= \sprintf(
                ' AND EXISTS (SELECT 1 FROM %s sa_url WHERE sa_url.course = %s AND sa_url.url = :sa_url_id)',
                AccessUrlRelCourse::class,
                $courseExpression,
            );
            $qb->setParameter('sa_url_id', $this->accessUrlHelper->getCurrent()?->getId());
        }

        return '('.$dql.')';
    }
}
