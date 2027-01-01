<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class TrackEExerciseExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private readonly Security $security
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        if (TrackEExercise::class !== $resourceClass) {
            return;
        }

        if ($this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];

        /** @var User|null $user */
        $user = $this->security->getUser();

        if (!$user) {
            throw new AccessDeniedException();
        }

        $teacherExistsDql = \sprintf(
            'SELECT 1 FROM %1$s cru WHERE cru.course = %2$s.course AND cru.user = :current_user AND cru.status = :teacher_status',
            CourseRelUser::class,
            $alias
        );

        $coachExistsDql = \sprintf(
            'SELECT 1 FROM %1$s srcru WHERE srcru.course = %2$s.course AND srcru.session = %2$s.session AND srcru.user = :current_user AND srcru.status = :coach_status',
            SessionRelCourseRelUser::class,
            $alias
        );

        // Everyone else than an admin only lists his own attempts and those of the courses he teaches or coaches.
        $queryBuilder
            ->andWhere(
                $queryBuilder->expr()->orX(
                    "$alias.user = :current_user",
                    $queryBuilder->expr()->exists($teacherExistsDql),
                    $queryBuilder->expr()->exists($coachExistsDql),
                )
            )
            ->setParameter('current_user', $user->getId(), Types::INTEGER)
            ->setParameter('teacher_status', CourseRelUser::TEACHER, Types::INTEGER)
            ->setParameter('coach_status', Session::COURSE_COACH, Types::INTEGER)
        ;
    }
}
