<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Doctrine\Orm\Extension\FilterExtension;
use ApiPlatform\Doctrine\Orm\Extension\OrderExtension;
use ApiPlatform\Doctrine\Orm\Extension\PaginationExtension;
use ApiPlatform\Doctrine\Orm\Extension\QueryResultCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\State\CollectionProvider;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Exception\NotAllowedException;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\CourseRelUserRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CoreBundle\Security\SessionAdminCourseScope;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * @template-implements ProviderInterface<CourseRelUser>
 */
final class CourseRelUserCollectionStateProvider implements ProviderInterface
{
    private array $extensions;

    public function __construct(
        private readonly CollectionProvider $collectionProvider,
        private readonly CourseRelUserRepository $courseRelUserRepository,
        private readonly UserHelper $userHelper,
        private readonly Security $security,
        private readonly CourseRepository $courseRepo,
        private readonly SessionAdminCourseScope $sessionAdminScope,
        private readonly AccessUrlHelper $accessUrlHelper,
        FilterExtension $filterExtension,
        OrderExtension $orderExtension,
        PaginationExtension $paginationExtension,
    ) {
        $this->extensions = [$filterExtension, $orderExtension, $paginationExtension];
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array|object|null
    {
        if (!$operation instanceof GetCollection) {
            return $this->collectionProvider->provide($operation, $uriVariables, $context);
        }

        // Privileged roles: return the full collection with all API Platform filters applied.
        if (
            $this->security->isGranted('ROLE_ADMIN')
            || $this->security->isGranted('ROLE_SUPER_ADMIN')
            || $this->security->isGranted('ROLE_GLOBAL_ADMIN')
        ) {
            return $this->collectionProvider->provide($operation, $uriVariables, $context);
        }

        // Students and other authenticated users: restrict to their own subscriptions.
        $currentUser = $this->userHelper->getCurrent();

        if (!$currentUser instanceof User) {
            throw new AccessDeniedException('User not authenticated.');
        }

        // The filter accepts one or several courses, as ids or as IRIs.
        foreach (array_filter((array) ($context['filters']['course'] ?? [])) as $courseFilter) {
            $course = $this->courseRepo->find((int) basename((string) $courseFilter));

            if (!$this->security->isGranted(CourseVoter::VIEW, $course)
                && !($course instanceof Course && $this->sessionAdminScope->canManageCourse($currentUser, $course))
            ) {
                throw new AccessDeniedException();
            }
        }

        $qb = $this->courseRelUserRepository->createQueryBuilder('cru');
        $lockedCourseIds = $this->getLockedCourseIds($currentUser);
        // A course that the user cannot enter (hidden, closed for a learner, or locked by its prerequisites) shows only
        // their own subscription.
        $member = $qb->expr()->exists(
            'SELECT 1 FROM '.CourseRelUser::class.' my_cru
             INNER JOIN my_cru.course my_course
             WHERE my_cru.course = cru.course
               AND my_cru.user = :currentUser
               AND (cru.user = :currentUser
                   OR (my_course.visibility <> :hidden
                       AND (my_course.visibility <> :closed OR my_cru.status = :teacherStatus)'
            .([] !== $lockedCourseIds ? ' AND my_course.id NOT IN (:lockedCourseIds)' : '').'))'
        );
        $managed = $this->sessionAdminScope->condition($qb, 'cru.course', $currentUser);
        $qb
            ->andWhere(null !== $managed ? $qb->expr()->orX($member, $managed) : $member)
            ->setParameter('currentUser', (int) $currentUser->getId())
            ->setParameter('hidden', Course::HIDDEN)
            ->setParameter('closed', Course::CLOSED)
            ->setParameter('teacherStatus', CourseRelUser::TEACHER)
        ;
        if ([] !== $lockedCourseIds) {
            $qb->setParameter('lockedCourseIds', $lockedCourseIds);
        }

        if ($this->accessUrlHelper->isMultiple()) {
            $qb
                ->andWhere('EXISTS (SELECT 1 FROM '.AccessUrlRelCourse::class.' url_course
                    WHERE url_course.course = cru.course AND url_course.url = :currentUrl)')
                ->setParameter('currentUrl', (int) $this->accessUrlHelper->getCurrent()?->getId())
            ;
        }

        $queryNameGenerator = new QueryNameGenerator();
        $items = [];

        foreach ($this->extensions as $extension) {
            $extension->applyToCollection($qb, $queryNameGenerator, CourseRelUser::class, $operation, $context);

            if (
                $extension instanceof QueryResultCollectionExtensionInterface
                && $extension->supportsResult(CourseRelUser::class, $operation, $context)
            ) {
                $items = $extension->getResult($qb, CourseRelUser::class, $operation, $context);
            }
        }

        return [] !== $items ? $items : $qb->getQuery()->getResult();
    }

    /**
     * The courses of the user that the course voter refuses because of their prerequisites. Only the courses that
     * belong to a sequence can be locked, so the voter runs for these ones only.
     *
     * @return list<int>
     */
    private function getLockedCourseIds(User $user): array
    {
        /** @var Course[] $courses */
        $courses = $this->courseRepo->createQueryBuilder('c')
            ->innerJoin('c.users', 'cru')
            ->where('cru.user = :user')
            ->andWhere('EXISTS (SELECT 1 FROM '.SequenceResource::class.' sr WHERE sr.resourceId = c.id AND sr.type = :courseType)')
            ->setParameter('user', (int) $user->getId())
            ->setParameter('courseType', SequenceResource::COURSE_TYPE)
            ->getQuery()
            ->getResult()
        ;

        $lockedCourseIds = [];
        foreach ($courses as $course) {
            try {
                $canEnter = $this->security->isGranted(CourseVoter::VIEW, $course);
            } catch (NotAllowedException) {
                $canEnter = false;
            }

            if (!$canEnter) {
                $lockedCourseIds[] = (int) $course->getId();
            }
        }

        return $lockedCourseIds;
    }
}
