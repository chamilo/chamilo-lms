<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Helpers\CsvFormulaEscaper;
use Chamilo\CoreBundle\Service\GlobalReporting\SessionCertificateQuery;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_TEACHER')]
final readonly class SessionCertificateExportController
{
    public function __construct(
        private SessionCertificateQuery $query
    ) {}

    #[Route('/api/global-reporting/session-certificates.csv', name: 'session_certificate_csv', methods: ['GET'], priority: 20)]
    public function __invoke(Request $request): StreamedResponse
    {
        $lines = $this->query->export($request->query->all());

        return new StreamedResponse(static function () use ($lines): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            foreach ($lines as $line) {
                fputcsv($output, CsvFormulaEscaper::escapeRow($line), ',', '"', '');
            }
            fclose($output);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="session-certificates.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
