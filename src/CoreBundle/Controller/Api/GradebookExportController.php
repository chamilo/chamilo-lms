<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\ApiResource\Gradebook\GradebookReport;
use Chamilo\CoreBundle\Dto\Gradebook\GradebookContext;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\Gradebook\GradebookEvaluationResultsHelper;
use Chamilo\CoreBundle\Helpers\Gradebook\GradebookLearnerReportHelper;
use Chamilo\CoreBundle\Helpers\Gradebook\GradebookReportHelper;
use Chamilo\CoreBundle\Service\Gradebook\GradebookExportService;
use Chamilo\CoreBundle\State\Gradebook\GradebookContextResolver;
use Chamilo\CoreBundle\State\Gradebook\GradebookCriteriaFactory;
use Doctrine\ORM\EntityManagerInterface;
use IntlDateFormatter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const PHP_SESSION_ACTIVE;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route(
    '/api/gradebook/export/{scope}.{format}',
    name: 'gradebook_export',
    requirements: [
        'scope' => 'flat|evaluation|learner|students',
        'format' => 'csv|xls|docx|pdf|xml',
    ],
    methods: ['GET'],
)]
final readonly class GradebookExportController
{
    public function __construct(
        private GradebookReportHelper $reportHelper,
        private GradebookLearnerReportHelper $learnerReportHelper,
        private GradebookEvaluationResultsHelper $evaluationResultsHelper,
        private GradebookContextResolver $contextResolver,
        private GradebookCriteriaFactory $criteriaFactory,
        private GradebookExportService $exportService,
        private EntityManagerInterface $entityManager,
        private TranslatorInterface $translator,
    ) {}

    public function __invoke(Request $request, string $scope, string $format): Response
    {
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        $course = $this->getCourse($request);

        return match ($scope) {
            'flat' => $this->exportFlat($request, $format, $course),
            'evaluation' => $this->exportEvaluation($request, $format, $course),
            'learner' => $this->exportLearner($request, $format, $course),
            'students' => $this->exportStudents($request, $format, $course),
            default => throw new BadRequestHttpException('Unsupported Gradebook export scope.'),
        };
    }

    private function exportFlat(Request $request, string $format, Course $course): Response
    {
        if (!\in_array($format, ['csv', 'xls', 'docx', 'pdf'], true)) {
            throw new BadRequestHttpException('The requested format is not supported for the Gradebook list view.');
        }

        $context = $this->contextResolver->resolve($request);
        $report = $this->reportHelper->buildReport(
            $context,
            $this->criteriaFactory->reportFrom($request, exportAll: true, includeScores: true),
        );
        if ('pdf' === $format && true === ($report->settings['hidePdfReportButton'] ?? false)) {
            throw new AccessDeniedHttpException('Gradebook PDF reports are disabled by platform settings.');
        }

        return $this->exportService->createFlatResponse(
            $report,
            $format,
            $course->getTitle(),
            $this->flatPdfSummary($context, $report),
            'portrait' === $request->query->get('orientation'),
            $request->query->getBoolean('onlyTotals'),
        );
    }

    /**
     * @return array<string, string>
     */
    private function flatPdfSummary(GradebookContext $context, GradebookReport $report): array
    {
        $session = $context->session;
        $start = $session?->getAccessStartDate();
        $end = $session?->getAccessEndDate();

        return [
            $this->translator->trans('Trainer') => $context->user->getFullName(),
            $this->translator->trans('Session') => $session?->getTitle() ?? '',
            $this->translator->trans('Period') => null !== $start && null !== $end
                ? \sprintf(
                    $this->translator->trans('From %s to %s'),
                    DateTimeHelper::formatLocal($start, IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT),
                    DateTimeHelper::formatLocal($end, IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT),
                )
                : '',
            $this->translator->trans('Course') => $context->course->getTitle().' ('.$context->course->getCode().')',
            $this->translator->trans('Category') => ($report->category['parentId'] ?? 0) > 0
                ? (string) ($report->category['title'] ?? '')
                : '',
            $this->translator->trans('Date') => DateTimeHelper::formatLocal(
                DateTimeHelper::nowUtc(),
                IntlDateFormatter::LONG,
                IntlDateFormatter::SHORT,
            ),
        ];
    }

    private function exportEvaluation(Request $request, string $format, Course $course): Response
    {
        if (!\in_array($format, ['csv', 'xml', 'pdf'], true)) {
            throw new BadRequestHttpException('The requested format is not supported for manual evaluation results.');
        }

        $context = $this->contextResolver->resolve($request);

        return $this->exportService->createEvaluationResponse(
            $this->evaluationResultsHelper->buildReport($context, $this->criteriaFactory->evaluationResultsFrom($request)),
            $format,
            $course->getTitle(),
            $context->user->getFullName(),
            $context->session?->getTitle() ?? '',
        );
    }

    private function exportLearner(Request $request, string $format, Course $course): Response
    {
        if ('pdf' !== $format) {
            throw new BadRequestHttpException('Detailed learner reports can only be exported as PDF.');
        }

        $report = $this->learnerReportHelper->buildReport(
            $this->contextResolver->resolve($request),
            $this->criteriaFactory->learnerReportFrom($request),
        );
        if (!$report->canManage && true === ($report->settings['hidePdfReportButton'] ?? false)) {
            throw new AccessDeniedHttpException('Gradebook PDF reports are disabled by platform settings.');
        }

        return $this->exportService->createLearnerPdfResponse($report, $course->getTitle());
    }

    private function exportStudents(Request $request, string $format, Course $course): Response
    {
        if ('pdf' !== $format) {
            throw new BadRequestHttpException('The learner summary can only be exported as PDF.');
        }

        $resolved = $this->contextResolver->resolve($request);
        $report = $this->reportHelper->buildReport(
            $resolved,
            $this->criteriaFactory->reportFrom($request, exportAll: true, includeScores: false),
        );
        $reports = [];
        foreach ($report->rows as $row) {
            $user = \is_array($row['user'] ?? null) ? $row['user'] : [];
            $userId = (int) ($user['id'] ?? 0);
            if ($userId <= 0) {
                continue;
            }
            $reports[] = $this->learnerReportHelper->buildReport(
                $resolved,
                $this->criteriaFactory->learnerReportFrom($request, $userId),
            );
        }

        return $this->exportService->createStudentsPdfResponse(
            $reports,
            $course->getTitle(),
            (string) ($report->category['title'] ?? ''),
        );
    }

    private function getCourse(Request $request): Course
    {
        $courseId = $request->query->getInt('cid');
        if ($courseId <= 0) {
            throw new BadRequestHttpException('A valid course id is required.');
        }

        $course = $this->entityManager->getRepository(Course::class)->find($courseId);
        if (!$course instanceof Course) {
            throw new BadRequestHttpException('The requested course was not found.');
        }

        return $course;
    }
}
