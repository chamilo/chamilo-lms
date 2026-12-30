<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Helpers\CourseUserLimitHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Service\Enrollment\CourseSubscriptionWriter;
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
 *   (including a teacher subscribing someone else), matching CourseSubscriptionWriter::subscribe().
 *
 * @implements ProcessorInterface<CourseRelUser, CourseRelUser|void>
 */
final class CourseRelUserStateProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ProcessorInterface $persistProcessor,
        private readonly UserHelper $userHelper,
        private readonly CourseUserLimitHelper $courseUserLimitHelper,
        private readonly CourseSubscriptionWriter $courseSubscriptionWriter,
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
            // subscribing someone else is checked too, matching CourseSubscriptionWriter::subscribe().
            if (!$isAdmin && CourseRelUser::STUDENT === $data->getStatus()) {
                $courseId = (int) $data->getCourse()->getId();
                if ($this->courseUserLimitHelper->wouldExceed($courseId, [(int) $data->getUser()->getId()])) {
                    throw new ConflictHttpException($this->courseUserLimitHelper->getExceededMessage($courseId));
                }
                if ($this->courseSubscriptionWriter->isFull($courseId)) {
                    throw new ConflictHttpException('The maximum number of student has already been reached, it is not possible to subscribe more student.');
                }
            }
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
