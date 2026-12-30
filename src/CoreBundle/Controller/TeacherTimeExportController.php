<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Chamilo\CoreBundle\Helpers\CsvFormulaEscaper;
use Chamilo\CoreBundle\Service\GlobalReporting\TeacherTimeQuery;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;

#[IsGranted('ROLE_USER')]
final class TeacherTimeExportController
{
    #[Route('/reports/teacher-time/{scope}/{format}', name: 'teacher_time_export', requirements: ['scope' => 'general|session', 'format' => 'pdf|csv|xls'], methods: ['GET'])]
    public function __invoke(string $scope, string $format, Request $request, TeacherTimeQuery $query): Response
    {
        $session = 'session' === $scope;
        if (!\in_array($format, $session ? ['csv', 'xls'] : ['pdf', 'xls'], true)) {
            throw new NotFoundHttpException();
        }
        $report = $query->report($session, $request->query->all());
        if ($session && !$report->rows) {
            throw new NotFoundHttpException();
        }
        $lines = [[$report->title], [$report->subtitle], $report->headers, ...$report->rows];
        if ('pdf' === $format) {
            $pdf = new SafeMpdf(['format' => 'A4-L', 'mode' => 'utf-8', 'tempDir' => sys_get_temp_dir()]);
            $escape = static fn ($cell): string => htmlspecialchars((string) $cell, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $pdf->WriteHTML('<h2>'.$escape($report->title).'</h2><p>'.$escape($report->subtitle).'</p>');
            foreach (array_chunk($report->rows ?: [[]], 100) as $chunk) {
                $html = '<table width="100%" border="1" cellpadding="4"><thead><tr><th>'.implode('</th><th>', array_map($escape, $report->headers)).'</th></tr></thead><tbody>';
                foreach ($chunk as $row) {
                    $html .= '<tr><td>'.implode('</td><td>', array_map($escape, $row)).'</td></tr>';
                }
                $pdf->WriteHTML($html.'</tbody></table>');
            }
            $response = new Response($pdf->Output('', 'S'));
            $type = 'application/pdf';
        } elseif ('csv' === $format) {
            $type = 'text/csv; charset=UTF-8';
            $response = new StreamedResponse(static function () use ($lines): void {
                $stream = fopen('php://output', 'wb');
                fwrite($stream, "\xEF\xBB\xBF");
                foreach ($lines as $line) {
                    fputcsv($stream, CsvFormulaEscaper::escapeRow(array_map('strval', $line)), ',', '"', '');
                }
                fclose($stream);
            });
        } else {
            $large = \count($report->headers) > 256 || \count($lines) > 65536;
            $format = $large ? 'xlsx' : 'xls';
            $type = $large ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/vnd.ms-excel';
            $response = new StreamedResponse(static function () use ($lines, $large): void {
                $book = new Spreadsheet();
                $sheet = $book->getActiveSheet();
                foreach ($lines as $i => $line) {
                    foreach ($line as $j => $cell) {
                        $column = Coordinate::stringFromColumnIndex($j + 1);
                        $sheet->setCellValueExplicit($column.($i + 1), (string) $cell, DataType::TYPE_STRING);
                        if (2 === $i) {
                            $sheet->getColumnDimension($column)->setWidth(30);
                        }
                    }
                }
                $sheet->freezePane('A4');
                $writer = $large ? new Xlsx($book) : new Xls($book);
                $writer->save('php://output');
                $book->disconnectWorksheets();
            });
        }
        $response->headers->set('Content-Type', $type);
        $response->headers->set('Content-Disposition', 'attachment; filename="teacher-time-'.$scope.'.'.$format.'"');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
