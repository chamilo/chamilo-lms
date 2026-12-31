<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSkills;
use Chamilo\CoreBundle\Service\Assignment\AssignmentWorkTime;
use Chamilo\CoreBundle\Service\Assignment\MobileAssignmentSubmissionAccess;
use Chamilo\CoreBundle\Service\Gradebook\GradebookLinkManager;
use Chamilo\CoreBundle\State\Gradebook\GradebookLinkResourceResolver;
use Chamilo\CourseBundle\Entity\CAssignment;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * @implements ProcessorInterface<CAssignment, void>
 */
final class CAssignmentDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GradebookLinkManager $gradebookLinkManager,
        private readonly CidReqHelper $cidReqHelper,
        private readonly MobileAssignmentSubmissionAccess $submissionAccess,
        private readonly UserHelper $userHelper,
        private readonly AssignmentSkills $assignmentSkills,
        private readonly AssignmentWorkTime $workTime,
    ) {}

    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        if (!$data instanceof CAssignment) {
            return;
        }

        $contextCourse = $this->cidReqHelper->getCourseEntity();
        if (null !== $contextCourse && !$this->submissionAccess->hasExactCourseSessionLink(
            $data,
            $contextCourse,
            $this->cidReqHelper->getSessionEntity(),
        )) {
            throw new AccessDeniedHttpException('The publication does not belong to the current course context.');
        }

        // The security expression only checks DELETE on the resource node, which
        // ResourceNodeVoter also grants the node's own creator -- a non-teacher student deleting
        // their own submission must still go through the same rules the legacy controller route
        // enforces for the same action (student_delete_own_publication, an already-reviewed
        // submission). A teacher is not subject to those student-only rules.
        $user = $this->userHelper->getCurrent();
        if ('file' === $data->getFiletype() && !$this->userHelper->isTeacherOfCurrentCourse()) {
            if (null === $user || null === $contextCourse) {
                throw new AccessDeniedHttpException('The publication does not belong to the current course context.');
            }

            $this->submissionAccess->assertCanDelete(
                $data,
                $user,
                $contextCourse,
                $this->cidReqHelper->getSessionEntity(),
            );
        }

        $node = $data->hasResourceNode() ? $data->getResourceNode() : null;
        $resourceLink = $data->getFirstResourceLink();
        $course = $resourceLink->getCourse();
        $publicationId = (int) ($data->getIid() ?? 0);

        $this->em->beginTransaction();

        try {
            try {
                $this->em->refresh($data);
            } catch (Throwable) {
            }

            if ('folder' === $data->getFiletype()
                && !$this->em->getRepository(CAssignment::class)->lockFolderForDeletion($publicationId)
            ) {
                throw new ConflictHttpException('This assignment has session copies or no longer exists. Remove the session copies before deleting the original.');
            }

            $this->workTime->removeWithSubmissions('folder' === $data->getFiletype() ? $data->getChildren() : [$data]);

            if ('folder' === $data->getFiletype()) {
                $this->assignmentSkills->removeAll($data);
            }

            if ($publicationId > 0) {
                $this->gradebookLinkManager->removeAllCourseLinks(
                    $course,
                    GradebookLinkResourceResolver::LINK_ASSIGNMENT,
                    $publicationId,
                );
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
}
