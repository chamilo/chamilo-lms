<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\ApiResource\Gradebook\GradebookReport;
use Chamilo\CoreBundle\Dto\Gradebook\GradebookContext;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\Gradebook\GradebookEvaluationResultsHelper;
use Chamilo\CoreBundle\Helpers\Gradebook\GradebookLearnerGradesHelper;
use Chamilo\CoreBundle\Helpers\Gradebook\GradebookLearnerReportHelper;
use Chamilo\CoreBundle\Helpers\Gradebook\GradebookReportHelper;
use Chamilo\CoreBundle\Helpers\ThemeHelper;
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
        'scope' => 'flat|evaluation|learner|grades|students',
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
        private GradebookLearnerGradesHelper $learnerGradesHelper,
        private ThemeHelper $themeHelper,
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
            'grades' => $this->exportGrades($request, $format),
            'students' => $this->exportStudents($request, $format),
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

    /**
     * The grades of one learner: the same table, statistics and chart as exportStudents().
     */
    private function exportGrades(Request $request, string $format): Response
    {
        if ('pdf' !== $format) {
            throw new BadRequestHttpException('The grades of a learner can only be exported as PDF.');
        }

        $context = $this->contextResolver->resolve($request);
        if (!$context->canManage
            && $this->contextResolver->isSettingEnabled('gradebook.gradebook_hide_pdf_report_button')
        ) {
            throw new AccessDeniedHttpException('Gradebook PDF reports are disabled by platform settings.');
        }
        $userId = $request->query->getInt('userId');

        return $this->createGradesResponse($request, $context, [$userId > 0 ? $userId : (int) $context->user->getId()]);
    }

    private function exportStudents(Request $request, string $format): Response
    {
        if ('pdf' !== $format) {
            throw new BadRequestHttpException('The learner summary can only be exported as PDF.');
        }

        $context = $this->contextResolver->resolve($request);
        $report = $this->reportHelper->buildReport(
            $context,
            $this->criteriaFactory->reportFrom($request, exportAll: true, includeScores: false),
        );

        return $this->createGradesResponse(
            $request,
            $context,
            array_map(static fn (array $row): int => (int) $row['user']['id'], $report->rows),
            true,
        );
    }

    /**
     * @param list<int> $learnerIds
     */
    private function createGradesResponse(Request $request, GradebookContext $context, array $learnerIds, bool $all = false): Response
    {
        $categoryId = $request->query->getInt('categoryId');
        $grades = $this->learnerGradesHelper->build($context, $categoryId, $learnerIds);
        $category = $categoryId > 0 ? $this->entityManager->getRepository(GradebookCategory::class)->find($categoryId) : null;

        return $this->exportService->createGradesPdfResponse(
            $grades,
            $context->course->getTitle(),
            null !== $category?->getParent() ? $category->getTitle() : '',
            $this->getPdfLogo(),
            $context->canManage ? $context->user->getFullName() : '',
            $all ? 'all-'.$context->course->getTitle() : $grades[0]->learner->getFullName(),
        );
    }

    private function getPdfLogo(): string
    {
        $logo = $this->contextResolver->isSettingEnabled('display.pdf_logo_header')
            ? $this->themeHelper->getAssetBase64Encoded('images/pdf_logo_header.png')
            : '';

        return '' !== $logo ? $logo : $this->themeHelper->getAssetBase64Encoded('images/header-logo.png');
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
