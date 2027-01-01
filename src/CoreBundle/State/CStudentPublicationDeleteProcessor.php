<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

/**
 * @implements ProcessorInterface<CStudentPublication, void>
 */
final class CStudentPublicationDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
    ) {}

    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        if (!$data instanceof CStudentPublication) {
            return;
        }

        // The security expression only checks DELETE on the resource node, which is also granted to its creator:
        // a learner deleting their own submission follows the same rules as in the assignment controller.
        $this->assertLearnerCanDelete($data);

        $node = $data->hasResourceNode() ? $data->getResourceNode() : null;

        $this->em->beginTransaction();

        try {
            try {
                $this->em->refresh($data);
            } catch (Throwable) {
            }

            $this->em->remove($data);
            $this->em->flush();

            if ($node instanceof ResourceNode) {
                foreach ($node->getResourceLinks() as $link) {
                    $this->em->remove($link);
                }
                $this->em->flush();

                foreach ($node->getResourceFiles() as $file) {
                    $this->em->remove($file);
                }
                $this->em->flush();
            }

            $this->em->commit();
        } catch (Throwable $e) {
            $this->em->rollback();

            throw $e;
        }
    }

    private function assertLearnerCanDelete(CStudentPublication $submission): void
    {
        $user = $this->security->getUser();
        if ('file' !== $submission->getFiletype()
            || !$user instanceof User
            || $submission->getUser()->getId() !== $user->getId()
            || $this->security->isGranted('ROLE_CURRENT_COURSE_TEACHER')
            || $this->security->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER')
        ) {
            return;
        }

        // Without a course context the setting cannot be read, so the deletion is refused.
        if (1 !== (int) api_get_course_setting('student_delete_own_publication')
            || $submission->getQualificatorId() > 0
            || null !== $submission->getDateOfQualification()
        ) {
            throw new AccessDeniedHttpException('You are not allowed to delete this submission.');
        }
    }
}
