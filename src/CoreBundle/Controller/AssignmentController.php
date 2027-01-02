<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\AiProvider\AiTaskGraderService;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdfHttpClient;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AiFeatureAccessHelper;
use Chamilo\CoreBundle\Helpers\AssignmentCommentVisibilityHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\DownloadFilenameHelper;
use Chamilo\CoreBundle\Helpers\Gradebook\GradebookEvaluationResultsHelper;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\ResourceHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\CourseRelUserRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Service\Assignment\AssignmentExtraFields;
use Chamilo\CoreBundle\Service\Assignment\AssignmentGroupCategoryResolver;
use Chamilo\CoreBundle\Service\Assignment\AssignmentHtmlSubmission;
use Chamilo\CoreBundle\Service\Assignment\AssignmentScoreLock;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSessionCoachAccess;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSkills;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSubmissionLimit;
use Chamilo\CoreBundle\Service\Assignment\AssignmentWorkTime;
use Chamilo\CoreBundle\Service\Assignment\MobileAssignmentSubmissionAccess;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentCorrection;
use Chamilo\CourseBundle\Entity\CAssignmentRelUser;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Repository\CAssignmentCorrectionRepository;
use Chamilo\CourseBundle\Repository\CAssignmentFollowRepository;
use Chamilo\CourseBundle\Repository\CAssignmentRepository;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Mpdf\MpdfException;
use Mpdf\Output\Destination;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use ZipArchive;

use const DATE_ATOM;
use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const PATHINFO_EXTENSION;
use const PATHINFO_FILENAME;

#[IsGranted('ROLE_USER')]
#[Route('/assignments')]
class AssignmentController extends AbstractController
{
    public function __construct(
        private readonly CAssignmentRepository $assignmentRepo,
        private readonly CidReqHelper $cidReqHelper,
        private readonly AssignmentGroupCategoryResolver $assignmentGroupCategoryResolver,
        #[Autowire('%kernel.cache_dir%')]
        private readonly string $cacheDir,
        #[Autowire('%api_platform.collection.pagination.maximum_items_per_page%')]
        private readonly int $maximumItemsPerPage,
    ) {}

    #[Route('/student', name: 'chamilo_core_assignment_student_list', methods: ['GET'])]
    public function getStudentAssignments(Request $request, SerializerInterface $serializer): JsonResponse
    {
        $course = $this->cidReqHelper->getCourseEntity()
            ?? throw new BadRequestHttpException('A valid course id is required.');
        $session = $this->cidReqHelper->getSessionEntity();
        $gid = $request->query->getInt('gid', 0);

        $assignments = $this->assignmentRepo->findVisibleAssignmentsForStudent($course, $session, $gid);

        $viewer = $this->getUser();
        $latestSubmissions = $viewer instanceof User
            ? $this->assignmentRepo->findLatestSubmissions($viewer, array_map(static fn (array $row): int => (int) $row[0]->getIid(), $assignments))
            : [];

        $data = array_map(function ($row) use ($serializer, $latestSubmissions) {
            $publication = $row[0] ?? null;
            $commentsCount = (int) ($row['commentsCount'] ?? 0);
            $correctionsCount = (int) ($row['correctionsCount'] ?? 0);
            $lastUpload = $row['lastUpload'] ?? null;

            $item = json_decode($serializer->serialize($publication, 'json', [
                'groups' => ['assignment:read'],
            ]), true);

            $item['commentsCount'] = $commentsCount;
            $item['feedbackCount'] = $correctionsCount;
            $item['lastUpload'] = $lastUpload;
            $latest = $latestSubmissions[$publication?->getIid()] ?? null;
            $item['latestSubmission'] = null === $latest ? null : ['sentDate' => $latest['sentDate']?->format(DATE_ATOM)] + $latest;

            return $item;
        }, $assignments);

        return new JsonResponse([
            'hydra:member' => $data,
            'hydra:totalItems' => \count($data),
            // Learners also see what the others hand in, unless the course keeps it for the teachers.
            'othersVisible' => 0 === (int) $course->getShowScore(),
        ]);
    }

    #[Route('/progress', name: 'chamilo_core_assignment_student_progress', methods: ['GET'])]
    public function getStudentProgress(
        SerializerInterface $serializer
    ): JsonResponse {
        $course = $this->cidReqHelper->getCourseEntity()
            ?? throw new BadRequestHttpException('A valid course id is required.');
        $session = $this->cidReqHelper->getSessionEntity();

        $progressList = $this->assignmentRepo->findStudentProgressByCourse($course, $session);

        return new JsonResponse([
            'hydra:member' => $progressList,
            'hydra:totalItems' => \count($progressList),
        ]);
    }

    #[Route('/{assignmentId}/detail', name: 'chamilo_core_assignment_mobile_detail', methods: ['GET'])]
    public function getAssignmentMobileDetail(
        int $assignmentId,
        SerializerInterface $serializer,
        CAssignmentRepository $repo,
        MobileAssignmentSubmissionAccess $submissionAccess
    ): JsonResponse {
        $assignment = $this->getReadableAssignment($assignmentId, $repo, $submissionAccess);

        $data = json_decode($serializer->serialize(
            $assignment,
            'json',
            [
                'groups' => [
                    'assignment:read',
                    'assignment:item:get',
                ],
            ],
        ), true);

        return new JsonResponse($data);
    }

    #[Route('/{assignmentId}/submissions', name: 'chamilo_core_assignment_student_submission_list', methods: ['GET'])]
    public function getAssignmentSubmissions(
        int $assignmentId,
        Request $request,
        SerializerInterface $serializer,
        CAssignmentRepository $repo,
        Security $security,
        MobileAssignmentSubmissionAccess $submissionAccess,
        AssignmentSubmissionLimit $submissionLimit,
    ): JsonResponse {
        /** @var User $user */
        $user = $security->getUser();
        $course = $this->cidReqHelper->getCourseEntity();
        $session = $this->cidReqHelper->getSessionEntity();
        $groupId = (int) ($this->cidReqHelper->getGroupId() ?? 0);
        $group = $this->cidReqHelper->getGroupEntity();
        if (!$group instanceof CGroup || $groupId <= 0 || (int) $group->getIid() !== $groupId) {
            $group = null;
        }
        $assignment = $repo->find($assignmentId);

        if (!$assignment instanceof CAssignment || 'folder' !== $assignment->getFiletype()) {
            return new JsonResponse(['error' => 'Assignment not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->assertPublicationContext($assignment);
        $resourceNode = $assignment->getResourceNode();
        $contextLink = $this->findAssignmentContextLink($assignment, $course, $session, $group);

        if (
            null === $contextLink
            && $group instanceof CGroup
            && 0 !== $assignment->getGroupCategoryWorkId()
            && $this->assignmentGroupCategoryResolver->assignmentAppliesToGroup(
                $assignment->getGroupCategoryWorkId(),
                $group,
                $course,
                $session,
            )
        ) {
            // Shared group assignments intentionally keep one course/session link.
            // The selected category, together with the validated gid context,
            // grants the group access without duplicating the assignment row.
            $contextLink = $this->findAssignmentContextLink($assignment, $course, $session, null);
        }

        if (null === $contextLink) {
            return new JsonResponse(['error' => 'Assignment not found.'], Response::HTTP_NOT_FOUND);
        }

        $managementContext = null;

        try {
            $managementContext = $submissionAccess->resolveCourseContext(
                $course->getId(),
                $session?->getId(),
            );
            $submissionAccess->resolveVisibleAssignment(
                $assignmentId,
                $managementContext['course'],
                $managementContext['session'],
                $groupId,
            );
        } catch (AccessDeniedHttpException|NotFoundHttpException) {
            if (!$security->isGranted('EDIT', $resourceNode)) {
                return new JsonResponse(['error' => 'Assignment not found.'], Response::HTTP_NOT_FOUND);
            }

            // Reading the assignment remains available to teachers and administrators.
            // Management capabilities are exposed only when the student context is valid.
        }

        $page = (int) $request->query->get('page', '1');
        $itemsPerPage = min($this->maximumItemsPerPage, max(1, $request->query->getInt('itemsPerPage', 10)));
        $order = $request->query->all('order');

        [$submissions, $total] = $repo->findAssignmentSubmissionsPaginated(
            $assignmentId,
            $user,
            $course,
            $session,
            $groupId,
            $page,
            $itemsPerPage,
            $order
        );

        $data = json_decode($serializer->serialize(
            $submissions,
            'json',
            ['groups' => ['assignment:read']]
        ), true);

        if (null !== $managementContext) {
            foreach ($submissions as $index => $submission) {
                if (!$submission instanceof CAssignment || !isset($data[$index])) {
                    continue;
                }

                $data[$index] = array_merge(
                    $data[$index],
                    $submissionAccess->capabilities(
                        $submission,
                        $managementContext['user'],
                        $managementContext['course'],
                        $managementContext['session'],
                    ),
                );
            }
        }

        return new JsonResponse([
            'hydra:member' => $data,
            'hydra:totalItems' => $total,
            'submissionCount' => $submissionLimit->count($assignment, (int) $user->getId()),
            'answeredDocuments' => $repo->findAnsweredDocumentIds($assignment, $user),
        ]);
    }

    /**
     * What the other learners handed in, when the course shows the new submissions to everybody.
     */
    #[Route('/{assignmentId}/submissions/others', name: 'chamilo_core_assignment_submissions_of_others', requirements: ['assignmentId' => '\d+'], methods: ['GET'])]
    public function getSubmissionsOfOthers(
        int $assignmentId,
        Request $request,
        CAssignmentRepository $repo,
        MobileAssignmentSubmissionAccess $submissionAccess,
        UserHelper $userHelper,
    ): JsonResponse {
        $assignment = $this->getReadableAssignment($assignmentId, $repo, $submissionAccess);
        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $viewer = $userHelper->getCurrent();
        if (null === $viewer || 0 !== (int) $course->getShowScore()) {
            throw $this->createAccessDeniedException('Only the teachers of this course see the submissions of the learners.');
        }

        [$submissions, $total] = $repo->findSubmissionsOfOthers(
            $assignment,
            $viewer,
            $course,
            $this->cidReqHelper->getDoctrineSessionEntity(),
            (int) ($this->cidReqHelper->getGroupId() ?? 0),
            max(1, $request->query->getInt('page', 1)),
            min($this->maximumItemsPerPage, max(1, $request->query->getInt('itemsPerPage', 20))),
            $request->query->getString('sort', 'lastname'),
            'desc' === $request->query->getString('direction'),
        );
        $deadline = $assignment->getAssignment()?->getExpiresOn();
        $items = [];
        foreach ($submissions as $submission) {
            if (!$this->isGranted('VIEW', $submission->getResourceNode())) {
                continue;
            }
            $sentDate = $submission->getSentDate();
            $items[] = [
                'id' => $submission->getIid(),
                'title' => $submission->getTitle(),
                'firstname' => $submission->getUser()->getFirstname(),
                'lastname' => $submission->getUser()->getLastname(),
                'score' => $submission->getQualificatorId() > 0 || 0.0 !== $submission->getQualification() ? $submission->getQualification() : null,
                'sentDate' => $sentDate?->format(DATE_ATOM),
                'late' => null !== $deadline && null !== $sentDate && $sentDate > $deadline,
                'reviewed' => $submission->getQualificatorId() > 0,
                'hasFile' => true === $submission->getResourceNode()?->hasResourceFile(),
            ];
        }

        return new JsonResponse([
            'assignment' => [
                'title' => $assignment->getTitle(),
                'description' => $assignment->getDescription(),
                'maximumScore' => $assignment->getQualification(),
            ],
            'items' => $items,
            'total' => $total,
        ]);
    }

    #[Route('/{assignmentId}/submissions/teacher/groups', name: 'chamilo_core_assignment_teacher_submission_groups', methods: ['GET'])]
    public function getAssignmentSubmissionGroupsForTeacher(
        int $assignmentId,
        Request $request,
        CAssignmentRepository $repo,
    ): JsonResponse {
        $assignment = $repo->find($assignmentId);
        if (!$assignment instanceof CAssignment || 'folder' !== $assignment->getFiletype()) {
            return new JsonResponse(['error' => 'Assignment not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->assertPublicationContext($assignment);
        $this->denyAccessUnlessGranted('EDIT', $assignment->getResourceNode());

        $page = max(1, $request->query->getInt('page', 1));
        $itemsPerPage = min(100, max(1, $request->query->getInt('itemsPerPage', 20)));
        $order = $request->query->all('order');
        [$groups, $total] = $repo->findSubmissionGroupsByAssignment($assignmentId, $page, $itemsPerPage, $order);

        return new JsonResponse([
            'hydra:member' => $groups,
            'hydra:totalItems' => $total,
        ]);
    }

    #[Route('/{assignmentId}/submissions/teacher', name: 'chamilo_core_assignment_teacher_submission_list', methods: ['GET'])]
    public function getAssignmentSubmissionsForTeacher(
        int $assignmentId,
        Request $request,
        SerializerInterface $serializer,
        CAssignmentRepository $repo
    ): JsonResponse {
        $assignment = $repo->find($assignmentId);
        if (!$assignment) {
            return new JsonResponse(['error' => 'Assignment not found.'], 404);
        }
        // Teacher-only listing: must be allowed to edit the assignment's course resource.
        $this->assertPublicationContext($assignment);
        $this->denyAccessUnlessGranted('EDIT', $assignment->getResourceNode());

        $page = (int) $request->query->get('page', '1');
        $itemsPerPage = min($this->maximumItemsPerPage, max(1, $request->query->getInt('itemsPerPage', 10)));
        $order = $request->query->all('order');

        // Optional filter is only used after the existing teacher EDIT check.
        $userId = $request->query->getInt('userId', 0);
        [$submissions, $total] = $repo->findAllSubmissionsByAssignment(
            $assignmentId,
            $page,
            $itemsPerPage,
            $order,
            $userId > 0 ? $userId : null,
        );

        $currentUser = $this->getUser();
        foreach ($submissions as $submission) {
            if ($submission instanceof CAssignment
                && AssignmentCommentVisibilityHelper::canSeeTeacherOnlyComments(
                    $submission,
                    $currentUser instanceof User ? $currentUser : null
                )
            ) {
                $submission->exposeTeacherOnlyComments();
            }
        }

        $data = json_decode($serializer->serialize(
            $submissions,
            'json',
            ['groups' => ['assignment:read', 'resource_node:read']]
        ), true);

        return new JsonResponse([
            'hydra:member' => $data,
            'hydra:totalItems' => $total,
        ]);
    }

    #[Route('/{assignmentId}/submissions/{submissionId}/visibility', name: 'chamilo_core_assignment_submission_visibility', methods: ['PATCH'])]
    public function updateSubmissionVisibility(
        int $assignmentId,
        int $submissionId,
        Request $request,
        CAssignmentRepository $repo,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        $assignment = $repo->find($assignmentId);
        $submission = $repo->find($submissionId);
        $parent = $submission instanceof CAssignment ? $submission->getPublicationParent() : null;

        if (!$assignment instanceof CAssignment || 'folder' !== $assignment->getFiletype()
            || !$submission instanceof CAssignment || 'file' !== $submission->getFiletype()
            || !$parent instanceof CAssignment || $parent->getIid() !== $assignment->getIid()
        ) {
            throw $this->createNotFoundException('Assignment submission not found.');
        }

        $course = $this->cidReqHelper->getCourseEntity();
        $session = $this->cidReqHelper->getSessionEntity();
        $assignmentNode = $assignment->getResourceNode();
        $submissionNode = $submission->getResourceNode();

        if (null === $assignmentNode || null === $submissionNode
            || null === $assignmentNode->getResourceLinkByContext($course, $session)
        ) {
            throw $this->createNotFoundException('Assignment not found in the current course context.');
        }

        // Permissions are checked on both resources, not on an arbitrary ResourceLink ID.
        $this->denyAccessUnlessGranted('EDIT', $assignmentNode);
        $this->denyAccessUnlessGranted('EDIT', $submissionNode);

        $data = json_decode($request->getContent(), true);
        $visibility = \is_array($data) ? ($data['visibility'] ?? null) : null;
        $resourceLinkId = \is_array($data) ? ($data['resourceLinkId'] ?? null) : null;

        if (!\is_int($visibility) || !\in_array($visibility, [ResourceLink::VISIBILITY_DRAFT, ResourceLink::VISIBILITY_PUBLISHED], true)
            || !\is_int($resourceLinkId) || $resourceLinkId <= 0
        ) {
            throw new BadRequestHttpException('Invalid submission visibility request.');
        }

        $link = $entityManager->getRepository(ResourceLink::class)->find($resourceLinkId);

        if (!$link instanceof ResourceLink
            || $link->getResourceNode()->getId() !== $submissionNode->getId()
            || $link->getCourse()?->getId() !== $course->getId()
            || (int) ($link->getSession()?->getId() ?? 0) !== (int) ($session?->getId() ?? 0)
        ) {
            throw $this->createNotFoundException('Submission resource link not found in the current course context.');
        }

        $groupId = (int) ($this->cidReqHelper->getGroupEntity()?->getIid() ?? 0);
        if (null !== $link->getGroup() && (int) $link->getGroup()->getIid() !== $groupId) {
            throw $this->createNotFoundException('Submission resource link not found in the current group context.');
        }

        if (!\in_array($link->getVisibility(), [ResourceLink::VISIBILITY_DRAFT, ResourceLink::VISIBILITY_PUBLISHED], true)) {
            throw new BadRequestHttpException('This submission visibility cannot be changed.');
        }

        $link->setVisibility($visibility);
        $entityManager->flush();

        return new JsonResponse(['visibility' => $link->getVisibility()]);
    }

    #[Route('/submissions/{id}/html-preview', name: 'chamilo_core_assignment_submission_html_preview', methods: ['GET'])]
    public function previewHtmlSubmission(
        int $id,
        CAssignmentRepository $repo,
        ResourceNodeRepository $resourceNodeRepository,
        AssignmentHtmlSubmission $htmlSubmission,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        $submission = $repo->find($id);
        $assignment = $submission instanceof CAssignment ? $submission->getPublicationParent() : null;

        if (!$submission instanceof CAssignment || !$assignment instanceof CAssignment
            || 'file' !== $submission->getFiletype() || 'folder' !== $assignment->getFiletype()
        ) {
            throw $this->createNotFoundException('Assignment submission not found.');
        }

        $assignmentNode = $assignment->getResourceNode();
        $submissionNode = $submission->getResourceNode();
        if (null === $assignmentNode || null === $submissionNode) {
            throw $this->createNotFoundException('Assignment submission not found.');
        }

        $this->assertSubmissionContext($submission);
        $this->denyAccessUnlessGranted('VIEW', $submissionNode);

        if (!$this->isGranted('EDIT', $assignmentNode)) {
            // Learners may preview only their own submission, never a classmate's work.
            $this->denyAccessUnlessGranted('VIEW', $assignmentNode);
            $user = $this->getUser();
            if (!$user instanceof User || $submission->getUser()->getId() !== $user->getId()) {
                throw new AccessDeniedHttpException('You can only preview your own assignment submission.');
            }

            // Resolve the managed request context rather than comparing detached session entities.
            $course = $this->cidReqHelper->requireDoctrineCourseEntity();
            $session = $this->cidReqHelper->getDoctrineSessionEntity();
            $group = $this->cidReqHelper->getDoctrineGroupEntity();

            // Match the same persisted resource-link context used by assignment listing.
            // An owned node's VIEW permission alone is not enough to authorize a foreign cid.
            $linkRepository = $entityManager->getRepository(ResourceLink::class);
            $submissionLink = $linkRepository->findOneBy([
                'resourceNode' => $submissionNode,
                'course' => $course,
                'session' => $session,
                'group' => $group,
            ]);
            if (null === $submissionLink) {
                throw $this->createNotFoundException('Assignment submission not found in the current course context.');
            }

            // The parent assignment must match the requested session; a shared
            // group assignment may still use a course/session-wide resource link.
            $assignmentInContext = false;
            foreach ($linkRepository->findBy([
                'resourceNode' => $assignmentNode,
                'course' => $course,
            ]) as $link) {
                if (($link->getSession()?->getId() !== $session?->getId() || null !== $link->getDeletedAt())
                    || (null !== $link->getGroup() && $link->getGroup()->getIid() !== $group?->getIid())
                ) {
                    continue;
                }

                $assignmentInContext = true;

                break;
            }

            if (!$assignmentInContext) {
                throw $this->createNotFoundException('Assignment not found in the current course context.');
            }
        }

        $resourceFile = $submission->getResourceNode()?->getFirstResourceFile();
        if (null === $resourceFile || 1 !== preg_match('/\.html?$/i', (string) $resourceFile->getOriginalName())) {
            throw $this->createNotFoundException('The submission does not contain an HTML file.');
        }

        if ((int) $resourceFile->getSize() > 512000) {
            throw new BadRequestHttpException('Submission HTML is too large to preview.');
        }

        try {
            $path = $resourceNodeRepository->getFilename($resourceFile);
            $content = $resourceNodeRepository->getFileSystem()->read($path);
        } catch (Throwable) {
            throw $this->createNotFoundException('Submission HTML could not be read.');
        }

        if (\strlen($content) > 512000) {
            throw new BadRequestHttpException('Submission HTML is too large to preview.');
        }

        $response = new JsonResponse(['html' => $htmlSubmission->sanitizeFragment($content)]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    #[Route('/submissions/{id}/download', name: 'chamilo_core_assignment_submission_download', methods: ['GET'])]
    public function downloadSubmission(
        int $id,
        CAssignmentRepository $repo,
        ResourceNodeRepository $resourceNodeRepository,
        SettingsManager $settingsManager
    ): Response {
        $submission = $repo->find($id);

        if (!$submission) {
            throw $this->createNotFoundException('Submission not found.');
        }

        $this->assertSubmissionContext($submission);
        $this->denyAccessUnlessGranted('VIEW', $submission->getResourceNode());

        $resourceNode = $submission->getResourceNode();
        $resourceFile = $resourceNode?->getFirstResourceFile();

        if (!$resourceFile) {
            throw $this->createNotFoundException('No file attached to this submission.');
        }

        try {
            $path = $resourceNodeRepository->getFilename($resourceFile);
            $content = $resourceNodeRepository->getFileSystem()->read($path);
        } catch (Throwable) {
            throw $this->createNotFoundException('File could not be read.');
        }

        $originalName = $resourceFile->getOriginalName();
        $addFullname = 'true' === $settingsManager->getSetting('work.add_fullname_in_file_download');

        if ($addFullname) {
            $user = $submission->getUser();
            $fullname = $this->cleanFilename(
                trim(($user->getFirstname() ?? '').' '.($user->getLastname() ?? ''))
            );
            $filename = $fullname.'_'.$originalName;
        } else {
            $filename = $originalName;
        }

        $response = new Response($content);
        $disposition = $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            DownloadFilenameHelper::primaryFilename($filename),
            DownloadFilenameHelper::asciiFallback($filename)
        );
        $response->headers->set('Content-Disposition', $disposition);
        $response->headers->set('Content-Type', $resourceFile->getMimeType() ?: 'application/octet-stream');

        return $response;
    }

    #[Route('/submissions/{id}', name: 'chamilo_core_assignment_student_submission_delete', methods: ['DELETE'])]
    public function deleteSubmission(
        int $id,
        EntityManagerInterface $em,
        CAssignmentRepository $repo,
        ResourceHelper $trackHelper,
        MobileAssignmentSubmissionAccess $submissionAccess,
        UserHelper $userHelper,
        AssignmentWorkTime $workTime,
    ): JsonResponse {
        $submission = $repo->find($id);

        if (!$submission) {
            return new JsonResponse(['error' => 'Submission not found.'], 404);
        }

        $this->assertSubmissionContext($submission);
        $this->denyAccessUnlessGranted('DELETE', $submission->getResourceNode());
        $this->assertNonTeacherCanActOnSubmission($submission, $submissionAccess, $userHelper, true);

        $resourceNode = $submission->getResourceNode();
        if ($resourceNode) {
            $trackHelper->createAndSaveResourceEvent($resourceNode, 'deletion');
        }

        $workTime->removeWithSubmissions([$submission]);
        $em->remove($resourceNode);
        $em->flush();

        return new JsonResponse(null, 204);
    }

    #[Route('/submissions/{id}/edit', name: 'chamilo_core_assignment_student_submission_edit', methods: ['PATCH'])]
    public function editSubmission(
        int $id,
        Request $request,
        EntityManagerInterface $em,
        CAssignmentRepository $repo,
        MessageHelper $messageHelper,
        MobileAssignmentSubmissionAccess $submissionAccess,
        UserHelper $userHelper,
        SettingsManager $settingsManager,
        AssignmentHtmlSubmission $htmlSubmission,
    ): JsonResponse {
        $submission = $repo->find($id);

        if (!$submission) {
            return new JsonResponse(['error' => 'Submission not found.'], 404);
        }

        $this->assertSubmissionContext($submission);
        $this->denyAccessUnlessGranted('EDIT', $submission->getResourceNode());
        $this->assertNonTeacherCanActOnSubmission($submission, $submissionAccess, $userHelper, false);
        if ('true' === $settingsManager->getSetting('work.block_assignment_edition', true) && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException('The submissions can no longer be edited.');
        }

        $data = json_decode($request->getContent(), true);
        $title = $data['title'] ?? null;
        $description = $data['description'] ?? null;
        $sendMail = $data['sendMail'] ?? false;

        if (null !== $title) {
            $submission->setTitle($title);
        }
        if (null !== $description) {
            $this->updateSubmissionText($submission, (string) $description, $repo, $htmlSubmission);
        }

        $em->flush();

        if ($sendMail) {
            $user = $submission->getUser();
            if ($user) {
                $messageSubject = \sprintf('Feedback updated for "%s"', $submission->getTitle());
                $messageContent = \sprintf(
                    'There is a new feedback update for your submission "%s". Please check it on the platform.',
                    $submission->getTitle()
                );

                $messageHelper->sendMessageSimple(
                    $user->getId(),
                    $messageSubject,
                    $messageContent,
                    $this->getUser()->getId()
                );
            }
        }

        return new JsonResponse(['success' => true]);
    }

    #[Route('/submissions/{id}/move', name: 'chamilo_core_assignment_student_submission_move', methods: ['PATCH'])]
    public function moveSubmission(
        int $id,
        Request $request,
        EntityManagerInterface $em,
        CAssignmentRepository $repo,
        MobileAssignmentSubmissionAccess $submissionAccess,
    ): JsonResponse {
        $submission = $repo->find($id);

        if (!$submission instanceof CAssignment || 'file' !== $submission->getFiletype()) {
            return new JsonResponse(['error' => 'Submission not found.'], 404);
        }

        $this->denyAccessUnlessGranted('EDIT', $submission->getResourceNode());

        $data = json_decode($request->getContent(), true);
        $newAssignmentId = $data['newAssignmentId'] ?? null;

        if (!$newAssignmentId) {
            return new JsonResponse(['error' => 'New assignment ID is required.'], 400);
        }

        $newParent = $repo->find($newAssignmentId);

        if (!$newParent instanceof CAssignment || 'folder' !== $newParent->getFiletype()) {
            return new JsonResponse(['error' => 'Target assignment not found.'], 404);
        }

        $this->denyAccessUnlessGranted('EDIT', $newParent->getResourceNode());

        $course = $this->cidReqHelper->getCourseEntity();
        $session = $this->cidReqHelper->getSessionEntity();
        $oldParent = $submission->getPublicationParent();
        if (null === $course || !$oldParent instanceof CAssignment
            || !$submissionAccess->hasExactCourseSessionLink($submission, $course, $session)
            || !$submissionAccess->hasExactCourseSessionLink($oldParent, $course, $session)
            || !$submissionAccess->hasExactCourseSessionLink($newParent, $course, $session)
            || $oldParent->getGroupCategoryWorkId() !== $newParent->getGroupCategoryWorkId()
            || $oldParent->getPostGroupId() !== $newParent->getPostGroupId()
        ) {
            throw new AccessDeniedHttpException('The source and target assignments must belong to the same course, session and group context.');
        }

        $submission->setPublicationParent($newParent);
        $submission->getResourceNode()->setParent($newParent->getResourceNode());

        $em->flush();

        return new JsonResponse(['success' => true]);
    }

    #[Route('/{assignmentId}/unsubmitted-users', name: 'chamilo_core_assignment_unsubmitted_users', methods: ['GET'])]
    public function getUnsubmittedUsers(
        int $assignmentId,
        CAssignmentRepository $repo,
        CourseRelUserRepository $courseRelUserRepo,
        EntityManagerInterface $em
    ): JsonResponse {
        $assignment = $repo->find($assignmentId);
        if (!$assignment instanceof CAssignment || 'folder' !== $assignment->getFiletype()) {
            return new JsonResponse(['error' => 'Assignment not found.'], 404);
        }

        $this->denyAccessUnlessGranted('EDIT', $assignment->getResourceNode());
        $users = $this->findUnsubmittedReminderRecipients($assignment, $repo, $courseRelUserRepo, $em);

        return $this->json([
            'hydra:member' => array_values($users),
            'hydra:totalItems' => \count($users),
        ], 200, [], ['groups' => ['user:read']]);
    }

    #[Route('/{assignmentId}/unsubmitted-users/email', name: 'chamilo_core_assignment_unsubmitted_users_email', methods: ['POST'])]
    public function emailUnsubmittedUsers(
        int $assignmentId,
        Request $request,
        CAssignmentRepository $repo,
        CourseRelUserRepository $courseRelUserRepo,
        EntityManagerInterface $em,
        MessageHelper $messageHelper,
        Security $security
    ): JsonResponse {
        $assignment = $repo->find($assignmentId);
        if (!$assignment instanceof CAssignment || 'folder' !== $assignment->getFiletype()) {
            return new JsonResponse(['error' => 'Assignment not found.'], 404);
        }

        $this->denyAccessUnlessGranted('EDIT', $assignment->getResourceNode());

        // A missing userIds property retains the existing "send to all" behavior.
        // An explicitly empty or invalid selection must never fall back to everyone.
        $payload = '' === trim($request->getContent()) ? [] : $request->toArray();
        $selectedIds = null;
        if (\array_key_exists('userIds', $payload)) {
            $rawIds = $payload['userIds'];
            if (!\is_array($rawIds) || [] === $rawIds || !array_is_list($rawIds)) {
                throw new BadRequestHttpException('Select at least one valid student.');
            }

            foreach ($rawIds as $id) {
                if (!\is_int($id) || $id <= 0) {
                    throw new BadRequestHttpException('Student IDs must be positive integers.');
                }
            }
            $selectedIds = array_values(array_unique($rawIds));
        }

        $users = $this->findUnsubmittedReminderRecipients($assignment, $repo, $courseRelUserRepo, $em);
        if (null !== $selectedIds) {
            // Resolve IDs against current eligible recipients; never trust the Vue selection.
            if (array_diff($selectedIds, array_keys($users))) {
                throw new BadRequestHttpException('Some selected students are no longer eligible for this reminder.');
            }
            $users = array_intersect_key($users, array_fill_keys($selectedIds, true));
        }

        /** @var User $sender */
        $sender = $security->getUser();
        $sent = 0;
        foreach ($users as $user) {
            if (null !== $messageHelper->sendMessageSimple(
                $user->getId(),
                'You have not submitted your assignment',
                'Please submit your assignment as soon as possible.',
                (int) $sender->getId()
            )) {
                ++$sent;
            }
        }

        return new JsonResponse(['success' => true, 'sent' => $sent]);
    }

    /**
     * Recalculate eligible recipients on every request to exclude new submissions,
     * unsubscribed learners, students outside a group, and users not assigned the task.
     *
     * @return array<int, User> Indexed by user ID
     */
    private function findUnsubmittedReminderRecipients(
        CAssignment $assignment,
        CAssignmentRepository $repo,
        CourseRelUserRepository $courseRelUserRepo,
        EntityManagerInterface $em
    ): array {
        $course = $this->cidReqHelper->getCourseEntity();
        $session = $this->cidReqHelper->getSessionEntity();
        $groupId = (int) ($this->cidReqHelper->getGroupId() ?? 0);
        $group = $groupId > 0 ? $this->cidReqHelper->getGroupEntity() : null;

        if (null === $course || ($session && !$session->hasCourse($course))) {
            throw new NotFoundHttpException('Assignment not found in this course context.');
        }
        if ($groupId > 0 && (!$group instanceof CGroup || (int) $group->getIid() !== $groupId)) {
            throw new NotFoundHttpException('Group not found in this course context.');
        }

        $linked = false;
        foreach ($assignment->getResourceNode()?->getResourceLinks() ?? [] as $link) {
            if ((int) ($link->getCourse()?->getId() ?? 0) !== (int) $course->getId()) {
                continue;
            }
            if ($link->getSession()?->getId() !== $session?->getId() || null !== $link->getDeletedAt()) {
                continue;
            }
            if ($link->getGroup() && (!$group || $link->getGroup()->getIid() !== $groupId)) {
                continue;
            }
            if (0 !== $assignment->getGroupCategoryWorkId() && $group && !$this->assignmentGroupCategoryResolver->assignmentAppliesToGroup(
                $assignment->getGroupCategoryWorkId(),
                $group,
                $course,
                $session,
            )) {
                continue;
            }
            $linked = true;

            break;
        }
        if (!$linked) {
            throw new NotFoundHttpException('Assignment not found in this course context.');
        }

        $students = $session
            ? $session->getSessionRelCourseRelUsersByStatus($course, Session::STUDENT)
            : $courseRelUserRepo->findBy(['course' => $course, 'status' => CourseRelUser::STUDENT]);

        $assigned = $em->getRepository(CAssignmentRelUser::class)->findBy(['publication' => $assignment]);
        $assignedIds = [];
        foreach ($assigned as $relation) {
            $assignedIds[$relation->getUser()->getId()] = true;
        }
        $submittedIds = array_fill_keys(array_map('intval', $repo->findUserIdsWithSubmissions((int) $assignment->getIid())), true);

        // Shared group assignments must only remind members of matching groups,
        // including when the teacher opens the assignment without a gid parameter.
        $groupMemberIds = null;
        if (0 !== $assignment->getGroupCategoryWorkId()) {
            $groupMemberIds = [];
            $courseGroups = $em->getRepository(CGroup::class)
                ->getResourcesByCourse($course, $session, displayOnlyPublished: false)
                ->getQuery()
                ->getResult()
            ;
            foreach ($courseGroups as $courseGroup) {
                if (!$courseGroup instanceof CGroup || ($group && $group->getIid() !== $courseGroup->getIid())) {
                    continue;
                }
                if (!$this->assignmentGroupCategoryResolver->assignmentAppliesToGroup(
                    $assignment->getGroupCategoryWorkId(),
                    $courseGroup,
                    $course,
                    $session,
                )) {
                    continue;
                }
                foreach ($courseGroup->getMembers() as $membership) {
                    $groupMemberIds[$membership->getUser()->getId()] = true;
                }
            }
        }

        $eligible = [];
        foreach ($students as $subscription) {
            $user = $subscription->getUser();
            $id = (int) $user->getId();
            if (isset($submittedIds[$id]) || ([] !== $assignedIds && !isset($assignedIds[$id]))) {
                continue;
            }
            if (($group && !$group->hasMember($user)) || (null !== $groupMemberIds && !isset($groupMemberIds[$id]))) {
                continue;
            }
            $eligible[$id] = $user;
        }

        return $eligible;
    }

    #[Route('/{id}/export/pdf/options', name: 'chamilo_core_assignment_export_pdf_options', methods: ['GET'])]
    public function exportPdfOptions(
        int $id,
        CAssignmentRepository $repo
    ): JsonResponse {
        [, $submissions] = $this->assignmentSubmissionsForTeacherExport($id, $repo);
        $user = $this->getUser();

        return new JsonResponse([
            'hasTeacherOnlyComments' => AssignmentCommentVisibilityHelper::exportContainsVisibleTeacherOnlyComment(
                $submissions,
                $user instanceof User ? $user : null
            ),
        ]);
    }

    #[Route('/{id}/export/pdf', name: 'chamilo_core_assignment_export_pdf', methods: ['GET'])]
    public function exportPdf(
        int $id,
        Request $request,
        CAssignmentRepository $repo
    ): Response {
        $course = $this->cidReqHelper->getCourseEntity();
        $session = $this->cidReqHelper->getSessionEntity();

        [$assignment, $submissions] = $this->assignmentSubmissionsForTeacherExport($id, $repo);
        $user = $this->getUser();
        $includeTeacherOnlyComments = $request->query->getBoolean('includeTeacherOnlyComments');

        $rows = [];
        foreach ($submissions as $submission) {
            if (!$submission instanceof CAssignment) {
                continue;
            }
            $rows[] = [
                'submission' => $submission,
                'comments' => AssignmentCommentVisibilityHelper::commentsForPdfExport(
                    $submission,
                    $user instanceof User ? $user : null,
                    $includeTeacherOnlyComments
                ),
            ];
        }

        $html = $this->renderView('@ChamiloCore/Work/pdf_export.html.twig', [
            'assignment' => $assignment,
            'course' => $course,
            'session' => $session,
            'submissions' => $rows,
        ]);

        try {
            $mpdf = new SafeMpdf([
                'tempDir' => $this->cacheDir.'/mpdf/',
            ], SafeMpdfHttpClient::container());
            $mpdf->WriteHTML($html);

            return new Response(
                $mpdf->Output('', Destination::STRING_RETURN),
                200,
                ['Content-Type' => 'application/pdf']
            );
        } catch (MpdfException $e) {
            throw new RuntimeException('Failed to generate PDF: '.$e->getMessage(), 500, $e);
        }
    }

    #[Route('/{assignmentId}/corrections/delete', name: 'chamilo_core_assignment_delete_all_corrections', methods: ['DELETE'])]
    public function deleteAllCorrections(
        int $assignmentId,
        EntityManagerInterface $em,
        CAssignmentRepository $repo
    ): JsonResponse {
        $assignment = $repo->find($assignmentId);
        if (!$assignment) {
            return new JsonResponse(['error' => 'Assignment not found.'], 404);
        }
        // Destructive teacher-only op: must be allowed to edit the assignment's course resource.
        $this->assertPublicationContext($assignment);
        $this->denyAccessUnlessGranted('EDIT', $assignment->getResourceNode());

        $submissions = $repo->findAllSubmissionsByAssignment($assignmentId, 1, 10000)[0];

        $count = 0;

        /** @var CAssignment $submission */
        foreach ($submissions as $submission) {
            $correctionNode = $submission->getCorrection();

            if (null !== $correctionNode) {
                $correctionNode = $em->getRepository(ResourceNode::class)->find($correctionNode->getId());
                if ($correctionNode) {
                    $em->remove($correctionNode);
                    $submission->setExtensions(null);
                    $count++;
                }
            }
        }

        $em->flush();

        return new JsonResponse([
            'success' => true,
            'deleted' => $count,
        ]);
    }

    /**
     * The skills that the form of an assignment offers, null when they are disabled.
     */
    #[Route('/skill-options', name: 'chamilo_core_assignment_skill_options', methods: ['GET'], priority: 1)]
    public function getSkillOptions(Request $request, CAssignmentRepository $repo, AssignmentSkills $skills): JsonResponse
    {
        if (!$this->isGranted('ROLE_CURRENT_COURSE_TEACHER') && !$this->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER')) {
            throw $this->createAccessDeniedException('Only the teachers of the course link skills to its assignments.');
        }
        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $assignment = $request->query->getInt('assignment') > 0 ? $repo->find($request->query->getInt('assignment')) : null;
        if ($assignment instanceof CAssignment) {
            $this->assertPublicationContext($assignment);
        }

        return new JsonResponse([
            'options' => $skills->isEnabled() ? $skills->getOptions($course, $session, $assignment) : null,
            'selected' => $skills->getSkillIds($assignment),
        ]);
    }

    /**
     * The extra fields that the form of an assignment offers.
     */
    #[Route('/extra-field-options', name: 'chamilo_core_assignment_extra_field_options', methods: ['GET'], priority: 1)]
    public function getExtraFieldOptions(Request $request, CAssignmentRepository $repo, AssignmentExtraFields $extraFields): JsonResponse
    {
        if (!$this->isGranted('ROLE_CURRENT_COURSE_TEACHER') && !$this->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER')) {
            throw $this->createAccessDeniedException('Only the teachers of the course fill the extra fields of its assignments.');
        }
        $assignment = $request->query->getInt('assignment') > 0 ? $repo->find($request->query->getInt('assignment')) : null;
        if ($assignment instanceof CAssignment) {
            $this->assertPublicationContext($assignment);
        }

        return new JsonResponse(['fields' => $extraFields->getDefinitions($assignment?->getIid())]);
    }

    /**
     * The extra fields shown in the page of an assignment, to whoever can open it.
     */
    #[Route('/{assignmentId}/extra-fields', name: 'chamilo_core_assignment_extra_fields', requirements: ['assignmentId' => '\d+'], methods: ['GET'])]
    public function getExtraFields(
        int $assignmentId,
        CAssignmentRepository $repo,
        MobileAssignmentSubmissionAccess $submissionAccess,
        AssignmentExtraFields $extraFields,
    ): JsonResponse {
        $assignment = $this->getReadableAssignment($assignmentId, $repo, $submissionAccess);

        return new JsonResponse($extraFields->getDisplay((int) $assignment->getIid()));
    }

    /**
     * A document of the assignment, as the starting point of the submission of a learner.
     */
    #[Route('/{assignmentId}/templates/{documentId}', name: 'chamilo_core_assignment_template', requirements: ['assignmentId' => '\d+', 'documentId' => '\d+'], methods: ['GET'])]
    public function getTemplate(
        int $assignmentId,
        int $documentId,
        CAssignmentRepository $repo,
        CDocumentRepository $documentRepository,
        MobileAssignmentSubmissionAccess $submissionAccess,
        AssignmentHtmlSubmission $htmlSubmission,
        NameConventionHelper $nameConventionHelper,
        UserHelper $userHelper,
    ): JsonResponse {
        $assignment = $this->getReadableAssignment($assignmentId, $repo, $submissionAccess);
        $document = $repo->findDocumentOfAssignment($assignment, $documentId);
        $user = $userHelper->getCurrent();
        if (null === $document || null === $user) {
            throw $this->createNotFoundException('Document not found in this assignment.');
        }

        $file = $document->getResourceNode()?->getFirstResourceFile();
        $extension = strtolower(pathinfo((string) $file?->getOriginalName(), PATHINFO_EXTENSION));
        $html = '';
        // The other documents are downloaded, filled and uploaded.
        if (\in_array($extension, ['html', 'htm', 'txt'], true) && (int) $file?->getSize() <= 512000) {
            $content = $documentRepository->getResourceFileContent($document);
            $html = 'txt' === $extension ? nl2br(htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE)) : $htmlSubmission->sanitizeFragment($content);
        }

        return new JsonResponse([
            'title' => implode('_', [
                $nameConventionHelper->getPersonName($user),
                pathinfo($document->getTitle(), PATHINFO_FILENAME),
                gmdate('Y-m-d'),
            ]),
            'html' => $html,
        ]);
    }

    /**
     * The files of the extra fields: the other values are saved with the assignment.
     */
    #[Route('/{assignmentId}/extra-files', name: 'chamilo_core_assignment_extra_files', requirements: ['assignmentId' => '\d+'], methods: ['POST'])]
    public function saveExtraFiles(
        int $assignmentId,
        Request $request,
        CAssignmentRepository $repo,
        AssignmentExtraFields $extraFields,
        SettingsManager $settingsManager,
        UserHelper $userHelper,
    ): JsonResponse {
        $assignment = $repo->find($assignmentId);
        if (!$assignment instanceof CAssignment || 'folder' !== $assignment->getFiletype()) {
            throw $this->createNotFoundException('Assignment not found.');
        }
        $this->assertPublicationContext($assignment);
        if (!$this->isGranted('ROLE_CURRENT_COURSE_TEACHER') && !$this->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER')) {
            throw $this->createAccessDeniedException('Only the teachers of the course fill the extra fields of its assignments.');
        }
        $this->denyAccessUnlessGranted('EDIT', $assignment->getResourceNode());
        // Whoever creates an assignment sends its files right after, even when it can not be edited later.
        if ('true' === $settingsManager->getSetting('work.block_assignment_edition', true)
            && !$this->isGranted('ROLE_ADMIN')
            && ($assignment->getUser()->getId() !== $userHelper->getCurrent()?->getId() || $extraFields->hasFiles($assignmentId))
        ) {
            throw $this->createAccessDeniedException('The assignments can no longer be edited.');
        }

        try {
            $extraFields->saveFiles($assignmentId, $request);
        } catch (BadRequestHttpException $exception) {
            // Says which file was refused, and why.
            return new JsonResponse(['error' => $exception->getMessage()], 400);
        }

        return new JsonResponse(null, 204);
    }

    /**
     * What a teacher needs to correct a submission: the skills linked to its assignment and the scores of the score model.
     */
    #[Route('/submissions/{id}/correction-options', name: 'chamilo_core_assignment_correction_options', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function getCorrectionOptions(
        int $id,
        CAssignmentRepository $repo,
        AssignmentSkills $skills,
        GradebookEvaluationResultsHelper $evaluationResults,
    ): JsonResponse {
        $submission = $this->getSubmissionToCorrect($id, $repo);
        $course = $submission->getFirstResourceLink()?->getCourse();
        $maximumScore = (float) $submission->getPublicationParent()?->getQualification();

        return new JsonResponse([
            'skills' => $skills->getLearnerSkills($submission),
            'scoreOptions' => null !== $course && $maximumScore > 0
                ? $evaluationResults->getScoreOptions($course, $maximumScore)
                : [],
        ]);
    }

    #[Route('/submissions/{id}/skills/{skillId}', name: 'chamilo_core_assignment_submission_skill', requirements: ['id' => '\d+', 'skillId' => '\d+'], methods: ['PUT'])]
    public function setSubmissionSkill(
        int $id,
        int $skillId,
        Request $request,
        CAssignmentRepository $repo,
        AssignmentSkills $skills,
        UserHelper $userHelper,
    ): JsonResponse {
        $submission = $this->getSubmissionToCorrect($id, $repo);
        $teacher = $userHelper->getCurrent() ?? throw $this->createAccessDeniedException();
        $skills->setAcquired($submission, $skillId, true === ($request->toArray()['acquired'] ?? null), $teacher);

        return new JsonResponse(['skills' => $skills->getLearnerSkills($submission)]);
    }

    /**
     * On the assignment, which the learner who owns the submission cannot edit.
     */
    private function getSubmissionToCorrect(int $id, CAssignmentRepository $repo): CAssignment
    {
        $submission = $repo->find($id);
        if (!$submission instanceof CAssignment) {
            throw $this->createNotFoundException('Assignment submission not found.');
        }
        $this->assertSubmissionContext($submission);
        $this->denyAccessUnlessGranted('EDIT', $submission->getPublicationParent()?->getResourceNode());

        return $submission;
    }

    #[Route('/submissions/{id}/correction', name: 'chamilo_core_assignment_delete_correction', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function deleteCorrection(
        int $id,
        EntityManagerInterface $em,
        CAssignmentRepository $repo,
        AssignmentScoreLock $scoreLock,
    ): JsonResponse {
        $submission = $this->getSubmissionToCorrect($id, $repo);
        if ($scoreLock->isLocked($submission->getQualification())) {
            throw $this->createAccessDeniedException('The correction of this submission can no longer be changed.');
        }

        $correction = $submission->getCorrection();
        if (null === $correction) {
            throw $this->createNotFoundException('This submission has no correction.');
        }
        $em->remove($correction);
        $submission->setExtensions(null);
        $em->flush();

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/{assignmentId}/download-package', name: 'chamilo_core_assignment_download_package', methods: ['GET'])]
    public function downloadAssignmentPackage(
        int $assignmentId,
        CAssignmentRepository $repo,
        ResourceNodeRepository $resourceNodeRepository,
        SettingsManager $settingsManager
    ): Response {
        $assignment = $repo->find($assignmentId);

        if (!$assignment) {
            throw $this->createNotFoundException('Assignment not found.');
        }

        $addFullname = 'true' === $settingsManager->getSetting('work.add_fullname_in_file_download');
        // Teacher-only: downloading every student's submission requires edit rights on
        // the assignment's course resource.
        $this->assertPublicationContext($assignment);
        $this->denyAccessUnlessGranted('EDIT', $assignment->getResourceNode());

        [$submissions] = $repo->findAllSubmissionsByAssignment($assignmentId, 1, 10000);
        $zipPath = $this->cacheDir.'/'.uniqid('assignment_', true).'.zip';
        $zip = new ZipArchive();

        if (true !== $zip->open($zipPath, ZipArchive::CREATE)) {
            throw new RuntimeException('Cannot create zip archive');
        }

        foreach ($submissions as $submission) {
            $resourceNode = $submission->getResourceNode();
            $resourceFile = $resourceNode?->getFirstResourceFile();
            $user = $submission->getUser();
            $sentDate = $submission->getSentDate()?->format('Y-m-d_H-i') ?? 'unknown';

            if ($resourceFile) {
                try {
                    $path = $resourceNodeRepository->getFilename($resourceFile);
                    $content = $resourceNodeRepository->getFileSystem()->read($path);

                    if ($addFullname) {
                        $fullname = $this->cleanFilename(
                            trim(($user->getFirstname() ?? '').' '.($user->getLastname() ?? ''))
                        );
                        $filename = \sprintf('%s_%s_%s', $sentDate, $fullname, $resourceFile->getOriginalName());
                    } else {
                        $filename = \sprintf('%s_%s_%s', $sentDate, $user->getUsername(), $resourceFile->getOriginalName());
                    }

                    $zip->addFromString($filename, $content);
                } catch (Throwable) {
                    continue;
                }
            }
        }

        $zip->close();

        return $this->file($zipPath, $assignment->getTitle().'.zip')->deleteFileAfterSend();
    }

    #[Route('/{assignmentId}/upload-corrections-package', name: 'chamilo_core_assignment_upload_corrections_package', methods: ['POST'])]
    public function uploadCorrectionsPackage(
        int $assignmentId,
        Request $request,
        CAssignmentRepository $repo,
        CAssignmentCorrectionRepository $correctionRepo,
        EntityManagerInterface $em,
        TranslatorInterface $translator,
        KernelInterface $kernel,
        UserHelper $userHelper
    ): JsonResponse {
        $assignment = $repo->find($assignmentId);
        if (!$assignment) {
            return new JsonResponse(['error' => 'Assignment not found.'], 404);
        }
        // Teacher-only: uploading corrections mutates grading state (qualification,
        // accepted, dateOfQualification) for the whole class. Authorize before any work.
        $this->assertPublicationContext($assignment);
        $this->denyAccessUnlessGranted('EDIT', $assignment->getResourceNode());

        $file = $request->files->get('file');
        if (!$file || 'zip' !== $file->getClientOriginalExtension()) {
            return new JsonResponse(['error' => 'Invalid file'], 400);
        }

        $folder = uniqid('corrections_', true);
        $destinationDir = $kernel->getCacheDir().'/'.$folder;
        mkdir($destinationDir, 0777, true);

        try {
            $zip = new ZipArchive();
            $zip->open($file->getPathname());
            $zip->extractTo($destinationDir);
            $zip->close();

            [$submissions] = $repo->findAllSubmissionsByAssignment($assignmentId, 1, 10000);

            $matchMap = [];
            foreach ($submissions as $submission) {
                $date = $submission->getSentDate()?->format('Y-m-d_H-i') ?? 'unknown';
                $username = $submission->getUser()?->getUsername() ?? 'unknown';
                $title = $this->cleanFilename($submission->getTitle() ?? '');
                $title = preg_replace('/_[a-f0-9]{10,}$/', '', pathinfo($title, PATHINFO_FILENAME));
                $key = \sprintf('%s_%s_%s', $date, $username, $title);
                $matchMap[$key] = $submission;
            }

            $finder = new Finder();
            $finder->files()->in($destinationDir);

            $uploaded = 0;
            $skipped = [];

            foreach ($finder as $foundFile) {
                $filename = $foundFile->getFilename();
                $nameOnly = pathinfo($filename, PATHINFO_FILENAME);
                $nameOnly = preg_replace('/_[a-f0-9]{10,}$/', '', $nameOnly);

                $matched = false;
                foreach ($matchMap as $prefix => $submission) {
                    if ($nameOnly === $prefix) {
                        if ($submission->getCorrection()) {
                            $em->remove($submission->getCorrection());
                            $em->flush();
                        }

                        $uploadedFile = new UploadedFile(
                            $foundFile->getRealPath(),
                            $filename,
                            null,
                            null,
                            true
                        );

                        $correction = new CAssignmentCorrection();
                        $correction->setTitle($filename);
                        $correction->setUploadFile($uploadedFile);
                        $correction->setParentResourceNode($submission->getResourceNode()->getId());

                        $em->persist($correction);

                        $submission->setExtensions($filename);
                        $submission->setDescription('Correction uploaded');
                        $submission->setQualification(0);
                        $submission->setDateOfQualification(new DateTime());
                        $submission->setAccepted(true);
                        // Marks the submission as reviewed for MobileAssignmentSubmissionAccess::
                        // capabilities(), the same way CreateAssignmentCommentAction and
                        // CAssignmentPostStateProcessor do -- otherwise a corrected submission
                        // stays editable/deletable by its student.
                        $submission->setQualificatorId((int) $userHelper->getCurrent()?->getId());
                        $em->persist($submission);

                        $uploaded++;
                        $matched = true;

                        break;
                    }
                }

                if (!$matched) {
                    $skipped[] = $filename;
                }
            }

            $em->flush();
        } finally {
            (new Filesystem())->remove($destinationDir);
        }

        return new JsonResponse([
            'success' => true,
            'uploaded' => $uploaded,
            'skipped' => \count($skipped),
            'skipped_files' => $skipped,
        ]);
    }

    /**
     * Whether the current teacher follows the assignment, i.e. gets an e-mail when a
     * learner comments on one of its submissions.
     */
    #[Route('/{assignmentId}/follow', name: 'chamilo_core_assignment_follow_status', requirements: ['assignmentId' => '\d+'], methods: ['GET'])]
    public function getFollowStatus(
        int $assignmentId,
        CAssignmentFollowRepository $followRepository,
        UserHelper $userHelper,
        AssignmentSessionCoachAccess $sessionCoachAccess
    ): JsonResponse {
        [$assignment, $user] = $this->resolveFollowableAssignment($assignmentId, $userHelper, $sessionCoachAccess);

        return new JsonResponse(['following' => $followRepository->isFollowing($assignment, $user)]);
    }

    #[Route('/{assignmentId}/follow', name: 'chamilo_core_assignment_follow', requirements: ['assignmentId' => '\d+'], methods: ['POST'])]
    public function followAssignment(
        int $assignmentId,
        CAssignmentFollowRepository $followRepository,
        UserHelper $userHelper,
        AssignmentSessionCoachAccess $sessionCoachAccess
    ): JsonResponse {
        [$assignment, $user] = $this->resolveFollowableAssignment($assignmentId, $userHelper, $sessionCoachAccess);
        $followRepository->follow($assignment, $user);

        return new JsonResponse(['following' => true]);
    }

    #[Route('/{assignmentId}/follow', name: 'chamilo_core_assignment_unfollow', requirements: ['assignmentId' => '\d+'], methods: ['DELETE'])]
    public function unfollowAssignment(
        int $assignmentId,
        CAssignmentFollowRepository $followRepository,
        UserHelper $userHelper,
        AssignmentSessionCoachAccess $sessionCoachAccess
    ): JsonResponse {
        [$assignment, $user] = $this->resolveFollowableAssignment($assignmentId, $userHelper, $sessionCoachAccess);
        $followRepository->unfollow($assignment, $user);

        return new JsonResponse(['following' => false]);
    }

    #[Route('/ai/text-providers', name: 'chamilo_core_assignment_ai_text_providers', methods: ['GET'])]
    public function getAiTextProviders(
        SettingsManager $settingsManager,
        AiProviderFactory $aiProviderFactory,
        KernelInterface $kernel
    ): JsonResponse {
        $configJson = $settingsManager->getSetting('ai_helpers.ai_providers', true);

        $config = \is_string($configJson)
            ? (json_decode($configJson, true) ?? [])
            : (\is_array($configJson) ? $configJson : []);

        $providers = [];

        foreach ($config as $name => $cfg) {
            if (!\is_string($name) || !\is_array($cfg)) {
                continue;
            }

            // Only list providers that declare "text"
            if (!isset($cfg['text']) || !\is_array($cfg['text'])) {
                continue;
            }

            // Extra safety: only list providers that can be instantiated
            try {
                $aiProviderFactory->create($name);
                $providers[] = $name;
            } catch (Throwable $e) {
                // In debug, log why provider was not listed
                if ($kernel->isDebug()) {
                    error_log('[Assignments][AI][providers] Skipping provider "'.$name.'": '.$e->getMessage());
                }

                continue;
            }
        }

        sort($providers);

        return new JsonResponse(['providers' => $providers]);
    }

    #[Route('/submissions/{id}/ai-task-grader-default-prompt', name: 'chamilo_core_assignment_ai_task_grader_default_prompt', methods: ['GET'])]
    public function getAiTaskGraderDefaultPrompt(
        int $id,
        Request $request,
        CAssignmentRepository $repo,
        AiFeatureAccessHelper $aiFeatureAccessHelper,
    ): JsonResponse {
        $submission = $repo->find($id);
        if (!$submission) {
            return new JsonResponse(['error' => 'Submission not found.'], 404);
        }

        // Only editors should request the prompt (same rule as grading).
        $this->assertSubmissionContext($submission);
        $this->assertCanGradeWithAi($submission);

        if (!$aiFeatureAccessHelper->isFeatureEnabledForCourse(
            'task_grader',
            $this->getCourseIdFromResourceNode($submission->getResourceNode())
        )) {
            return new JsonResponse(['error' => 'AI task grader is not enabled for this course.'], 403);
        }

        $language = (string) ($request->query->get('language') ?? 'en');

        return new JsonResponse([
            'prompt' => $this->buildDefaultTaskGraderPrompt($submission, $language),
        ]);
    }

    #[Route('/submissions/{id}/ai-task-grade-capabilities', name: 'chamilo_core_assignment_ai_task_grade_capabilities', methods: ['GET'])]
    public function aiTaskGradeCapabilities(
        int $id,
        CAssignmentRepository $repo,
        ResourceNodeRepository $resourceNodeRepository,
        AiFeatureAccessHelper $aiFeatureAccessHelper,
    ): JsonResponse {
        $submission = $repo->find($id);
        if (!$submission) {
            return new JsonResponse(['success' => false, 'message' => 'Submission not found.'], 404);
        }

        $this->assertSubmissionContext($submission);
        $this->assertCanGradeWithAi($submission);

        if (!$aiFeatureAccessHelper->isFeatureEnabledForCourse(
            'task_grader',
            $this->getCourseIdFromResourceNode($submission->getResourceNode())
        )) {
            return new JsonResponse([
                'success' => false,
                'message' => 'AI task grader is not enabled for this course.',
            ], 403);
        }

        $studentText = trim((string) ($submission->getDescription() ?? ''));
        $hasText = '' !== $this->toPlainText($studentText);

        $meta = $this->getSubmissionFileMeta($submission, $resourceNodeRepository);

        $cap = [
            'success' => true,
            'hasText' => $hasText,
            'hasFile' => (bool) ($meta['hasFile'] ?? false),
            'filename' => (string) ($meta['filename'] ?? ''),
            'mimeType' => (string) ($meta['mimeType'] ?? ''),
            'extension' => (string) ($meta['extension'] ?? ''),
            'fileSize' => (int) ($meta['fileSize'] ?? 0),
            'documentSupported' => false,
            'textFileSupported' => false,
            'docxSupported' => false,
            'recommendedMode' => 'text',
            'reason' => '',
        ];

        if (!$cap['hasFile']) {
            $cap['recommendedMode'] = $hasText ? 'text' : 'text';
            $cap['reason'] = $hasText
                ? 'No file attached. AI will grade the text submission.'
                : 'No file attached and submission text is empty. AI will have little to grade.';

            return new JsonResponse($cap);
        }

        $filename = $cap['filename'];
        $mimeType = $cap['mimeType'];

        if ($this->isPdfForDocumentProcess($filename, $mimeType)) {
            $cap['documentSupported'] = true;
            $cap['recommendedMode'] = 'document';
            $cap['reason'] = 'PDF detected. AI will process the document.';

            return new JsonResponse($cap);
        }

        if ($this->isDocxFile($filename, $mimeType)) {
            $cap['docxSupported'] = true;
            $cap['recommendedMode'] = 'text';
            $cap['reason'] = 'DOCX detected. AI will extract the text content and grade it as text.';

            return new JsonResponse($cap);
        }

        if ($this->isPlainTextFile($filename, $mimeType)) {
            $cap['textFileSupported'] = true;
            $cap['recommendedMode'] = 'text';
            $cap['reason'] = 'Text-based file detected. AI will read the content and grade it as text.';

            return new JsonResponse($cap);
        }

        if ($this->isImageFile($filename, $mimeType)) {
            $cap['recommendedMode'] = $hasText ? 'text' : 'text';
            $cap['reason'] = 'Image detected. Image grading is not supported by the document processor. Please upload a PDF or paste text.';

            return new JsonResponse($cap);
        }

        $cap['recommendedMode'] = $hasText ? 'text' : 'text';
        $cap['reason'] = 'Unsupported file type. Please upload a PDF (recommended) or a text-based file.';

        return new JsonResponse($cap);
    }

    #[Route('/submissions/{id}/ai-task-grade', name: 'chamilo_core_assignment_ai_task_grade', methods: ['POST'])]
    public function aiTaskGrade(
        int $id,
        Request $request,
        CAssignmentRepository $repo,
        AiTaskGraderService $aiTaskGraderService,
        AiFeatureAccessHelper $aiFeatureAccessHelper,
    ): JsonResponse {
        $submission = $repo->find($id);
        if (!$submission) {
            return new JsonResponse(['success' => false, 'message' => 'Submission not found.'], 404);
        }

        $this->assertSubmissionContext($submission);
        $this->assertCanGradeWithAi($submission);

        if (!$aiFeatureAccessHelper->isFeatureEnabledForCourse(
            'task_grader',
            $this->getCourseIdFromResourceNode($submission->getResourceNode())
        )) {
            return new JsonResponse([
                'success' => false,
                'message' => 'AI task grader is not enabled for this course.',
            ], 403);
        }

        $teacher = $this->getUser();
        if (!$teacher instanceof User) {
            return new JsonResponse(['success' => false, 'message' => 'User is not authenticated.'], 401);
        }

        $data = json_decode($request->getContent(), true) ?? [];

        $providerName = trim((string) ($data['ai_provider'] ?? ''));
        $language = trim((string) ($data['language'] ?? 'en'));
        $requestedMode = trim((string) ($data['mode'] ?? 'auto')); // auto|text|document
        $userPrompt = trim((string) ($data['prompt'] ?? ''));

        if ('' === $providerName) {
            return new JsonResponse(['success' => false, 'message' => 'Missing ai_provider.'], 400);
        }

        $result = $aiTaskGraderService->gradeSubmission(
            submission: $submission,
            teacher: $teacher,
            options: [
                'ai_provider' => $providerName,
                'language' => $language,
                'mode' => $requestedMode,
                'prompt' => $userPrompt,
                'provider_options' => \is_array($data['options'] ?? null) ? $data['options'] : [],
                'teacher_notes' => (string) ($data['teacher_notes'] ?? ''),
                'rubric' => (string) ($data['rubric'] ?? ''),
            ]
        );

        $status = (int) ($result['httpStatus'] ?? 200);

        // Normalize payload (keep UI contract)
        if (true !== ($result['success'] ?? false)) {
            return new JsonResponse([
                'success' => false,
                'message' => (string) ($result['message'] ?? 'AI grading failed.'),
                'mode' => (string) ($result['mode'] ?? $requestedMode),
            ], $status);
        }

        return new JsonResponse([
            'success' => true,
            'feedback' => (string) ($result['feedback'] ?? ''),
            'suggestedScore' => $result['suggestedScore'] ?? null,
            'mode' => (string) ($result['mode'] ?? $requestedMode),
        ]);
    }

    /**
     * Only an assignment (a top-level folder, not a submission) can be followed, and only by
     * someone allowed to edit it (a teacher of its course, its creator or an admin, through the
     * EDIT vote) or by a coach of the request's session (sid) on the request's course (cid),
     * when that session holds the course and the assignment is available in it. A coach of
     * another session, or a teacher of another course, is refused.
     *
     * @return array{CAssignment, User}
     */
    private function resolveFollowableAssignment(
        int $assignmentId,
        UserHelper $userHelper,
        AssignmentSessionCoachAccess $sessionCoachAccess
    ): array {
        $assignment = $this->assignmentRepo->find($assignmentId);
        if (!$assignment instanceof CAssignment
            || 'folder' !== $assignment->getFiletype()
        ) {
            throw $this->createNotFoundException('Assignment not found.');
        }

        $user = $userHelper->getCurrent();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }

        if ($this->isGranted('EDIT', $assignment->getResourceNode())) {
            return [$assignment, $user];
        }

        if ($sessionCoachAccess->isCoachInSessionById(
            $assignment,
            $user,
            (int) $this->cidReqHelper->getCourseId(),
            (int) $this->cidReqHelper->getSessionId()
        )) {
            return [$assignment, $user];
        }

        throw $this->createAccessDeniedException();
    }

    private function findAssignmentContextLink(CAssignment $publication, Course $course, ?Session $session, ?CGroup $group): ?ResourceLink
    {
        foreach ($publication->getResourceNode()?->getResourceLinks() ?? [] as $link) {
            if ($link->getCourse()?->getId() === $course->getId()
                && $link->getSession()?->getId() === $session?->getId()
                && $link->getGroup()?->getIid() === $group?->getIid()
                && null === $link->getDeletedAt()
            ) {
                return $link;
            }
        }

        return null;
    }

    /**
     * An assignment of the course, or of the session, that the current user is allowed to open.
     */
    private function getReadableAssignment(int $assignmentId, CAssignmentRepository $repo, MobileAssignmentSubmissionAccess $submissionAccess): CAssignment
    {
        $course = $this->cidReqHelper->getCourseEntity();
        $session = $this->cidReqHelper->getSessionEntity();

        try {
            $managementContext = $submissionAccess->resolveCourseContext(
                $course->getId(),
                $session?->getId(),
            );
            $assignment = $submissionAccess->resolveVisibleAssignment(
                $assignmentId,
                $managementContext['course'],
                $managementContext['session'],
                (int) ($this->cidReqHelper->getGroupId() ?? 0),
            );
        } catch (AccessDeniedHttpException $exception) {
            $assignment = $repo->find($assignmentId);

            if (
                !$assignment instanceof CAssignment
                || 'folder' !== $assignment->getFiletype()
                || !$submissionAccess->hasExactCourseSessionLink($assignment, $course, $session)
            ) {
                throw new NotFoundHttpException('Assignment not found in the current course context.');
            }

            if (!$this->isGranted('VIEW', $assignment->getResourceNode())) {
                throw $exception;
            }
        }

        $this->assertPublicationContext($assignment);

        return $assignment;
    }

    private function assertPublicationContext(CAssignment $publication): void
    {
        $course = $this->cidReqHelper->getDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $group = $this->cidReqHelper->getDoctrineGroupEntity();
        if (null !== $session && (null === $course || !$session->hasCourse($course))) {
            throw $this->createNotFoundException('Assignment not found in the current course context.');
        }

        foreach ($publication->getResourceNode()?->getResourceLinks() ?? [] as $link) {
            if (null === $link->getCourse() || null !== $link->getDeletedAt()
                || (null !== $course && $link->getCourse()->getId() !== $course->getId())
                || $link->getSession()?->getId() !== $session?->getId()
                || (null !== $group && null !== $link->getGroup() && $link->getGroup()->getIid() !== $group->getIid())
            ) {
                continue;
            }
            if (null !== $course || null === $publication->getPublicationParent() || 'file' === $publication->getFiletype()) {
                return;
            }
        }

        throw $this->createNotFoundException('Assignment not found in the current course context.');
    }

    /**
     * ResourceNodeVoter grants a resource's creator every attribute, so DELETE/EDIT on the
     * submission's own node alone lets the owning student bypass the course/platform rules that
     * govern editing or deleting a submission (student_delete_own_publication, an already-reviewed
     * submission, work.block_assignment_edition, a locked session). A teacher -- who is not the
     * submission's creator -- is not subject to those student-only rules and keeps relying on the
     * EDIT/DELETE voter check alone.
     */
    private function assertNonTeacherCanActOnSubmission(
        CAssignment $submission,
        MobileAssignmentSubmissionAccess $submissionAccess,
        UserHelper $userHelper,
        bool $forDelete,
    ): void {
        if ($userHelper->isTeacherOfCurrentCourse()) {
            return;
        }

        $user = $userHelper->getCurrent();
        $course = $this->cidReqHelper->getCourseEntity();
        if (null === $user || null === $course) {
            throw $this->createAccessDeniedException();
        }
        $session = $this->cidReqHelper->getSessionEntity();

        if ($forDelete) {
            $submissionAccess->assertCanDelete($submission, $user, $course, $session);
        } else {
            $submissionAccess->assertCanEdit($submission, $user, $course, $session);
        }
    }

    /**
     * The AI task grader is a teacher-only tool: unlike DELETE/EDIT on the submission's own node
     * (which ResourceNodeVoter also grants to the submission's student creator), grading requires
     * EDIT on the parent assignment's node, which a student does not hold.
     */
    private function assertCanGradeWithAi(CAssignment $submission): void
    {
        $parent = $submission->getPublicationParent();
        if (!$parent instanceof CAssignment) {
            throw $this->createNotFoundException('Assignment submission not found.');
        }
        $this->denyAccessUnlessGranted('EDIT', $parent->getResourceNode());
    }

    /**
     * A text written online is kept twice, as the description and as an HTML file: both are changed. A file that was
     * uploaded is never touched.
     */
    private function updateSubmissionText(CAssignment $submission, string $text, CAssignmentRepository $repo, AssignmentHtmlSubmission $htmlSubmission): void
    {
        $current = (string) $submission->getDescription();
        $file = $submission->getResourceNode()?->getFirstResourceFile();
        $isWrittenOnline = '' !== $current
            && null !== $file
            && 'text/html' === $file->getMimeType()
            && $repo->getResourceFileContent($submission) === $htmlSubmission->createDocument($current);

        if ($isWrittenOnline) {
            $prepared = $htmlSubmission->prepare('text', $text);
            $repo->updateResourceFileContent($submission, $prepared['document']);
            $text = $prepared['description'];
        } elseif (str_contains($text, '<')) {
            $text = $htmlSubmission->sanitizeFragment($text);
        }

        $submission->setDescription($text);
    }

    private function assertSubmissionContext(CAssignment $submission): void
    {
        $parent = $submission->getPublicationParent();
        if ('file' !== $submission->getFiletype() || !$parent instanceof CAssignment || 'folder' !== $parent->getFiletype()) {
            throw $this->createNotFoundException('Assignment submission not found.');
        }
        $this->assertPublicationContext($parent);
        $this->assertPublicationContext($submission);
    }

    /**
     * Sanitize filenames.
     */
    private function cleanFilename(string $name): string
    {
        $name = str_replace([':', '\\', '/', '*', '?', '"', '<', '>', '|'], '_', $name);
        $name = preg_replace('/\s+/', '_', $name);
        $name = preg_replace('/[^\w\-\.]/u', '', $name);
        $name = preg_replace('/_+/', '_', $name);

        return trim($name, '_');
    }

    private function getCourseIdFromResourceNode(ResourceNode $resourceNode): int
    {
        foreach ($resourceNode->getResourceLinks() as $resourceLink) {
            $courseId = (int) ($resourceLink->getCourse()?->getId() ?? 0);
            if ($courseId > 0) {
                return $courseId;
            }
        }

        return 0;
    }

    private function buildDefaultTaskGraderPrompt(CAssignment $submission, string $language): string
    {
        $language = '' !== trim($language) ? $language : 'en';

        $max = $this->getMaxScore($submission);
        $maxText = null !== $max ? (string) $max : 'N/A';

        return \sprintf(
            "You are an assignment grader.\n".
            "Language: %s.\n".
            "Provide constructive feedback and actionable improvements.\n".
            "At the end, add a final line exactly like: SCORE: <number> (0 to %s).\n".
            'Return plain text only.',
            $language,
            $maxText
        );
    }

    private function buildTaskGraderContextBlock(
        CAssignment $submission,
        string $studentText,
        string $fileText,
        bool $hasFile
    ): string {
        $assignment = $submission->getPublicationParent();
        $assignmentTitle = $assignment?->getTitle() ?? 'Assignment';
        $assignmentInstructions = $this->toPlainText((string) ($assignment?->getDescription() ?? ''));

        $max = $this->getMaxScore($submission);

        $lines = [];
        $lines[] = 'ASSIGNMENT TITLE: '.$assignmentTitle;
        $lines[] = 'ASSIGNMENT INSTRUCTIONS:'.("\n".('' !== $assignmentInstructions ? $assignmentInstructions : '(none)'));
        if (null !== $max) {
            $lines[] = 'MAX SCORE: '.$max;
        }

        if ('' !== trim($studentText)) {
            $lines[] = 'STUDENT SUBMISSION (TEXT):'.("\n".$studentText);
        } else {
            $lines[] = 'STUDENT SUBMISSION (TEXT): (empty)';
        }

        if ('' !== trim($fileText)) {
            $lines[] = 'STUDENT SUBMISSION (FILE CONTENT):'.("\n".$this->safeTruncateText($fileText, 12000));
        } elseif ($hasFile) {
            $lines[] = 'STUDENT SUBMISSION (DOCUMENT): An attached file is available.';
        }

        return implode("\n\n", $lines);
    }

    private function getSubmissionFileMeta(CAssignment $submission, ResourceNodeRepository $resourceNodeRepository): array
    {
        $node = $submission->getResourceNode();
        if (null === $node) {
            return ['hasFile' => false];
        }

        $rf = $node->getFirstResourceFile();
        if (null === $rf) {
            return ['hasFile' => false];
        }

        $filename = (string) ($rf->getOriginalName() ?? 'submission.bin');
        $mimeType = (string) ($rf->getMimeType() ?? 'application/octet-stream');
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        $size = 0;
        if (method_exists($rf, 'getSize')) {
            $size = (int) ($rf->getSize() ?? 0);
        }

        return [
            'hasFile' => true,
            'filename' => $filename,
            'mimeType' => $mimeType,
            'extension' => $ext,
            'fileSize' => $size,
        ];
    }

    private function isPdfForDocumentProcess(string $filename, string $mimeType): bool
    {
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        if ('pdf' === $ext) {
            return true;
        }

        return 'application/pdf' === strtolower(trim($mimeType));
    }

    private function isDocxFile(string $filename, string $mimeType): bool
    {
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        if ('docx' === $ext) {
            return true;
        }

        return str_contains(strtolower($mimeType), 'officedocument.wordprocessingml.document');
    }

    private function isPlainTextFile(string $filename, string $mimeType): bool
    {
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $mime = strtolower(trim($mimeType));

        $allowedExt = ['txt', 'md', 'markdown', 'html', 'htm', 'json', 'xml', 'yaml', 'yml', 'csv', 'log', 'ini', 'env'];
        if (\in_array($ext, $allowedExt, true)) {
            return true;
        }

        return str_starts_with($mime, 'text/');
    }

    private function isImageFile(string $filename, string $mimeType): bool
    {
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        if (\in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tiff'], true)) {
            return true;
        }

        return str_starts_with(strtolower(trim($mimeType)), 'image/');
    }

    private function safeTruncateText(string $s, int $maxChars = 12000): string
    {
        $s = trim($s);
        if (mb_strlen($s) <= $maxChars) {
            return $s;
        }

        return mb_substr($s, 0, $maxChars)."\n\n[...truncated...]";
    }

    private function toPlainText(string $html): string
    {
        $s = trim($html);
        if ('' === $s) {
            return '';
        }

        $s = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $s);
        $s = preg_replace('/<\/(p|div|li|h[1-6])\s*>/i', "\n", $s);

        $s = strip_tags($s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5);

        $s = preg_replace("/[ \t]+\n/", "\n", $s);
        $s = preg_replace("/\n{3,}/", "\n\n", $s);

        return trim($s);
    }

    private function getMaxScore(CAssignment $submission): ?float
    {
        $assignment = $submission->getPublicationParent();
        if (null === $assignment) {
            return null;
        }

        $raw = $assignment->getQualification();
        if (null === $raw || '' === (string) $raw) {
            return null;
        }

        $n = (float) $raw;
        if ($n <= 0) {
            return null;
        }

        return $n;
    }

    /**
     * @return array{0: CAssignment, 1: list<CAssignment>}
     */
    private function assignmentSubmissionsForTeacherExport(int $id, CAssignmentRepository $repo): array
    {
        $assignment = $repo->find($id);

        if (!$assignment instanceof CAssignment) {
            throw $this->createNotFoundException('Assignment not found');
        }

        // Teacher-only export: must be allowed to edit the assignment's course resource.
        $this->assertPublicationContext($assignment);
        $this->denyAccessUnlessGranted('EDIT', $assignment->getResourceNode());

        [$submissions] = $repo->findAllSubmissionsByAssignment(
            assignmentId: $assignment->getIid(),
            page: 1,
            itemsPerPage: 10000
        );

        $list = [];
        foreach ($submissions as $submission) {
            if ($submission instanceof CAssignment) {
                $list[] = $submission;
            }
        }

        return [$assignment, $list];
    }
}
