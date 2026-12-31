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
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Guards course subscriptions on writing:
 * - Rejects duplicate subscriptions of the same user to the same course;
 * - Forces a safe status — only admins and teachers of the target course may assign a status other
 *   than STUDENT (e.g., enrol someone as a teacher); any other user, typically self-enrolling from
 *   the course catalogue, is always persisted as a student regardless of the status in the body;
 * - Forces a safe relation type for every caller who is not a platform admin, so neither a
 *   self-enrolling user nor a teacher subscribing someone else can claim an HR-manager (or other
 *   non-default) relation type — which would otherwise also dodge the user-limit check below, since
 *   HR-manager relations do not count towards it;
 * - Enforces the course's user-limit setting for every caller who is not a platform admin
 *   (including a teacher subscribing someone else), matching CourseManager::subscribeUser().
 *
 * @implements ProcessorInterface<CourseRelUser, CourseRelUser|void>
 */
final class CourseRelUserStateProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ProcessorInterface $persistProcessor,
        private readonly UserHelper $userHelper,
        private readonly CourseHelper $courseHelper,
        private readonly ExtraFieldValuesRepository $extraFieldValuesRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): ?CourseRelUser
    {
        if ($operation instanceof Post) {
            \assert($data instanceof CourseRelUser);

            if ($data->getCourse()->hasSubscriptionByUser($data->getUser())) {
                throw new ConflictHttpException('User is already subscribed to this course.');
            }

            $currentUser = $this->userHelper->getCurrent();
            $isAdmin = $this->userHelper->isPlatformAdmin();
            $isPrivileged = $isAdmin
                || (null !== $currentUser && $data->getCourse()->hasUserAsTeacher($currentUser));

            if (!$isPrivileged) {
                $data->setStatus(CourseRelUser::STUDENT);
            } elseif (!\in_array($data->getStatus(), [CourseRelUser::STUDENT, CourseRelUser::TEACHER], true)) {
                $data->setStatus(CourseRelUser::STUDENT);
            }

            if (!$isAdmin) {
                $data->setRelationType(0);
            }

            // Only a platform admin may push a course over its configured user limit — a teacher
            // subscribing someone else is checked too, matching CourseManager::subscribeUser().
            if (!$isAdmin && CourseRelUser::STUDENT === $data->getStatus()) {
                $courseId = (int) $data->getCourse()->getId();
                $limitInfo = $this->courseHelper->getCourseSubscriptionLimitInfo($data->getCourse(), 1);
                if (!(bool) $limitInfo['canSubscribe']) {
                    throw new ConflictHttpException((string) $limitInfo['subscriptionLimitTooltip']);
                }
                if ($this->isFull($courseId)) {
                    throw new ConflictHttpException('The maximum number of student has already been reached, it is not possible to subscribe more student.');
                }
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
