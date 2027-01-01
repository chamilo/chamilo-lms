<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Gradebook;

use Chamilo\CoreBundle\ApiResource\Gradebook\GradebookEvaluationResults;
use Chamilo\CoreBundle\ApiResource\Gradebook\GradebookLearnerReport;
use Chamilo\CoreBundle\ApiResource\Gradebook\GradebookReport;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Chamilo\CoreBundle\Dto\Gradebook\GradebookLearnerGrades;
use Chamilo\CoreBundle\Helpers\CsvFormulaEscaper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DOMDocument;
use Mpdf\Output\Destination;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpWord\PhpWord;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const FILTER_VALIDATE_BOOL;

final readonly class GradebookExportService
{
    public function __construct(
        private TranslatorInterface $translator,
        private SettingsManager $settingsManager,
    ) {}

    /**
     * @param array<string, string> $summary    the table above the PDF one, label => value
     * @param bool                  $portrait   orientation of the PDF
     * @param bool                  $onlyTotals leaves out the columns of the assessments
     */
    public function createFlatResponse(
        GradebookReport $report,
        string $format,
        string $courseTitle,
        array $summary = [],
        bool $portrait = false,
        bool $onlyTotals = false,
    ): Response {
        if ($onlyTotals) {
            $report->columns = [];
        }
        [$headers, $rows] = $this->buildFlatTable($report);
        $baseName = $this->safeFileName('gradebook-results-'.$courseTitle);

        return match ($format) {
            'csv' => $this->createCsvResponse($headers, $rows, $baseName.'.csv'),
            'xls' => $this->createFlatXlsResponse($report, $baseName.'.xls'),
            'docx' => $this->createDocxResponse($headers, $rows, $baseName.'.docx', $courseTitle),
            'pdf' => $this->createPdfTableResponse(
                $headers,
                $rows,
                $baseName.'.pdf',
                $this->translator->trans('List view').' - '.$courseTitle,
                $portrait ? 'P' : 'L',
                array_filter($summary, static fn (string $value): bool => '' !== $value),
                false,
                true,
            ),
            default => throw new RuntimeException('Unsupported Gradebook flat export format.'),
        };
    }

    public function createEvaluationResponse(
        GradebookEvaluationResults $results,
        string $format,
        string $courseTitle,
        string $trainerName = '',
        string $sessionTitle = '',
    ): Response {
        [$headers, $rows] = $this->buildEvaluationTable($results);
        $title = (string) ($results->evaluation['title'] ?? $this->translator->trans('Assessment details'));
        $baseName = $this->safeFileName('export-results-'.$title);
        [$pdfHeaders, $pdfRows] = $this->buildEvaluationPrintableTable($results);

        return match ($format) {
            'csv' => $this->createCsvResponse($headers, $rows, $baseName.'.csv'),
            'xml' => $this->createEvaluationXmlResponse($results, $baseName.'.xml'),
            'pdf' => $this->createPdfTableResponse(
                $pdfHeaders,
                $pdfRows,
                $baseName.'.pdf',
                $title.' - '.$courseTitle,
                'P',
                array_filter([
                    $this->translator->trans('Trainer') => $trainerName,
                    $this->translator->trans('Session') => $sessionTitle,
                    $this->translator->trans('Score') => $this->formatNumber($results->evaluation['maxScore'] ?? null, $results),
                    $this->translator->trans('Weight') => $this->formatNumber($results->evaluation['weight'] ?? null, $results),
                ], static fn (string $value): bool => '' !== $value),
            ),
            default => throw new RuntimeException('Unsupported Gradebook evaluation export format.'),
        };
    }

    public function createLearnerPdfResponse(GradebookLearnerReport $report, string $courseTitle): Response
    {
        $headers = [
            $this->translator->trans('Assessment'),
            $this->translator->trans('Category'),
            $this->translator->trans('Score average'),
            $this->translator->trans('Result'),
        ];
        if (true === ($report->settings['customScoreDisplay'] ?? false)) {
            $headers[] = $this->translator->trans('Ranking');
        }

        $rows = [];
        foreach ($report->rows as $row) {
            $values = [
                (string) ($row['title'] ?? ''),
                (string) ($row['categoryTitle'] ?? ''),
                $this->formatScorePair($row['averageScore'] ?? null, $row['averageMaxScore'] ?? null, null, $report->settings),
                $this->formatScorePair($row['score'] ?? null, $row['maxScore'] ?? null, $row['percentage'] ?? null, $report->settings),
            ];
            if (true === ($report->settings['customScoreDisplay'] ?? false)) {
                $values[] = (string) ($row['ranking'] ?? '');
            }
            $rows[] = $values;
        }

        $learnerName = (string) ($report->learner['fullName'] ?? $this->translator->trans('Learner'));
        $baseName = $this->safeFileName('gradebook-'.$learnerName);
        $summary = [
            $this->translator->trans('Learner') => $learnerName,
            $this->translator->trans('Username') => (string) ($report->learner['username'] ?? ''),
            $this->translator->trans('Official code') => (string) ($report->learner['officialCode'] ?? ''),
        ];
        if (true === ($report->settings['showEmailAddresses'] ?? false) && '' !== (string) ($report->learner['email'] ?? '')) {
            $summary[$this->translator->trans('Email')] = (string) $report->learner['email'];
        }
        $summary[$this->translator->trans('Course')] = $courseTitle;
        $summary[$this->translator->trans('Result')] = $this->formatTotal($report->total, $report->settings);
        if ('' !== trim($report->comment)) {
            $summary[$this->translator->trans('Comment')] = $report->comment;
        }

        return $this->createPdfTableResponse(
            $headers,
            $rows,
            $baseName.'.pdf',
            $this->translator->trans('Results and feedback per user'),
            'P',
            $summary,
            $this->showPdfFeedbackArea(),
        );
    }

    /**
     * The "Grades from course" PDF of one or more learners, one after the other.
     *
     * @param list<GradebookLearnerGrades> $grades
     * @param string                       $logo        a data: URI, empty for none
     * @param string                       $trainerName shown in the header, empty when the learner downloads the PDF
     * @param string                       $fileSuffix  the end of the name of the file
     */
    public function createGradesPdfResponse(
        array $grades,
        string $courseTitle,
        string $categoryTitle,
        string $logo,
        string $trainerName,
        string $fileSuffix,
    ): Response {
        $title = $this->translator->trans('Grades from course: %s', ['%s' => $courseTitle]);
        $html = '<html><head><meta charset="UTF-8"><style>'.$this->pdfCss().'</style></head><body>';
        foreach ($grades as $index => $learnerGrades) {
            if ($index > 0) {
                $html .= '<pagebreak />';
            }
            $html .= '<h1 align="center">'.$this->escape($title).'</h1>';
            if ('' !== $categoryTitle) {
                $html .= '<p>'.$this->escape($categoryTitle).'</p>';
            }
            $learner = $learnerGrades->learner;
            $html .= '<table class="summary"><tbody>'
                .$this->htmlSummaryRow($this->translator->trans('Learner'), $learner->getFullName())
                .$this->htmlSummaryRow($this->translator->trans('Username'), $learner->getUsername());
            if ('' !== (string) $learner->getOfficialCode()) {
                $html .= $this->htmlSummaryRow($this->translator->trans('Official code'), (string) $learner->getOfficialCode());
            }
            if ('' !== $learnerGrades->comment) {
                $html .= $this->htmlSummaryRow($this->translator->trans('Comment'), $learnerGrades->comment);
            }
            $html .= '</tbody></table><p align="right"><strong>'.$this->escape($this->translator->trans(
                'Grade generated on %s',
                ['%s' => DateTimeHelper::nowLocalDateTime()->format('d/m/Y')],
            )).'</strong></p>'.$this->gradesTableHtml($learnerGrades);
            if (null !== $learnerGrades->chart) {
                $html .= '<div align="center"><img src="'.GradebookGradesChart::render(
                    $learnerGrades->chart,
                    $this->translator->trans('Results and feedback'),
                    $this->translator->trans('Me'),
                    $this->translator->trans('Average'),
                ).'" width="640" /></div>';
            }
            if ($this->showPdfFeedbackArea()) {
                $html .= $this->feedbackAreaHtml();
            }
        }
        $html .= '</body></html>';

        return $this->createPdfResponse(
            $html,
            $this->safeFileName('gradebook-'.$fileSuffix).'.pdf',
            $title,
            'P',
            '<table width="100%"><tr><td width="40%">'.('' !== $logo ? '<img src="'.$logo.'" height="34" />' : '')
                .'</td><td align="right"><strong>'.$this->escape($trainerName).'</strong></td></tr></table>',
            '<table width="100%"><tr><td><strong>'
                .$this->escape((string) $this->settingsManager->getSetting('platform.institution', true))
                .'</strong></td><td align="right"><strong>{PAGENO} / {nb}</strong></td></tr></table>',
        );
    }

    private function gradesTableHtml(GradebookLearnerGrades $grades): string
    {
        $pdfSettings = $this->getPdfSettings();
        $showWeight = !filter_var($pdfSettings['hide_score_weight'] ?? false, FILTER_VALIDATE_BOOL);
        $settings = ['numberDecimals' => (int) ($this->settingsManager->getSetting('gradebook.gradebook_number_decimals', true) ?: 0)];
        $hidePercentage = 'true' === (string) $this->settingsManager->getSetting('gradebook.hide_gradebook_percentage_user_result', true);
        $withStatistics = [] !== array_filter($grades->rows, static fn (array $row): bool => null !== $row['stats']);
        $statisticCells = function (?array $statistics) use ($hidePercentage, $settings): array {
            $ranking = $statistics['ranking'] ?? null;
            $cells = [null === $ranking ? '' : $ranking['position'].' / '.$ranking['total']];
            foreach (['best', 'average'] as $key) {
                $result = $statistics[$key] ?? null;
                $cells[] = null === $result ? '' : $this->escape($this->formatScorePair(
                    $result['score'] ?? null,
                    $result['maxScore'] ?? null,
                    $hidePercentage ? null : $result['percentage'] ?? null,
                    $settings,
                ));
            }

            return $cells;
        };

        $headers = [$this->translator->trans('Type'), $this->translator->trans('Name')];
        if ($showWeight) {
            $headers[] = $this->translator->trans('Weight');
        }
        $headers[] = $this->translator->trans('Result');
        if ($withStatistics) {
            $headers[] = $this->translator->trans('Ranking');
            $headers[] = $this->translator->trans('Best score');
            $headers[] = $this->translator->trans('Average');
        }

        $html = '<table class="data"><thead><tr>';
        foreach ($headers as $header) {
            $html .= '<th>'.$this->escape($header).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($grades->rows as $row) {
            $result = $row['level'] ?? $this->formatResult($row['result'], $settings);
            if (null === $row['level'] && null !== $row['ranking'] && '' !== $row['ranking']) {
                $result .= ' - '.$row['ranking'];
            }
            $title = str_repeat('&nbsp;', 6 * $row['depth']).$this->escape($row['title']);
            $cells = [
                $this->escape($row['typeLabel']),
                'category' === $row['kind'] ? '<strong>'.$title.'</strong>' : $title,
            ];
            if ($showWeight) {
                $cells[] = $this->escape($this->number($row['weight'], fmod($row['weight'], 1.0) > 0.0 ? 2 : 0));
            }
            $cells[] = $this->escape($result);
            if ($withStatistics) {
                $cells = [...$cells, ...$statisticCells($row['stats'])];
            }
            $html .= '<tr'.($row['visible'] ? '' : ' style="color:#888"').'><td>'.implode('</td><td>', $cells).'</td></tr>';
        }

        $html .= '<tr><td colspan="'.($showWeight ? 3 : 2).'"><strong>'.$this->escape($this->translator->trans('Total')).'</strong></td>'
            .'<td><strong>'.$this->escape($grades->total['level'] ?? $this->formatTotal($grades->total, $settings)).'</strong></td>'
            .($withStatistics ? '<td>'.implode('</td><td>', $statisticCells($grades->total['stats'] ?? null)).'</td>' : '').'</tr>';

        return $html.'</tbody></table>';
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, mixed> $settings
     */
    private function formatResult(array $result, array $settings): string
    {
        return true === ($result['hasResult'] ?? false)
            ? $this->formatScorePair($result['score'] ?? null, $result['maxScore'] ?? null, $result['percentage'] ?? null, $settings)
            : '';
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function buildFlatTable(GradebookReport $report): array
    {
        $headers = [
            $this->translator->trans('First name'),
            $this->translator->trans('Last name'),
            $this->translator->trans('Username'),
            $this->translator->trans('Official code'),
        ];
        foreach ($report->extraFieldColumns as $field) {
            $headers[] = (string) ($field['label'] ?? $field['variable'] ?? '');
        }
        foreach ($report->columns as $column) {
            $headers[] = $this->columnTitle($column);
        }
        $headers[] = $this->translator->trans('Total');
        if (true === ($report->settings['customScoreStandalone'] ?? false)) {
            $headers[] = $this->translator->trans('Ranking');
        }

        $rows = [];
        foreach ($report->rows as $row) {
            $user = \is_array($row['user'] ?? null) ? $row['user'] : [];
            $values = [
                (string) ($user['firstName'] ?? ''),
                (string) ($user['lastName'] ?? ''),
                (string) ($user['username'] ?? ''),
                (string) ($user['officialCode'] ?? ''),
            ];
            $extraValues = \is_array($row['extraFields'] ?? null) ? $row['extraFields'] : [];
            foreach ($report->extraFieldColumns as $field) {
                $values[] = (string) ($extraValues[(string) ($field['variable'] ?? '')] ?? '');
            }
            $scores = \is_array($row['scores'] ?? null) ? $row['scores'] : [];
            foreach ($report->columns as $column) {
                $score = $scores[(string) ($column['key'] ?? '')] ?? null;
                $values[] = \is_array($score) ? $this->formatScoreResult($score, $report->settings) : '';
            }
            $values[] = $this->formatFlatTotal($row['total'] ?? null, $report->settings);
            if (true === ($report->settings['customScoreStandalone'] ?? false)) {
                $values[] = (string) ($row['customScore'] ?? '');
            }
            $rows[] = $values;
        }

        return [$headers, $rows];
    }

    /**
     * Excel flavour of the list view: every score column (and the total) is split into
     * percentage, score and maximum score cells holding real numbers, so that the
     * spreadsheet can compute with them instead of receiving "18 / 20 (90%)" as text.
     */
    private function createFlatXlsResponse(GradebookReport $report, string $fileName): Response
    {
        [$headers, $rows] = $this->buildFlatTable($report);
        $identityColumnCount = 4 + \count($report->extraFieldColumns);
        $scoreColumns = array_map(
            static fn (array $column): string => (string) ($column['title'] ?? ''),
            $report->columns,
        );
        $scoreColumns[] = $this->translator->trans('Total');
        $splitLabels = [
            $this->translator->trans('Percentage'),
            $this->translator->trans('Score'),
            $this->translator->trans('Max score'),
        ];
        $hasRanking = true === ($report->settings['customScoreStandalone'] ?? false);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $xlsHeaders = \array_slice($headers, 0, $identityColumnCount);
        foreach ($scoreColumns as $title) {
            foreach ($splitLabels as $label) {
                $xlsHeaders[] = $title.' ('.$label.')';
            }
        }
        if ($hasRanking) {
            $xlsHeaders[] = $this->translator->trans('Ranking');
        }
        foreach ($xlsHeaders as $columnIndex => $header) {
            $this->setXlsTextCell($sheet, $columnIndex + 1, 1, $header);
        }

        $rowIndex = 2;
        foreach (array_values($report->rows) as $position => $row) {
            // Name, username, official code and extra fields are text: reuse the list view's own cells.
            $columnIndex = 1;
            foreach (\array_slice($rows[$position], 0, $identityColumnCount) as $value) {
                $this->setXlsTextCell($sheet, $columnIndex++, $rowIndex, $value);
            }

            $scores = \is_array($row['scores'] ?? null) ? $row['scores'] : [];
            $results = array_map(
                static fn (array $column): mixed => $scores[(string) ($column['key'] ?? '')] ?? null,
                $report->columns,
            );
            $results[] = $row['total'] ?? null;
            foreach ($results as $result) {
                $hasResult = \is_array($result) && true === ($result['hasResult'] ?? false);
                $percentage = $hasResult && is_numeric($result['percentage'] ?? null) ? (float) $result['percentage'] / 100 : null;
                $this->setXlsNumberCell($sheet, $columnIndex++, $rowIndex, $percentage, '0.00%');
                $this->setXlsNumberCell($sheet, $columnIndex++, $rowIndex, $hasResult ? $result['score'] ?? null : null);
                $this->setXlsNumberCell($sheet, $columnIndex++, $rowIndex, $hasResult ? $result['maxScore'] ?? null : null);
            }

            if ($hasRanking) {
                $this->setXlsTextCell($sheet, $columnIndex, $rowIndex, (string) ($row['customScore'] ?? ''));
            }
            ++$rowIndex;
        }

        $writer = new Xls($spreadsheet);
        ob_start();
        $writer->save('php://output');
        $content = ob_get_clean();
        $spreadsheet->disconnectWorksheets();
        if (false === $content) {
            throw new RuntimeException('Failed to generate the XLS export.');
        }

        return $this->downloadResponse($content, 'application/vnd.ms-excel', $fileName);
    }

    private function setXlsTextCell(Worksheet $sheet, int $column, int $row, string $value): void
    {
        $sheet->setCellValueExplicit([$column, $row], $value, DataType::TYPE_STRING);
    }

    private function setXlsNumberCell(Worksheet $sheet, int $column, int $row, mixed $value, ?string $format = null): void
    {
        if (!is_numeric($value)) {
            return;
        }

        $sheet->setCellValueExplicit([$column, $row], (float) $value, DataType::TYPE_NUMERIC);
        if (null !== $format) {
            $sheet->getStyle([$column, $row])->getNumberFormat()->setFormatCode($format);
        }
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function buildEvaluationTable(GradebookEvaluationResults $results): array
    {
        $headers = ['username', 'official_code', 'lastname', 'firstname', 'score', 'date'];
        $rows = [];
        foreach ($results->results as $result) {
            if (null === ($result['resultId'] ?? null)) {
                continue;
            }
            $rows[] = [
                (string) ($result['username'] ?? ''),
                (string) ($result['officialCode'] ?? ''),
                (string) ($result['lastname'] ?? ''),
                (string) ($result['firstname'] ?? ''),
                $this->formatNumber($result['score'] ?? null, $results),
                $this->formatDate((string) ($result['createdAt'] ?? '')),
            ];
        }

        return [$headers, $rows];
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function buildEvaluationPrintableTable(GradebookEvaluationResults $results): array
    {
        $headers = [
            $this->translator->trans('Official code'),
            $this->translator->trans('Username'),
            $this->translator->trans('First name'),
            $this->translator->trans('Last name'),
            $this->translator->trans('Score'),
            $this->translator->trans('Date'),
        ];
        $withRanking = true === ($results->settings['customScoreDisplay'] ?? false);
        if ($withRanking) {
            $headers[] = $this->translator->trans('Ranking');
        }
        $rows = [];
        foreach ($results->results as $result) {
            $score = null !== ($result['resultId'] ?? null)
                ? $this->formatNumber($result['score'] ?? null, $results)
                : $this->translator->trans('The user did not take the exam.');
            $row = [
                (string) ($result['officialCode'] ?? ''),
                (string) ($result['username'] ?? ''),
                (string) ($result['firstname'] ?? ''),
                (string) ($result['lastname'] ?? ''),
                $score,
                null !== ($result['resultId'] ?? null)
                    ? $this->formatDate((string) ($result['createdAt'] ?? ''))
                    : '',
            ];
            if ($withRanking) {
                $row[] = (string) ($result['ranking'] ?? '');
            }
            $rows[] = $row;
        }

        return [$headers, $rows];
    }

    /**
     * @param list<string>       $headers
     * @param list<list<string>> $rows
     */
    private function createCsvResponse(array $headers, array $rows, string $fileName): Response
    {
        $stream = fopen('php://temp', 'w+');
        if (false === $stream) {
            throw new RuntimeException('Failed to create the CSV export stream.');
        }
        fputcsv($stream, CsvFormulaEscaper::escapeRow($headers), ';');
        foreach ($rows as $row) {
            fputcsv($stream, CsvFormulaEscaper::escapeRow($row), ';');
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        if (false === $content) {
            throw new RuntimeException('Failed to read the CSV export stream.');
        }

        return $this->downloadResponse($content, 'text/csv; charset=UTF-8', $fileName);
    }

    /**
     * @param list<string>       $headers
     * @param list<list<string>> $rows
     */
    private function createDocxResponse(
        array $headers,
        array $rows,
        string $fileName,
        string $title,
    ): Response {
        $document = new PhpWord();
        $section = $document->addSection(['orientation' => 'landscape']);
        $section->addTitle($title, 1);
        $table = $section->addTable(['borderSize' => 6, 'cellMargin' => 80]);
        $table->addRow();
        foreach ($headers as $header) {
            $table->addCell()->addText($header);
        }
        foreach ($rows as $row) {
            $table->addRow();
            foreach ($row as $value) {
                $table->addCell()->addText($value);
            }
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'gradebook-docx-');
        if (false === $tempFile) {
            throw new RuntimeException('Failed to create a temporary DOCX export file.');
        }

        try {
            $document->save($tempFile, 'Word2007');
            $content = file_get_contents($tempFile);
        } finally {
            @unlink($tempFile);
        }
        if (false === $content) {
            throw new RuntimeException('Failed to read the generated DOCX export.');
        }

        return $this->downloadResponse(
            $content,
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            $fileName,
        );
    }

    /**
     * @param list<string>          $headers
     * @param list<list<string>>    $rows
     * @param array<string, string> $summary
     */
    private function createPdfTableResponse(
        array $headers,
        array $rows,
        string $fileName,
        string $title,
        string $orientation,
        array $summary = [],
        bool $showFeedbackArea = false,
        bool $showSignatures = false,
    ): Response {
        $html = '<html><head><meta charset="UTF-8"><style>'.$this->pdfCss().'</style></head><body>';
        $html .= '<h1>'.$this->escape($title).'</h1>';
        if ([] !== $summary) {
            $html .= '<table class="summary"><tbody>';
            foreach ($summary as $label => $value) {
                $html .= $this->htmlSummaryRow($label, $value);
            }
            $html .= '</tbody></table>';
        }
        $html .= '<table class="data"><thead><tr>';
        foreach ($headers as $header) {
            $html .= '<th>'.$this->escape($header).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $value) {
                $html .= '<td>'.$this->escape($value).'</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
        if ($showFeedbackArea) {
            $html .= $this->feedbackAreaHtml();
        }
        if ($showSignatures) {
            $html .= $this->signaturesHtml();
        }
        $html .= '</body></html>';

        return $this->createPdfResponse($html, $fileName, $title, $orientation);
    }

    private function createPdfResponse(
        string $html,
        string $fileName,
        string $title,
        string $orientation,
        string $header = '',
        string $footer = '',
    ): Response {
        $pdf = new SafeMpdf([
            'format' => 'A4',
            'mode' => 'utf-8',
            'orientation' => $orientation,
            'tempDir' => sys_get_temp_dir(),
            ...('' !== $header ? ['margin_top' => 28, 'margin_header' => 8] : []),
        ]);
        $pdf->SetTitle($title);
        if ('' !== $header) {
            $pdf->SetHTMLHeader($header);
        }
        if ('' !== $footer) {
            $pdf->SetHTMLFooter($footer);
        }
        $pdf->WriteHTML($html);

        return $this->downloadResponse(
            $pdf->Output('', Destination::STRING_RETURN),
            'application/pdf',
            $fileName,
        );
    }

    private function createEvaluationXmlResponse(GradebookEvaluationResults $results, string $fileName): Response
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;
        $root = $document->createElement('XMLResults');
        $document->appendChild($root);

        foreach ($results->results as $result) {
            if (null === ($result['resultId'] ?? null)) {
                continue;
            }
            $node = $document->createElement('Result');
            foreach ([
                'username' => (string) ($result['username'] ?? ''),
                'official_code' => (string) ($result['officialCode'] ?? ''),
                'lastname' => (string) ($result['lastname'] ?? ''),
                'firstname' => (string) ($result['firstname'] ?? ''),
                'score' => $this->formatNumber($result['score'] ?? null, $results),
                'date' => $this->formatDate((string) ($result['createdAt'] ?? '')),
            ] as $name => $value) {
                $element = $document->createElement($name);
                $element->appendChild($document->createTextNode($value));
                $node->appendChild($element);
            }
            $root->appendChild($node);
        }

        $content = $document->saveXML();
        if (false === $content) {
            throw new RuntimeException('Failed to generate the XML export.');
        }

        return $this->downloadResponse($content, 'application/xml; charset=UTF-8', $fileName);
    }

    private function showPdfFeedbackArea(): bool
    {
        return !filter_var($this->getPdfSettings()['hide_feedback_textarea'] ?? false, FILTER_VALIDATE_BOOL);
    }

    /**
     * @return array<string, mixed>
     */
    private function getPdfSettings(): array
    {
        $settings = $this->settingsManager->getDecodedSetting('gradebook.gradebook_pdf_export_settings');

        return \is_array($settings) ? $settings : [];
    }

    private function feedbackAreaHtml(): string
    {
        return '<div class="feedback"><h2>'.$this->escape($this->translator->trans('Feedback')).'</h2><div class="feedback-box">&nbsp;</div></div>';
    }

    private function signaturesHtml(): string
    {
        $html = '<br /><br /><table width="100%"><tr>';
        foreach (['Drh', 'Teacher', 'Date'] as $signature) {
            $html .= '<td align="center">_____________________________<br />'
                .$this->escape($this->translator->trans($signature)).'</td>';
        }

        return $html.'</tr></table>';
    }

    /**
     * @param array<string, mixed> $column
     */
    private function columnTitle(array $column): string
    {
        $title = (string) ($column['title'] ?? '');
        $weight = $column['relativeWeight'] ?? null;

        return is_numeric($weight) ? $title.' '.round((float) $weight, 1).' %' : $title;
    }

    /**
     * The total of the list view, as the page shows it: "90 % (18 / 20)", or its level in the score model.
     *
     * @param array<string, mixed> $settings
     */
    private function formatFlatTotal(mixed $total, array $settings): string
    {
        if (!\is_array($total) || true !== ($total['hasResult'] ?? false)) {
            return '';
        }
        if (\is_array($total['scoreLevel'] ?? null) || !is_numeric($total['percentage'] ?? null)) {
            return $this->formatScoreResult($total, $settings);
        }

        $decimals = max(0, min(6, (int) ($settings['numberDecimals'] ?? 2)));
        $percentage = $this->number($total['percentage'], $decimals).' %';
        if (true === ($settings['onlyNumbers'] ?? false)
            || !is_numeric($total['score'] ?? null)
            || !is_numeric($total['maxScore'] ?? null)
        ) {
            return $percentage;
        }

        return $percentage.' ('.$this->formatWeightedScore($total['score'], $decimals)
            .' / '.$this->formatWeightedScore($total['maxScore'], $decimals).')';
    }

    private function downloadResponse(string $content, string $contentType, string $fileName): Response
    {
        $response = new Response($content);
        $response->headers->set('Content-Type', $contentType);
        $response->headers->set(
            'Content-Disposition',
            $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $fileName),
        );
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function formatScoreResult(array $result, array $settings): string
    {
        if (true !== ($result['hasResult'] ?? false)) {
            return '';
        }

        if (isset($result['display']) && \is_string($result['display']) && '' !== $result['display']) {
            return $result['display'];
        }

        return $this->formatScorePair(
            $result['score'] ?? null,
            $result['maxScore'] ?? null,
            $result['percentage'] ?? null,
            $settings,
        );
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function formatTotal(?array $result, array $settings): string
    {
        if (!\is_array($result) || true !== ($result['hasResult'] ?? false)) {
            return '';
        }
        if (isset($result['display']) && \is_string($result['display']) && '' !== $result['display']) {
            return $result['display'];
        }

        $decimals = max(0, min(6, (int) ($settings['numberDecimals'] ?? 2)));
        $score = $result['score'] ?? null;
        $maxScore = $result['maxScore'] ?? null;
        $percentage = $result['percentage'] ?? null;
        if (null === $score) {
            return $this->formatScorePair(null, $maxScore, $percentage, $settings);
        }

        $total = $this->formatWeightedScore($score, $decimals);
        if (null !== $maxScore) {
            $total .= ' / '.$this->formatWeightedScore($maxScore, $decimals);
        }

        return null !== $percentage ? $total.' ('.$this->number($percentage, $decimals).'%)' : $total;
    }

    /**
     * The points of a total depend on the weights, often small: with no decimals, 0.9 of 1 would read "1 / 1 (90%)". It
     * shows two decimals when the ones of the platform hide a part of the number.
     */
    private function formatWeightedScore(mixed $value, int $decimals): string
    {
        $number = $this->number($value, $decimals);
        if (!is_numeric($value) || (float) $number === round((float) $value, max(2, $decimals))) {
            return $number;
        }

        return (string) round((float) $value, 2);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function formatScorePair(mixed $score, mixed $maxScore, mixed $percentage, array $settings): string
    {
        if (null === $score && null === $percentage) {
            return '';
        }

        $decimals = max(0, min(6, (int) ($settings['numberDecimals'] ?? 2)));
        if (null === $score) {
            return $this->number($percentage, $decimals).'%';
        }

        $value = $this->number($score, $decimals);
        if (null !== $maxScore) {
            $value .= ' / '.$this->number($maxScore, $decimals);
        }
        if (null !== $percentage) {
            $value .= ' ('.$this->number($percentage, $decimals).'%)';
        }

        return $value;
    }

    private function formatNumber(mixed $value, GradebookEvaluationResults $results): string
    {
        if (null === $value || '' === $value) {
            return '';
        }

        return $this->number($value, max(0, min(6, (int) ($results->settings['numberDecimals'] ?? 2))));
    }

    private function number(mixed $value, int $decimals): string
    {
        if (!is_numeric($value)) {
            return (string) $value;
        }

        return number_format((float) $value, $decimals, '.', '');
    }

    private function formatDate(string $value): string
    {
        if ('' === trim($value)) {
            return '';
        }

        $timestamp = strtotime($value);
        if (false === $timestamp) {
            return $value;
        }

        return date('d/m/Y H:i', $timestamp);
    }

    private function safeFileName(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($value)) ?? 'gradebook';
        $value = trim($value, '-_.');

        return '' !== $value ? $value : 'gradebook';
    }

    private function htmlSummaryRow(string $label, string $value): string
    {
        return '<tr><th>'.$this->escape($label).'</th><td>'.$this->escape($value).'</td></tr>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function pdfCss(): string
    {
        return 'body{font-family:sans-serif;font-size:10pt;color:#222}'
            .'h1{font-size:16pt;margin:0 0 12px}'
            .'h2{font-size:13pt;margin:8px 0}'
            .'table{width:100%;border-collapse:collapse;margin:8px 0 16px}'
            .'th,td{border:1px solid #aaa;padding:5px;vertical-align:top}'
            .'th{background:#f2f2f2;font-weight:bold}'
            .'table.summary{width:100%;table-layout:fixed}'
            .'table.summary th{text-align:left;width:30%}'
            .'.feedback{margin-top:20px;page-break-inside:avoid}'
            .'.feedback h2{font-size:13pt;margin:0 0 8px}'
            .'.feedback-box{height:80px;border:1px solid #aaa}';
    }
}
