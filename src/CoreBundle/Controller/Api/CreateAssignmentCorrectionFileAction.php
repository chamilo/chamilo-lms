<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Service\Assignment\AssignmentScoreLock;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentCorrection;
use Chamilo\CourseBundle\Repository\CAssignmentCorrectionRepository;
use Chamilo\CourseBundle\Repository\CAssignmentRepository;
use DateTime;
use Doctrine\ORM\EntityManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class CreateAssignmentCorrectionFileAction extends BaseResourceFileAction
{
    public function __invoke(
        Request $request,
        CAssignmentCorrectionRepository $correctionRepo,
        CAssignmentRepository $publicationRepo,
        EntityManager $em,
        KernelInterface $kernel,
        TranslatorInterface $translator,
        CidReqHelper $cidReqHelper,
        Security $security,
        AssignmentScoreLock $scoreLock
    ): CAssignmentCorrection {
        $submissionId = (int) $request->request->get('submissionId');

        if (!$submissionId) {
            throw new NotFoundHttpException('submissionId is required');
        }

        $submission = $publicationRepo->find($submissionId);

        if (!$submission instanceof CAssignment) {
            throw new NotFoundHttpException('Assignment not found');
        }

        // Object-level authorization on the TARGET submission: the caller must be allowed
        // to edit this submission's course resource, not merely hold a teacher role in some
        // other course. Checked before any file handling to prevent cross-course tampering.
        if (!$security->isGranted(ResourceNodeVoter::EDIT, $submission->getResourceNode())) {
            throw new AccessDeniedHttpException('Not allowed to grade this submission.');
        }
        if ($scoreLock->isLocked($submission->getQualification())) {
            throw new AccessDeniedHttpException('The correction of this submission can no longer be changed.');
        }

        $fileExistsOption = $request->request->get('fileExistsOption', 'rename');

        $correction = new CAssignmentCorrection();

        $result = $this->handleCreateFileRequest(
            $correction,
            $correctionRepo,
            $request,
            $em,
            $cidReqHelper,
            $fileExistsOption,
            $translator,
            // The correction is reached through its submission; the body must not bind it elsewhere.
            resourceLinkListOverride: []
        );

        $correction->setTitle($result['title']);

        // A correction attachment must not overwrite the student's submitted HTML or score.
        $submission->setDateOfQualification(new DateTime());
        $submission->setAccepted(true);

        $submission->setExtensions($correction->getTitle());

        $em->persist($submission);
        $em->flush();

        return $correction;
    }
}
