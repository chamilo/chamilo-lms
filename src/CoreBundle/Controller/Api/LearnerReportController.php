<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Attendance;
use Certificate;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdfHttpClient;
use Chamilo\CoreBundle\Controller\BaseController;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Repository\GradebookCertificateRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingContext;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingContextResolver;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingQueryService;
use Chamilo\CoreBundle\Service\GlobalReporting\LearnerLearningPathReport;
use Chamilo\CoreBundle\Service\GlobalReporting\LearnerMessageTracking;
use Chamilo\CoreBundle\Service\GlobalReporting\LearnerReportPdf;
use Chamilo\CoreBundle\Service\GlobalReporting\LearnerWorkTime;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Repository\CLpRepository;
use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Mpdf\Output\Destination;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The pages opened from the report of a learner: their attendances, their messages with another user, their attempts in a
 * learning path and their general certificate.
 */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/api/global-reporting/learners/{userId}', requirements: ['userId' => '\d+'])]
final class LearnerReportController extends BaseController
{
    public function __construct(
        private readonly GlobalReportingContextResolver $contextResolver,
        private readonly GlobalReportingQueryService $queryService,
        private readonly LearnerMessageTracking $messageTracking,
        private readonly LearnerLearningPathReport $learningPathReport,
        private readonly LearnerWorkTime $workTime,
        private readonly LearnerReportPdf $reportPdf,
        private readonly CLpRepository $lpRepository,
        private readonly SessionRepository $sessionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly CourseRepository $courseRepository,
        private readonly GradebookCertificateRepository $certificateRepository,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * The attendances of the learner in every course between two dates, the last week by default.
     */
    #[Route('/attendances', name: 'global_reporting_learner_attendances', methods: ['GET'])]
    public function attendances(int $userId, Request $request): JsonResponse
    {
        $context = $this->contextResolver->resolve();
        $learner = $this->getLearner($context, $userId);
        if (
            !$context->isAdministrator
            && !$context->isHumanResourcesManager
            && !\in_array($context->currentUserId(), $this->userRepository->getStudentBossIds($userId), true)
        ) {
            throw new AccessDeniedHttpException('You cannot see the attendances of this learner.');
        }

        $start = $this->getDate($request, 'from', 'today -1 week');
        $end = $this->getDate($request, 'to', 'today 23:59');
        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }
        $period = ['from' => $start->format('Y-m-d H:i'), 'to' => $end->format('Y-m-d H:i')];

        $utc = new DateTimeZone('UTC');
        $items = [];
        foreach ((new Attendance())->getCoursesWithAttendance($userId, $start->setTimezone($utc), $end->setTimezone($utc)) as $day) {
            foreach ($day as $row) {
                $courseId = (int) $row['courseId'];
                $sessionId = (int) $row['session'];
                $items[] = [
                    'date' => (string) $row[1],
                    'course' => (string) $row['courseTitle'],
                    'session' => (string) $row['sessionName'],
                    'present' => 1 === (int) $row[0],
                    'url' => $this->getAttendanceUrl($context, $userId, $courseId, $sessionId),
                ];
            }
        }

        return $this->json([
            'user' => $this->nameConventionHelper->getPersonName($learner),
            ...$period,
            'items' => $items,
        ]);
    }

    /**
     * The messages between the learner and another user.
     */
    #[Route('/conversations/{contactId}', name: 'global_reporting_learner_conversation', requirements: ['contactId' => '\d+'], methods: ['GET'])]
    public function conversation(int $userId, int $contactId, Request $request): JsonResponse
    {
        if (!$this->messageTracking->canTrack($this->contextResolver->resolve(), $userId)) {
            throw new AccessDeniedHttpException('You cannot track the messages of this learner.');
        }
        $learner = $this->userRepository->find($userId) ?? throw new NotFoundHttpException('User not found.');
        $contact = $this->userRepository->find($contactId) ?? throw new NotFoundHttpException('User not found.');

        return $this->json([
            'user' => $this->nameConventionHelper->getPersonName($learner),
            'contact' => $this->nameConventionHelper->getPersonName($contact),
            'messages' => $this->messageTracking->getConversation($userId, $contactId, $request->query->getInt('sid')),
        ]);
    }

    /**
     * Replaces the general certificate of the learner (the one of no assessment) by a new one, as a PDF file.
     */
    #[Route('/certificate', name: 'global_reporting_learner_certificate', methods: ['POST'])]
    public function certificate(int $userId): Response
    {
        $context = $this->contextResolver->resolve();
        $this->getLearner($context, $userId);
        if ($context->currentUserId() === $userId && !$context->isAdministrator) {
            throw new AccessDeniedHttpException('You cannot generate your own certificate.');
        }

        $this->certificateRepository->deleteCertificateAndRelatedFiles($userId, 0);
        $html = (string) ((new Certificate(0, $userId))->certificate_data['file_content'] ?? '');
        if ('' === $html) {
            throw new NotFoundHttpException('The certificate could not be generated.');
        }

        $landscape = 'portrait' !== $this->settingsManager->getSetting('certificate.certificate_pdf_orientation', true);
        $pdf = new SafeMpdf([
            'tempDir' => sys_get_temp_dir(),
            'mode' => 'utf-8',
            'format' => $landscape ? 'A4-L' : 'A4',
            'orientation' => $landscape ? 'L' : 'P',
            'margin_left' => 0,
            'margin_right' => 0,
            'margin_top' => 0,
            'margin_bottom' => 0,
            'margin_header' => 0,
            'margin_footer' => 0,
        ], SafeMpdfHttpClient::container());
        $pdf->WriteHTML($html);

        return new Response($pdf->Output('', Destination::STRING_RETURN), headers: [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="certificate_'.$userId.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The attempts of the learner in a learning path of a course (courseId, sessionId).
     */
    #[Route('/learning-paths/{lpId}', name: 'global_reporting_learner_learning_path', requirements: ['lpId' => '\d+'], methods: ['GET'])]
    public function learningPath(int $userId, int $lpId, Request $request): JsonResponse
    {
        $context = $this->contextResolver->resolve();
        [$learner, $lp, $course, $session] = $this->getLearningPathContext($context, $userId, $lpId, $request);

        return $this->json($this->learningPathReport->getReport($context, $lp, $course, $session, $learner));
    }

    /**
     * The answers of a SCORM attempt.
     */
    #[Route('/learning-paths/{lpId}/attempts/{itemViewId}.pdf', name: 'global_reporting_learner_scorm_attempt', requirements: ['lpId' => '\d+', 'itemViewId' => '\d+'], methods: ['GET'])]
    public function scormAttempt(int $userId, int $lpId, int $itemViewId, Request $request): BinaryFileResponse
    {
        $context = $this->contextResolver->resolve();
        [$learner, $lp, $course, $session] = $this->getLearningPathContext($context, $userId, $lpId, $request);
        if (!$this->learningPathReport->canOpenResults($context, $userId, (int) $course->getId(), (int) $session?->getId())) {
            throw new AccessDeniedHttpException('You cannot export the results of this learner.');
        }

        // Only an attempt of this learner in this learning path, course and session.
        $itemView = $this->entityManager->find(CLpItemView::class, $itemViewId);
        $view = $itemView?->getView();
        if (
            null === $itemView
            || $view->getUser()->getId() !== $learner->getId()
            || $view->getLp()->getIid() !== $lp->getIid()
            || $view->getCourse()->getId() !== $course->getId()
            || $view->getSession()?->getId() !== $session?->getId()
        ) {
            throw new NotFoundHttpException('Attempt not found.');
        }

        $report = $this->learningPathReport->getReport($context, $lp, $course, $session, $learner);
        $startTime = max(0, (int) $itemView->getStartTime());
        $path = $this->reportPdf->write('learner_scorm_attempt.html.twig', $learner, [
            'title' => $lp->getTitle(),
            'subtitle' => '',
            'attempt' => $itemView->getViewCount(),
            'seconds' => (int) $itemView->getTotalTime(),
            'startDate' => api_get_local_time($startTime),
            'endDate' => api_get_local_time($startTime + (int) $itemView->getTotalTime()),
            'hideTime' => $report->hideTime,
            'results' => $this->learningPathReport->getScormResults($report, $itemView),
        ]);
        $response = new BinaryFileResponse($path, headers: ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store']);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'learning-path-'.$lpId.'-attempt-'.$itemViewId.'.pdf');

        return $response->deleteFileAfterSend();
    }

    /**
     * Adds the time that an assignment is worth to the time of the learner in the course, or removes it.
     */
    #[Route('/assignments/{assignmentId}/work-time', name: 'global_reporting_learner_work_time', requirements: ['assignmentId' => '\d+'], methods: ['POST'])]
    public function workTime(int $userId, int $assignmentId, Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        $payload = \is_array($payload) ? $payload : [];
        $action = (string) ($payload['action'] ?? '');
        if (!\in_array($action, ['add', 'remove'], true)) {
            throw new BadRequestHttpException('Unknown action.');
        }

        $courseId = (int) ($payload['courseId'] ?? 0);
        $sessionId = (int) ($payload['sessionId'] ?? 0);
        if (!$this->workTime->canEdit($this->contextResolver->resolve(), $userId, $courseId, $sessionId)) {
            throw new AccessDeniedHttpException('You cannot change the working time of this learner.');
        }

        // Only an assignment that the learner handed in, in this course and session.
        $course = $this->courseRepository->find($courseId);
        $session = $sessionId > 0 ? $this->sessionRepository->find($sessionId) : null;
        $results = $this->entityManager->getRepository(CAssignment::class)->findBy(['publicationParent' => $assignmentId, 'user' => $userId]);
        $links = null === $course ? [] : array_filter(
            $results,
            static fn (CAssignment $result): bool => null !== $result->getResourceNode()?->getResourceLinkByContext($course, $session),
        );
        if ([] === $links) {
            throw new NotFoundHttpException('Assignment not found.');
        }

        if (!$this->workTime->change('add' === $action, $assignmentId, $userId, $courseId, $sessionId)) {
            throw new NotFoundHttpException('There is no working time to change.');
        }

        return $this->json(['updated' => true]);
    }

    /**
     * @return array{User, CLp, Course, ?Session}
     */
    private function getLearningPathContext(GlobalReportingContext $context, int $userId, int $lpId, Request $request): array
    {
        $courseId = $request->query->getInt('courseId');
        $sessionId = $request->query->getInt('sessionId');
        if (!$this->learningPathReport->canView($context, $userId, $courseId, $sessionId)) {
            throw new AccessDeniedHttpException('The requested learner is outside your reporting scope.');
        }

        $learner = $this->userRepository->find($userId);
        $lp = $this->lpRepository->find($lpId);
        $course = $this->courseRepository->find($courseId);
        $session = $sessionId > 0 ? $this->sessionRepository->find($sessionId) : null;
        if (null === $learner || !$lp instanceof CLp || null === $course || ($sessionId > 0 && null === $session)) {
            throw new NotFoundHttpException('Learning path not found.');
        }

        // The learning path must be one of the course, or of the session.
        $node = $lp->getResourceNode();
        if (null === $node?->getResourceLinkByContext($course, $session) && null === $node?->getResourceLinkByContext($course)) {
            throw new NotFoundHttpException('Learning path not found.');
        }

        return [$learner, $lp, $course, $session];
    }

    private function getLearner(GlobalReportingContext $context, int $userId): User
    {
        if (
            !($context->isAdministrator || $context->isHumanResourcesManager || $context->canViewGlobalReports || $context->isStudentBoss)
            || !$this->queryService->isUserInScope($context, $userId)
        ) {
            throw new AccessDeniedHttpException('The requested learner is outside your reporting scope.');
        }

        return $this->userRepository->find($userId) ?? throw new NotFoundHttpException('User not found.');
    }

    /**
     * A date and time of the time zone of the current user.
     */
    private function getDate(Request $request, string $name, string $default): DateTime
    {
        $timezone = new DateTimeZone(api_get_timezone());
        $value = $request->query->getString($name);
        if ('' === $value) {
            return new DateTime($default, $timezone);
        }

        $date = DateTime::createFromFormat('!Y-m-d H:i', $value, $timezone);
        if (false === $date || $date->format('Y-m-d H:i') !== $value) {
            throw new BadRequestHttpException('The dates must have the format YYYY-MM-DD HH:MM.');
        }

        return $date;
    }

    /**
     * The human resources managers of the course have their own attendance page. The others do not enter the course.
     */
    private function getAttendanceUrl(GlobalReportingContext $context, int $userId, int $courseId, int $sessionId): ?string
    {
        $query = http_build_query(['cid' => $courseId, 'sid' => $sessionId, 'gid' => 0]);
        if ($context->isAdministrator) {
            $nodeId = $this->courseRepository->find($courseId)?->getResourceNode()?->getId();

            return null === $nodeId ? null : '/resources/attendance/'.$nodeId.'/?'.$query;
        }

        return api_is_hrm_of_course($courseId, $sessionId)
            ? '/main/attendance/index.php?'.$query.'&student_id='.$userId
            : null;
    }
}
