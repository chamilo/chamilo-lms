<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Dto\Gradebook\GradebookContext;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Helpers\CsvFormulaEscaper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Repository\GradebookCertificateRepository;
use Chamilo\CoreBundle\Service\Gradebook\CertificatePdfExporter;
use Chamilo\CoreBundle\Service\Gradebook\GradebookCertificateGenerator;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Gradebook\GradebookContextResolver;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/api/gradebook/certificates')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class GradebookCertificateExportController extends AbstractController
{
    public function __construct(
        private readonly GradebookContextResolver $contextResolver,
        private readonly GradebookCertificateRepository $certificateRepository,
        private readonly GradebookCertificateGenerator $certificateGenerator,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly CertificatePdfExporter $pdfExporter,
    ) {}

    #[Route('/export.pdf', name: 'api_gradebook_certificates_export_pdf', methods: ['GET'])]
    public function exportPdf(Request $request): Response
    {
        if ($this->isSettingEnabled('certificate.hide_certificate_export_link')) {
            throw new AccessDeniedHttpException('Certificate PDF export is disabled by the platform configuration.');
        }

        $resolved = $this->contextResolver->resolve($request, true);
        if ($this->certificateGenerator->usesCustomCertificate($resolved->course)) {
            throw new AccessDeniedHttpException('CustomCertificate export must use the existing plugin workflow.');
        }

        $category = $this->getCategory($request, $resolved);

        $binary = $this->pdfExporter->export($this->getCertificates($request, $resolved, $category), $request->getHost());
        if (null === $binary) {
            throw new NotFoundHttpException('There are no generated certificates to export.');
        }

        return new Response($binary, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="certificates.pdf"',
        ]);
    }

    /**
     * The learners of the list, with the score and the date of their certificate.
     */
    #[Route('/report.csv', name: 'api_gradebook_certificates_report_csv', methods: ['GET'])]
    public function exportReport(Request $request): Response
    {
        if ($this->isSettingEnabled('certificate.hide_certificate_export_link')) {
            throw new AccessDeniedHttpException('Certificate export is disabled by the platform configuration.');
        }

        $resolved = $this->contextResolver->resolve($request, true);
        $category = $this->getCategory($request, $resolved);
        $showEmail = $this->contextResolver->isSettingEnabled('show_email_addresses');

        $rows = [array_values(array_filter([
            $this->translator->trans('ID'),
            $this->translator->trans('Username'),
            $this->translator->trans('First name'),
            $this->translator->trans('Last name'),
            $showEmail ? $this->translator->trans('E-mail') : null,
            $this->translator->trans('Score'),
            $this->translator->trans('Date'),
        ], static fn (?string $header): bool => null !== $header))];
        foreach ($this->getCertificates($request, $resolved, $category) as $certificate) {
            $learner = $certificate->getUser();
            $rows[] = [
                (string) $learner->getId(),
                $learner->getUsername(),
                (string) $learner->getFirstname(),
                (string) $learner->getLastname(),
                ...($showEmail ? [(string) $learner->getEmail()] : []),
                (string) $certificate->getScoreCertificate(),
                DateTimeHelper::localTimeYmdHis($certificate->getCreatedAt()),
            ];
        }
        if (1 === \count($rows)) {
            throw new NotFoundHttpException('There are no generated certificates to export.');
        }

        $stream = fopen('php://temp', 'w+');
        if (false === $stream) {
            throw new RuntimeException('Unable to create the certificate report.');
        }
        foreach ($rows as $row) {
            fputcsv($stream, CsvFormulaEscaper::escapeRow($row), ';');
        }
        rewind($stream);
        $content = (string) stream_get_contents($stream);
        fclose($stream);

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="learner_certificate_report.csv"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function getCategory(Request $request, GradebookContext $resolved): GradebookCategory
    {
        $rootCategory = $resolved->rootCategory;
        if (!$rootCategory instanceof GradebookCategory) {
            throw new NotFoundHttpException('The Gradebook was not found.');
        }

        return $this->contextResolver->getSelectedCategory(
            $request,
            $resolved->course,
            $resolved->session,
            $rootCategory,
        );
    }

    /**
     * The certificates of the learners of the course, only those with the official code of the request if it has one.
     *
     * @return list<GradebookCertificate>
     */
    private function getCertificates(Request $request, GradebookContext $resolved, GradebookCategory $category): array
    {
        $officialCode = trim((string) $request->query->get('officialCode', ''));
        $certificates = [];
        foreach ($this->contextResolver->getStudents($resolved->course, $resolved->session) as $student) {
            if ('' !== $officialCode && $officialCode !== trim((string) ($student->getOfficialCode() ?? ''))) {
                continue;
            }
            $certificate = $this->certificateRepository->getCertificateByUserId((int) $category->getId(), (int) $student->getId());
            if ($certificate instanceof GradebookCertificate) {
                $certificates[] = $certificate;
            }
        }

        return $certificates;
    }

    private function isSettingEnabled(string $name): bool
    {
        $value = $this->settingsManager->getSetting($name, true);

        return true === $value || 'true' === strtolower((string) $value) || '1' === (string) $value;
    }
}
