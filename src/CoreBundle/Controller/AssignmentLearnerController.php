<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdfHttpClient;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\ResourceHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Service\Assignment\AssignmentWorkTime;
use Chamilo\CoreBundle\Service\Gradebook\GradebookLinkManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Repository\CAssignmentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Mpdf\Output\Destination;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;
use ZipArchive;

use const DATE_ATOM;
use const PATHINFO_EXTENSION;
use const PATHINFO_FILENAME;

/**
 * What one learner handed in, in all the assignments of a course or session: for its teachers.
 */
#[IsGranted('ROLE_USER')]
#[Route('/assignments/learners/{userId}', requirements: ['userId' => '\d+'], priority: 1)]
final class AssignmentLearnerController extends BaseController
{
    private const int GRADEBOOK_LINK_TYPE = 3;

    public function __construct(
        private readonly CAssignmentRepository $assignmentRepository,
        private readonly UserRepository $userRepository,
        private readonly CidReqHelper $cidReqHelper,
        private readonly UserHelper $userHelper,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly GradebookLinkManager $gradebookLinkManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly AssignmentWorkTime $workTime,
        #[Autowire('%kernel.cache_dir%')]
        private readonly string $cacheDir,
    ) {}

    #[Route('', name: 'chamilo_core_assignment_learner', methods: ['GET'])]
    public function list(int $userId): JsonResponse
    {
        $learner = $this->getLearner($userId);
        $items = [];
        foreach ($this->findSubmissions($learner) as $submission) {
            $assignment = $submission->getPublicationParent();
            $items[] = [
                'id' => $submission->getIid(),
                'title' => $submission->getTitle(),
                'assignmentId' => $assignment?->getIid(),
                'assignmentTitle' => $assignment?->getTitle(),
                'sentDate' => $submission->getSentDate()?->format(DATE_ATOM),
                'deadline' => $assignment?->getAssignment()?->getExpiresOn()?->format(DATE_ATOM),
                'score' => $submission->getQualificatorId() > 0 || 0.0 !== $submission->getQualification() ? $submission->getQualification() : null,
                'maximumScore' => $assignment?->getQualification(),
                'hasFile' => true === $submission->getResourceNode()?->hasResourceFile(),
            ];
        }

        return $this->json([
            'learner' => ['id' => $learner->getId(), 'fullName' => $this->nameConventionHelper->getPersonName($learner)],
            'items' => $items,
        ]);
    }

    #[Route('/export.pdf', name: 'chamilo_core_assignment_learner_pdf', methods: ['GET'])]
    public function pdf(int $userId): Response
    {
        $learner = $this->getLearner($userId);
        $name = $this->nameConventionHelper->getPersonName($learner);
        $mpdf = new SafeMpdf(['tempDir' => $this->cacheDir.'/mpdf/'], SafeMpdfHttpClient::container());
        $mpdf->WriteHTML($this->renderView('@ChamiloCore/Work/learner_pdf_export.html.twig', [
            'learnerName' => $name,
            'course' => $this->cidReqHelper->getDoctrineCourseEntity(),
            'session' => $this->cidReqHelper->getDoctrineSessionEntity(),
            'submissions' => $this->findSubmissions($learner),
        ]));

        return $this->attachment((string) $mpdf->Output('', Destination::STRING_RETURN), 'application/pdf', $name.'.pdf');
    }

    #[Route('/files.zip', name: 'chamilo_core_assignment_learner_files', methods: ['GET'])]
    public function files(int $userId, ResourceNodeRepository $resourceNodeRepository): Response
    {
        $learner = $this->getLearner($userId);
        $path = $this->cacheDir.'/'.uniqid('assignment_learner_', true).'.zip';
        $zip = new ZipArchive();
        if (true !== $zip->open($path, ZipArchive::CREATE)) {
            throw new RuntimeException('Cannot create zip archive');
        }
        foreach ($this->findSubmissions($learner) as $submission) {
            $file = $submission->getResourceNode()?->getFirstResourceFile();
            if (null === $file) {
                continue;
            }

            try {
                $content = $resourceNodeRepository->getFileSystem()->read((string) $resourceNodeRepository->getFilename($file));
            } catch (Throwable) {
                // A file missing from the disk does not prevent downloading the others.
                continue;
            }
            // The id keeps apart the files sent with the same name.
            $zip->addFromString(implode('_', [
                $this->cleanFilename((string) $submission->getPublicationParent()?->getTitle()),
                $submission->getSentDate()?->format('Y-m-d_H-i') ?? 'unknown',
                $submission->getIid(),
                $this->cleanFilename((string) $file->getOriginalName()),
            ]), $content);
        }
        if (0 === $zip->numFiles) {
            $zip->close();

            throw $this->createNotFoundException('This learner has not sent any file.');
        }
        $zip->close();

        return $this->file($path, $this->cleanFilename($this->nameConventionHelper->getPersonName($learner)).'.zip')->deleteFileAfterSend();
    }

    #[Route('/submissions', name: 'chamilo_core_assignment_learner_delete', methods: ['DELETE'])]
    public function delete(int $userId, ResourceHelper $resourceHelper): JsonResponse
    {
        $learner = $this->getLearner($userId);
        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $deleted = [];
        $locked = 0;
        foreach ($this->findSubmissions($learner) as $submission) {
            $node = $submission->getResourceNode();
            if (null === $node || $this->gradebookLinkManager->isResourceLocked(
                $course,
                $session,
                self::GRADEBOOK_LINK_TYPE,
                (int) $submission->getPublicationParent()?->getIid(),
            )) {
                $locked++;

                continue;
            }
            $resourceHelper->createAndSaveResourceEvent($node, 'deletion');
            $this->entityManager->remove($node);
            $deleted[] = $submission;
        }
        $this->workTime->removeWithSubmissions($deleted);
        $this->entityManager->flush();

        return $this->json(['deleted' => \count($deleted), 'locked' => $locked]);
    }

    /**
     * A learner of the course, or of the session, for one of its teachers.
     */
    private function getLearner(int $userId): User
    {
        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        if (!$this->userHelper->isTeacherOfCurrentCourse()) {
            throw $this->createAccessDeniedException('Only the teachers of the course see what a learner handed in.');
        }

        $learner = $this->userRepository->find($userId);
        if (!$learner instanceof User) {
            throw $this->createNotFoundException('User not found.');
        }
        // Someone unsubscribed later still has submissions to see.
        if (!$this->isMember($learner, $course, $this->cidReqHelper->getDoctrineSessionEntity()) && [] === $this->findSubmissions($learner)) {
            throw $this->createNotFoundException('This user is not a learner of the course.');
        }

        return $learner;
    }

    private function isMember(User $user, Course $course, ?Session $session): bool
    {
        return null !== $session ? $session->hasUserInCourse($user, $course) : $course->hasSubscriptionByUser($user);
    }

    /**
     * @return list<CAssignment>
     */
    private function findSubmissions(User $learner): array
    {
        return $this->assignmentRepository->findSubmissionsOfLearner(
            $learner,
            $this->cidReqHelper->requireDoctrineCourseEntity(),
            $this->cidReqHelper->getDoctrineSessionEntity(),
            $this->cidReqHelper->getDoctrineGroupEntity(),
        );
    }

    private function cleanFilename(string $name): string
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $base = trim((string) preg_replace('/[^\p{L}\p{N}-]+/u', '_', pathinfo($name, PATHINFO_FILENAME)), '_');
        $extension = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $extension);

        return ('' === $base ? 'file' : $base).('' === $extension ? '' : '.'.$extension);
    }

    private function attachment(string $content, string $type, string $name): Response
    {
        $filename = $this->cleanFilename($name);

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => $type,
            'Content-Disposition' => (new ResponseHeaderBag())->makeDisposition(
                ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                $filename,
                (string) preg_replace('/[^\x20-\x7e]|[%\/\\\]/u', '_', $filename),
            ),
        ]);
    }
}
