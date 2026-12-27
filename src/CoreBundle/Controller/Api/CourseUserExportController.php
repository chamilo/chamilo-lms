<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdfHttpClient;
use Chamilo\CoreBundle\Helpers\CsvFormulaEscaper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\SpreadsheetFormulaEscaper;
use Chamilo\CoreBundle\State\CourseUser\CourseUserManager;
use Mpdf\Output\Destination;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ENT_QUOTES;
use const PHP_SESSION_ACTIVE;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class CourseUserExportController extends AbstractController
{
    public function __construct(
        private readonly CourseUserManager $courseUserManager,
        private readonly TranslatorInterface $translator,
        #[Autowire('%kernel.cache_dir%')]
        private readonly string $cacheDir,
        private readonly NameConventionHelper $nameConventionHelper,
    ) {}

    #[Route(
        '/api/course-users/export.{format}',
        name: 'api_course_user_export',
        requirements: ['format' => 'csv|xlsx|pdf'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $format): Response
    {
        $data = $this->loadAllData($request);
        $rows = $this->buildRows($data);
        $typeLabel = CourseUserManager::TYPE_TEACHER === (int) $data['type'] ? 'teachers' : 'students';
        $filename = 'course-users-'.$typeLabel;

        if ('csv' === $format) {
            return $this->exportCsv($rows, $filename.'.csv');
        }

        if ('xlsx' === $format) {
            return $this->exportXlsx($rows, $filename.'.xlsx');
        }

        return $this->exportPdf($data, $filename.'.pdf');
    }

    /**
     * @return array<string, mixed>
     */
    private function loadAllData(Request $request): array
    {
        [$course, $session] = $this->courseUserManager->resolveContext();
        if (!$this->courseUserManager->canManage($course, $session)) {
            throw $this->createAccessDeniedException('You are not allowed to export users in this context.');
        }

        $page = 1;
        $items = [];
        $firstData = [];

        do {
            $query = $request->query->all();
            $query['page'] = $page;
            $query['itemsPerPage'] = 100;
            $pageRequest = $request->duplicate($query);
            $data = $this->courseUserManager->getListData($pageRequest);
            if ([] === $firstData) {
                $firstData = $data;
            }
            $items = array_merge($items, (array) $data['items']);
            $page++;
        } while (\count($items) < (int) $data['totalItems']);

        $firstData['items'] = $items;
        $firstData['totalItems'] = \count($items);

        return $firstData;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<int, array<int, string|int>>
     */
    private function buildRows(array $data): array
    {
        $showEmail = !empty($data['showEmail']);
        $extraFields = \is_array($data['extraFields'] ?? null) ? $data['extraFields'] : [];
        $sortByFirstName = $this->nameConventionHelper->isSortedByFirstName();
        $headers = ['ID'];
        if ($sortByFirstName) {
            $headers[] = $this->translator->trans('First name');
            $headers[] = $this->translator->trans('Last name');
        } else {
            $headers[] = $this->translator->trans('Last name');
            $headers[] = $this->translator->trans('First name');
        }
        $headers[] = $this->translator->trans('Username');

        if ($showEmail) {
            $headers[] = $this->translator->trans('E-mail');
        }

        $headers[] = $this->translator->trans('Phone');
        $headers[] = $this->translator->trans('Code');
        $headers[] = $this->translator->trans('active');
        if (!empty($data['showLegalAgreement'])) {
            $headers[] = $this->translator->trans('Legal agreement accepted');
        }
        foreach ($extraFields as $field) {
            $headers[] = (string) ($field['label'] ?? '');
        }

        $rows = [$headers];

        foreach ((array) $data['items'] as $item) {
            $row = [(int) ($item['id'] ?? 0)];
            if ($sortByFirstName) {
                $row[] = (string) ($item['firstname'] ?? '');
                $row[] = (string) ($item['lastname'] ?? '');
            } else {
                $row[] = (string) ($item['lastname'] ?? '');
                $row[] = (string) ($item['firstname'] ?? '');
            }
            $row[] = (string) ($item['username'] ?? '');

            if ($showEmail) {
                $row[] = (string) ($item['email'] ?? '');
            }

            $row[] = (string) ($item['phone'] ?? '');
            $row[] = (string) ($item['officialCode'] ?? '');
            $row[] = !empty($item['active']) ? $this->translator->trans('Yes') : $this->translator->trans('No');
            if (!empty($data['showLegalAgreement'])) {
                $row[] = !empty($item['legalAgreement']) ? $this->translator->trans('Yes') : $this->translator->trans('No');
            }
            foreach ($extraFields as $field) {
                $fieldId = (string) ($field['id'] ?? '');
                $row[] = (string) ($item['extraValues'][$fieldId] ?? '');
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<int, array<int, string|int>> $rows
     */
    private function exportCsv(array $rows, string $filename): StreamedResponse
    {
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        $response = new StreamedResponse(static function () use ($rows): void {
            $stream = fopen('php://output', 'wb');
            if (false === $stream) {
                return;
            }

            fwrite($stream, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($stream, CsvFormulaEscaper::escapeRow($row));
            }

            fclose($stream);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');

        return $response;
    }

    /**
     * @param array<int, array<int, string|int>> $rows
     */
    private function exportXlsx(array $rows, string $filename): BinaryFileResponse
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray(array_map(SpreadsheetFormulaEscaper::escapeRow(...), $rows));
        $temporaryFile = tempnam(sys_get_temp_dir(), 'course_users_xlsx_');
        if (false === $temporaryFile) {
            throw new RuntimeException('Could not create the export file.');
        }

        (new Xlsx($spreadsheet))->save($temporaryFile);
        $spreadsheet->disconnectWorksheets();

        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        $response = new BinaryFileResponse($temporaryFile);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
        $response->deleteFileAfterSend(true);

        return $response;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function exportPdf(array $data, string $filename): Response
    {
        $westernNameOrder = !isset($data['westernNameOrder']) || !empty($data['westernNameOrder']);
        $extraFields = \is_array($data['extraFields'] ?? null) ? $data['extraFields'] : [];
        $headers = [
            '#',
            $this->translator->trans('Picture'),
            $this->translator->trans('Code'),
            $westernNameOrder
                ? $this->translator->trans('First name').', '.$this->translator->trans('Last name')
                : $this->translator->trans('Last name').', '.$this->translator->trans('First name'),
            $this->translator->trans('E-mail'),
            $this->translator->trans('Phone'),
        ];
        foreach ($extraFields as $field) {
            $headers[] = (string) ($field['label'] ?? '');
        }

        $html = '<h1>'.htmlspecialchars($this->translator->trans('Users'), ENT_QUOTES, 'UTF-8').'</h1>';
        $html .= '<table style="border-collapse:collapse;width:100%;font-size:9pt">';
        $html .= '<tr>';
        foreach ($headers as $header) {
            $html .= '<th style="border:1px solid #999;padding:5px">'.htmlspecialchars(
                $header,
                ENT_QUOTES,
                'UTF-8',
            ).'</th>';
        }
        $html .= '</tr>';

        $counter = 1;
        foreach ((array) ($data['items'] ?? []) as $item) {
            $pictureUrl = (string) ($item['pictureUrl'] ?? '');
            $fullName = $westernNameOrder
                ? trim((string) ($item['firstname'] ?? '').', '.(string) ($item['lastname'] ?? ''), ', ')
                : trim((string) ($item['lastname'] ?? '').', '.(string) ($item['firstname'] ?? ''), ', ');
            $html .= '<tr>';
            $html .= '<td style="border:1px solid #999;padding:5px">'.$counter.'</td>';
            $html .= '<td style="border:1px solid #999;padding:5px">';
            if ('' !== $pictureUrl) {
                $html .= '<img src="'.htmlspecialchars($pictureUrl, ENT_QUOTES, 'UTF-8').'" width="80" />';
            }
            $html .= '</td>';
            $values = [
                (string) ($item['officialCode'] ?? ''),
                $fullName,
                (string) ($item['email'] ?? ''),
                (string) ($item['phone'] ?? ''),
            ];
            foreach ($extraFields as $field) {
                $fieldId = (string) ($field['id'] ?? '');
                $values[] = (string) ($item['extraValues'][$fieldId] ?? '');
            }
            foreach ($values as $value) {
                $html .= '<td style="border:1px solid #999;padding:5px">'.htmlspecialchars(
                    $value,
                    ENT_QUOTES,
                    'UTF-8',
                ).'</td>';
            }
            $html .= '</tr>';
            $counter++;
        }

        $html .= '</table>';

        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        $mpdf = new SafeMpdf([
            'format' => 'A4',
            'orientation' => 'L',
            'tempDir' => $this->cacheDir.'/mpdf/',
        ], SafeMpdfHttpClient::container());
        $mpdf->SetTitle($this->translator->trans('Users'));
        $mpdf->WriteHTML($html);

        return new Response(
            $mpdf->Output($filename, Destination::STRING_RETURN),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ],
        );
    }
}
