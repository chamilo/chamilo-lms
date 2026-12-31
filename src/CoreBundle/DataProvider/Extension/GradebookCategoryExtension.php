<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Lists only the gradebook categories the current user can read: the ones of the courses they teach
 * and of the courses, or sessions, they belong to. Keep in sync with GradebookCategoryVoter.
 */
final class GradebookCategoryExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private readonly Security $security,
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        if (GradebookCategory::class !== $resourceClass || $this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedException('Access Denied.');
        }

        $alias = $queryBuilder->getRootAliases()[0];

        $queryBuilder
            ->innerJoin("$alias.course", 'gcx_course')
            ->andWhere('gcx_course.visibility <> :gcx_hidden')
            ->andWhere(\sprintf(
                '(EXISTS (SELECT 1 FROM %1$s gcx_teacher WHERE gcx_teacher.course = %2$s.course AND gcx_teacher.user = :gcx_user AND gcx_teacher.status = :gcx_teacher_status)
                OR (%2$s.session IS NULL AND EXISTS (SELECT 1 FROM %1$s gcx_member WHERE gcx_member.course = %2$s.course AND gcx_member.user = :gcx_user) AND gcx_course.visibility <> :gcx_closed)
                OR (%2$s.session IS NOT NULL AND (
                    EXISTS (SELECT 1 FROM %3$s gcx_session_member WHERE gcx_session_member.session = %2$s.session AND gcx_session_member.course = %2$s.course AND gcx_session_member.user = :gcx_user AND (gcx_course.visibility <> :gcx_closed OR gcx_session_member.status = :gcx_course_coach))
                    OR EXISTS (SELECT 1 FROM %4$s gcx_coach WHERE gcx_coach.session = %2$s.session AND gcx_coach.user = :gcx_user AND gcx_coach.relationType = :gcx_coach_type)
                )))',
                CourseRelUser::class,
                $alias,
                SessionRelCourseRelUser::class,
                SessionRelUser::class,
            ))
            ->setParameter('gcx_user', (int) $user->getId())
            ->setParameter('gcx_teacher_status', CourseRelUser::TEACHER)
            ->setParameter('gcx_coach_type', Session::GENERAL_COACH)
            ->setParameter('gcx_closed', Course::CLOSED)
            ->setParameter('gcx_hidden', Course::HIDDEN)
            ->setParameter('gcx_course_coach', Session::COURSE_COACH)
        ;
    }
}
