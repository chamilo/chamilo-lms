<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseCatalogueHelper;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Guards course subscriptions on writing: only admins and teachers of the target course may choose the status
 * and relation type, and self-enrolment is bound by the course user limit.
 *
 * @implements ProcessorInterface<CourseRelUser, CourseRelUser|void>
 */
final class CourseRelUserStateProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ProcessorInterface $persistProcessor,
        private readonly CourseCatalogueHelper $courseCatalogueHelper,
        private readonly Security $security,
        private readonly UserHelper $userHelper,
        private readonly CourseHelper $courseHelper,
        private readonly ExtraFieldValuesRepository $extraFieldValuesRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): ?CourseRelUser
    {
        if (!$operation instanceof Post) {
            return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        }

        \assert($data instanceof CourseRelUser);

        if (!$this->security->isGranted('ROLE_ADMIN')
            && !$this->courseCatalogueHelper->isCourseInPublicCatalogue($data->getCourse())
        ) {
            throw new AccessDeniedHttpException('Course is not available in the public catalogue.');
        }

        $currentUser = $this->userHelper->getCurrent();
        $isAdmin = $this->security->isGranted('ROLE_ADMIN');
        $isPrivileged = $isAdmin
            || (null !== $currentUser && $data->getCourse()->hasUserAsTeacher($currentUser));

        if (!$isPrivileged) {
            $data->setStatus(CourseRelUser::STUDENT);
        } elseif (!\in_array($data->getStatus(), [CourseRelUser::STUDENT, CourseRelUser::TEACHER], true)) {
            $data->setStatus(CourseRelUser::STUDENT);
        }

        // Nobody but a platform admin may claim an HR-manager (or other) relation, which would also
        // escape the user limits below.
        if (!$isAdmin) {
            $data->setRelationType(0);
        }

        // Only a platform admin may push a course over its configured limits.
        if (!$isAdmin && CourseRelUser::STUDENT === $data->getStatus()) {
            if (!$this->courseHelper->getCourseSubscriptionLimitInfo($data->getCourse())['canSubscribe']) {
                throw new ConflictHttpException('The course user limit has been reached.');
            }
            if ($this->isFull((int) $data->getCourse()->getId())) {
                throw new ConflictHttpException('The maximum number of student has already been reached, it is not possible to subscribe more student.');
            }
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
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
            // HR manager relation (COURSE_RELATION_TYPE_RRHH)
            ->setParameter('relationType', 1)
            ->setParameter('deleted', User::SOFT_DELETED)
        ;
        if ($this->accessUrlHelper->isMultiple()) {
            $qb->innerJoin(AccessUrlRelUser::class, 'a', 'WITH', 'a.user = u AND a.url = :url')
                ->setParameter('url', (int) $this->accessUrlHelper->getCurrent()?->getId())
            ;
        }

        return (int) $qb->getQuery()->getSingleScalarResult() >= (int) $maxStudents;
    }
}
