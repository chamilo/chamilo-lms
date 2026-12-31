<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Controller\BaseController;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingContextResolver;
use Chamilo\CoreBundle\Service\GlobalReporting\LearnerActivityReport;
use Chamilo\CoreBundle\Service\GlobalReporting\LearnerReportPdf;
use Chamilo\CoreBundle\Service\GlobalReporting\SessionLearnerReport;
use Chamilo\CoreBundle\Service\GlobalReporting\SessionLearningPathResults;
use DateTimeImmutable;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use ZipArchive;

/**
 * The PDF certificates of the learner reports: the activity of a learner between two dates, and their results in a
 * session.
 */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class LearnerReportPdfController extends BaseController
{
    /**
     * The template and the title of each report about the learning paths of a session.
     */
    private const array LEARNING_PATH_REPORTS = [
        'learning-path-results' => ['learner_learning_path_results.html.twig', 'Test result'],
        'learning-path-certificate' => ['learner_learning_path_certificate.html.twig', 'Certificate of achievement per learning path'],
        'learning-path-tests' => ['learner_learning_path_tests.html.twig', 'Learning path results'],
    ];

    public function __construct(
        private readonly GlobalReportingContextResolver $contextResolver,
        private readonly LearnerActivityReport $activityReport,
        private readonly SessionLearnerReport $sessionReport,
        private readonly SessionLearningPathResults $learningPathResults,
        private readonly LearnerReportPdf $pdf,
        private readonly UserRepository $userRepository,
        private readonly SessionRepository $sessionRepository,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * The learner and the dates that the form proposes.
     */
    #[Route('/api/global-reporting/learners/{userId}/activity-report', name: 'global_reporting_learner_activity', requirements: ['userId' => '\d+'], methods: ['GET'])]
    public function activity(int $userId, Request $request): JsonResponse
    {
        $learner = $this->getActivityLearner($userId, $request);

        return $this->json(['user' => $learner->getFullName(), ...$this->activityReport->getDefaultDates($userId)]);
    }

    #[Route('/api/global-reporting/learners/{userId}/activity-report.pdf', name: 'global_reporting_learner_activity_pdf', requirements: ['userId' => '\d+'], methods: ['GET'])]
    public function activityPdf(int $userId, Request $request): BinaryFileResponse
    {
        $learner = $this->getActivityLearner($userId, $request);
        $from = $this->getDay($request, 'from');
        $to = $this->getDay($request, 'to');
        if ($from > $to) {
            throw new BadRequestHttpException('The start date is after the end date.');
        }

        $byDay = 'day' === $request->query->getString('mode');
        $context = [
            'title' => $this->translator->trans($byDay ? 'Certificate of achievement by day' : 'Certificate of achievement'),
            'subtitle' => $this->translator->trans('From').': '.$from->format('d/m/Y').' - '.$this->translator->trans('Until').': '.$to->format('d/m/Y'),
            'extractedAt' => api_get_local_time(),
        ];
        $path = $byDay
            ? $this->pdf->write('learner_activity_days.html.twig', $learner, [
                ...$context,
                'reduced' => $request->query->getBoolean('reduced'),
                'days' => $this->activityReport->getDays($userId, $from->format('Y-m-d'), $to->format('Y-m-d')),
            ])
            : $this->pdf->write('learner_activity_summary.html.twig', $learner, [
                ...$context,
                'summary' => $this->activityReport->getSummary($userId, $from->format('Y-m-d'), $to->format('Y-m-d')),
            ]);

        return $this->download(
            $path,
            mb_strtoupper($learner->getLastname().'_'.$learner->getFirstname()).'_'.api_get_local_time().'.pdf',
            'application/pdf'
        );
    }

    #[Route('/api/global-reporting/sessions/{sessionId}/learner-report.pdf', name: 'global_reporting_session_learner_pdf', requirements: ['sessionId' => '\d+'], methods: ['GET'])]
    public function sessionLearnerPdf(int $sessionId, Request $request): BinaryFileResponse
    {
        $session = $this->getSession($sessionId);
        $userId = $request->query->getInt('userId');
        if (!$this->sessionReport->canExportLearner($this->contextResolver->resolve(), $session, $userId)) {
            throw new AccessDeniedHttpException('You cannot export the results of this session.');
        }
        $learner = $this->userRepository->find($userId) ?? throw new NotFoundHttpException('User not found.');

        $title = self::LEARNING_PATH_REPORTS[$request->query->getString('type')][1] ?? null;

        return $this->download(
            $this->writeSessionReport($session, $learner, $request),
            $session->getTitle().'_'.$learner->getFullName().(null === $title ? '' : '_'.$this->translator->trans($title)).'.pdf',
            'application/pdf'
        );
    }

    /**
     * One PDF per learner of the session.
     */
    #[Route('/api/global-reporting/sessions/{sessionId}/learner-reports.zip', name: 'global_reporting_session_learners_zip', requirements: ['sessionId' => '\d+'], methods: ['GET'])]
    public function sessionLearnersZip(int $sessionId, Request $request): BinaryFileResponse
    {
        $session = $this->getSession($sessionId);
        if (!$this->sessionReport->canExportSession($this->contextResolver->resolve(), $session)) {
            throw new AccessDeniedHttpException('You cannot export the results of this session.');
        }
        $learners = $this->sessionReport->getLearners($session);
        if ([] === $learners) {
            throw new NotFoundHttpException('No results found');
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'session_report_');
        $zip = new ZipArchive();
        if (true !== $zip->open($path, ZipArchive::OVERWRITE)) {
            throw new RuntimeException('Unable to create the ZIP file.');
        }
        $files = [];
        foreach ($learners as $learner) {
            $name = $this->cleanFileName($learner->getFullName());
            if (isset($files[$name])) {
                $name .= '_'.$learner->getId();
            }
            $files[$name] = $this->writeSessionReport($session, $learner, $request);
            $zip->addFile($files[$name], $name.'.pdf');
        }
        $zip->close();
        array_map(unlink(...), $files);

        return $this->download($path, $session->getTitle().'_'.api_get_local_time().'.zip', 'application/zip');
    }

    private function writeSessionReport(Session $session, User $learner, Request $request): string
    {
        $type = $request->query->getString('type', 'attendance');
        if (isset(self::LEARNING_PATH_REPORTS[$type])) {
            [$template, $title] = self::LEARNING_PATH_REPORTS[$type];

            return $this->pdf->write($template, $learner, [
                'title' => $this->translator->trans($title),
                'subtitle' => $session->getTitle(),
                'courses' => $this->learningPathResults->getCourses($session, $learner, 'learning-path-results' === $type),
                'report' => 'learning-path-certificate' === $type ? $this->sessionReport->build($session, $learner) : null,
            ]);
        }

        $attendance = 'attendance' === $type;

        return $this->pdf->write('learner_session_report.html.twig', $learner, [
            'title' => $this->translator->trans($attendance ? 'Attestation of attendance' : 'Certificate of achievement'),
            'subtitle' => $session->getTitle(),
            'attendance' => $attendance,
            'hideConnectionTime' => $request->query->getBoolean('hideConnectionTime'),
            'report' => $this->sessionReport->build($session, $learner),
        ]);
    }

    private function getActivityLearner(int $userId, Request $request): User
    {
        if (!$this->activityReport->canView(
            $this->contextResolver->resolve(),
            $userId,
            $request->query->getInt('cid'),
            $request->query->getInt('sid')
        )) {
            throw new AccessDeniedHttpException('The requested learner is outside your reporting scope.');
        }

        return $this->userRepository->find($userId) ?? throw new NotFoundHttpException('User not found.');
    }

    private function getSession(int $sessionId): Session
    {
        return $this->sessionRepository->find($sessionId) ?? throw new NotFoundHttpException('Session not found.');
    }

    private function getDay(Request $request, string $name): DateTimeImmutable
    {
        $value = $request->query->getString($name);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (false === $day || $day->format('Y-m-d') !== $value) {
            throw new BadRequestHttpException('The dates must have the format YYYY-MM-DD.');
        }

        return $day;
    }

    private function download(string $path, string $name, string $contentType): BinaryFileResponse
    {
        $response = new BinaryFileResponse($path, headers: ['Content-Type' => $contentType]);
        $name = $this->cleanFileName($name);
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $name,
            preg_replace('/[^\x20-\x7e]|%/', '_', $name)
        );
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->deleteFileAfterSend();

        return $response;
    }

    private function cleanFileName(string $name): string
    {
        return (string) preg_replace('#[/\\\:*?"<>|\x00-\x1f]+#', '-', $name);
    }
}
