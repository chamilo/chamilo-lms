<?php

/* For license terms, see /license.txt */

require_once '../config.php';

api_protect_course_script(true);

if (!api_is_allowed_to_edit(false, true)) {
    api_not_allowed(true);
}

$plugin = Test2pdfPlugin::create();
$letters = test2pdf_get_letters();

if (!test2pdf_is_plugin_active()) {
    Display::addFlash(
        Display::return_message(
            $plugin->get_lang('PluginDisabledFromAdminPanel'),
            'warning'
        )
    );

    header('Location: '.test2pdf_get_course_home_url());
    exit;
}

$courseId = (int) api_get_course_int_id();
$sessionId = (int) api_get_session_id();
$quizId = (int) ($_GET['id_quiz'] ?? 0);
$type = $_GET['type'] ?? 'all';

if (!in_array($type, ['question', 'answer', 'all', 'detailed'], true)) {
    $type = 'all';
}

if ($courseId <= 0 || $quizId <= 0) {
    Display::addFlash(Display::return_message(get_lang('Not found'), 'warning'));
    header('Location: view-pdf.php?'.api_get_cidreq());
    exit;
}

$infoCourse = api_get_course_info_by_id($courseId);
$infoQuiz = getInfoQuiz($courseId, $quizId, $sessionId);

if (empty($infoCourse) || empty($infoQuiz)) {
    Display::addFlash(Display::return_message(get_lang('Not found'), 'warning'));
    header('Location: view-pdf.php?'.api_get_cidreq());
    exit;
}

$titleCourse = removeHtml($infoCourse['title']);
$titleQuiz = removeHtml($infoQuiz['title']);

$mpdf = new PDF();
$mpdf->set_header($infoCourse);
$mpdf->set_footer();
$pdf = $mpdf->pdf;
$pdf->SetTitle($titleCourse.' - '.$titleQuiz);
$pdf->AddPage();

$pdf->SetFont('Arial', '', 16);
$pdf->SetTextColor(64);
$pdf->MultiCell(0, 7, $titleQuiz, 0, 'L', false);

if (!empty($infoQuiz['description'])) {
    $pdf->WriteHTML(
        PDF::fixImagesPaths(
            removeQuotes($infoQuiz['description']),
            $infoCourse
        )
    );
}

$questionsList = getQuestionsFromCourse($courseId, $quizId, $sessionId);
$detailed = 'detailed' === $type;
if ($detailed) {
    $pdf->SetFont('Arial', 'B', 11);
    $pdf->SetTextColor(64);
    $pdf->MultiCell(0, 6, $plugin->get_lang('ReportTeacherCopy'), 0, 'L', false);
    $pdf->Ln(2);
}
$report = $detailed ? test2pdf_get_report_data($quizId) : null;

if ('question' === $type || 'all' === $type || $detailed) {
    $j = 1;
    foreach ($questionsList as $key => $value) {
        $infoQuestion = getInfoQuestion($courseId, $value);

        if (empty($infoQuestion)) {
            continue;
        }

        if ($pdf->y > 240) {
            $pdf->AddPage();
        }
        $pdf->SetFont('Arial', '', 12);
        $pdf->SetTextColor(64);
        $pdf->MultiCell(0, 7, ($key + $j).' - '.$infoQuestion['question'], 0, 'L', false);
        if (!empty($infoQuestion['description'])) {
            $pdf->WriteHTML(
                PDF::fixImagesPaths(
                    removeQuotes($infoQuestion['description']),
                    $infoCourse
                )
            );
        }

        if ($detailed) {
            $categories = array_map('test2pdf_report_text', $report['questionCategories'][$value] ?? []);
            $level = (int) $infoQuestion['level'];
            $pdf->SetFont('Arial', '', 10);
            $pdf->SetTextColor(96);
            $pdf->MultiCell(0, 5, $plugin->get_lang('ReportCategory').': '.($categories ? implode(', ', $categories) : $plugin->get_lang('ReportUncategorized')), 0, 'L', false);
            $pdf->MultiCell(0, 5, $plugin->get_lang('ReportDifficulty').': '.($level > 0 ? $level : $plugin->get_lang('ReportNotSpecified')).' | '.$plugin->get_lang('ReportScore').': '.number_format((float) $infoQuestion['ponderation'], 2, '.', ''), 0, 'L', false);
            $pdf->Ln(1);
        }

        $infoAnswer = getAnswers($courseId, $value);
        $blankAnswers = [];
        foreach ($infoAnswer as $key2 => $value2) {
            $pdf->SetFont('Arial', 'I', 10);
            $pdf->SetTextColor(96);

            if (3 == $infoQuestion['type']) {
                $listAnswerInfo = getAnswerFillInBlanks($value2['answer']);
                $answerText = $listAnswerInfo['text'];
                if ($detailed) {
                    array_push($blankAnswers, ...test2pdf_report_blank_answers($listAnswerInfo['words'] ?? []));
                }

                if (!empty($listAnswerInfo['words_with_bracket'])) {
                    foreach ($listAnswerInfo['words_with_bracket'] as $wordWithBracket) {
                        if (!empty($wordWithBracket)) {
                            $answerText = str_replace($wordWithBracket, '[_____]', $answerText);
                        }
                    }
                }

                $answerText = str_replace(['<p>', '</p>'], ['', '. '], $answerText);
                $pdf->MultiCell(0, 5, removeHtml($answerText), 0, 'L', false);
            } else {
                $pdf->Cell(1, 7, '', 0, 0);
                $pdf->Rect($pdf->x + 2, $pdf->y, 4, 4);
                $pdf->Cell(7, 7, '', 0, 0);
                $pdf->MultiCell(0, 5, ($detailed ? test2pdf_report_choice_label($key2) : $letters[$key2]).' - '.removeHtml($value2['answer']), 0, 'L', false);
            }

            $pdf->Ln(1);
        }
        if ($detailed) {
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->SetTextColor(64);
            $pdf->MultiCell(0, 5, $plugin->get_lang('ReportCorrectAnswers'), 0, 'L', false);
            $pdf->SetFont('Arial', '', 10);

            if (3 === (int) $infoQuestion['type']) {
                foreach ($blankAnswers as $index => $answer) {
                    $pdf->MultiCell(0, 5, ($index + 1).' - '.('' !== $answer ? $answer : $plugin->get_lang('ReportAnswerUnavailable')), 0, 'L', false);
                }
                $hasAnswers = [] !== $blankAnswers;
            } else {
                $options = in_array((int) $infoQuestion['type'], [11, 12], true) ? test2pdf_get_question_options($value) : [];
                $answerLines = test2pdf_report_choice_answers((int) $infoQuestion['type'], $infoAnswer, $options);
                foreach ($answerLines as $line) {
                    $answer = $line['answer'];
                    if (null === $answer || '' === $answer) {
                        $answer = $plugin->get_lang('ReportAnswerUnavailable');
                    }
                    $pdf->MultiCell(0, 5, $line['label'].' - '.$answer, 0, 'L', false);
                }
                $hasAnswers = [] !== $answerLines;
            }
            if (!$hasAnswers) {
                $pdf->MultiCell(0, 5, $plugin->get_lang('ReportAnswerUnavailable'), 0, 'L', false);
            }
        }
        $pdf->Ln(4);
    }
}

if ($detailed) {
    if ([] !== $questionsList) {
        $pdf->AddPage();
    } else {
        $pdf->Ln(4);
    }
    $pdf->SetFont('Arial', 'B', 14);
    $pdf->SetTextColor(64);
    $pdf->MultiCell(0, 7, $plugin->get_lang('ReportSummary'), 0, 'L', false);
    $pdf->SetFont('Arial', '', 11);
    $pdf->MultiCell(0, 5, $plugin->get_lang('ReportPoolNote'), 0, 'L', false);
    $pdf->Ln(2);
    $pdf->MultiCell(0, 6, $plugin->get_lang('ReportTotalQuestions').': '.$report['total'], 0, 'L', false);
    $pdf->MultiCell(0, 6, $plugin->get_lang('ReportExportedQuestions').': '.$report['exported'], 0, 'L', false);
    $pdf->MultiCell(0, 6, $plugin->get_lang('ReportTotalScore').': '.number_format($report['score'], 2, '.', ''), 0, 'L', false);
    $pdf->MultiCell(0, 6, $plugin->get_lang('ReportExportedScore').': '.number_format($report['exportedScore'], 2, '.', ''), 0, 'L', false);
    $pdf->Ln(3);
    $pdf->SetFont('Arial', 'B', 12);
    $pdf->MultiCell(0, 6, $plugin->get_lang('ReportByCategory'), 0, 'L', false);
    $pdf->SetFont('Arial', '', 11);
    foreach ($report['categories'] as $id => $category) {
        $label = 0 === $id ? $plugin->get_lang('ReportUncategorized') : test2pdf_report_text($category['title']);
        $pdf->MultiCell(0, 6, $label.': '.$category['count'], 0, 'L', false);
    }
    $pdf->MultiCell(0, 5, $plugin->get_lang('ReportCategoryNote'), 0, 'L', false);
    $pdf->Ln(3);
    $pdf->SetFont('Arial', 'B', 12);
    $pdf->MultiCell(0, 6, $plugin->get_lang('ReportByDifficulty'), 0, 'L', false);
    $pdf->SetFont('Arial', '', 11);
    foreach ($report['levels'] as $level => $count) {
        $label = $level > 0 ? (string) $level : $plugin->get_lang('ReportNotSpecified');
        $pdf->MultiCell(0, 6, $label.': '.$count, 0, 'L', false);
    }
}
$j = 1;

if ('answer' === $type || 'all' === $type) {
    $answerList = [];
    foreach ($questionsList as $key => $value) {
        $infoQuestion = getInfoQuestion($courseId, $value);

        if (empty($infoQuestion)) {
            continue;
        }

        if ($infoQuestion['question'] == $plugin->get_lang('Statement')) {
            $j = 0;
        } else {
            $answers = '';

            if (
                2 == $infoQuestion['type'] ||
                3 == $infoQuestion['type'] ||
                9 == $infoQuestion['type'] ||
                11 == $infoQuestion['type'] ||
                12 == $infoQuestion['type'] ||
                14 == $infoQuestion['type']
            ) {
                $infoAnswer = getAnswers($courseId, $value);
                $answers .= ' '.($key + $j).' -';

                if (3 == $infoQuestion['type']) {
                    foreach ($infoAnswer as $value2) {
                        $listAnswerInfo = getAnswerFillInBlanks($value2['answer']);
                        if (!empty($listAnswerInfo['words'])) {
                            $answersList = implode(', ', $listAnswerInfo['words']);
                            $answers .= clearStudentAnswer($answersList);
                        }
                    }
                } else {
                    foreach ($infoAnswer as $key2 => $value2) {
                        if (1 == $value2['correct']) {
                            $answers .= ' '.$letters[$key2].',';
                        }
                    }

                    $i = strrpos($answers, ',');
                    if (false !== $i) {
                        $answers = substr($answers, 0, $i);
                    }
                    $answers .= ' ';
                }

                $answerList[] = $answers;
            } else {
                $infoAnswer = getAnswers($courseId, $value);
                foreach ($infoAnswer as $key2 => $value2) {
                    if (1 == $value2['correct']) {
                        $answers .= ' '.($key + $j).' - '.$letters[$key2].' ';

                        break;
                    }
                }
                $answerList[] = $answers;
            }
        }
    }
    $pdf->SetFont('Arial', '', 12);
    $pdf->SetTextColor(64);
    $pdf->Cell(0, 7, $plugin->get_lang('AnswersColumn'), 0, 1, 'L', false);

    $pdf->SetFont('Arial', 'I', 10);
    $pdf->SetTextColor(64, 64, 255);
    $i = 1;
    foreach ($answerList as $resp) {
        $pdf->Cell(50, 6, $resp, 0);
        if (0 == $i % 4) {
            $pdf->Ln();
        }
        $i++;
    }
}

$typeSuffix = 'q';

switch ($type) {
    case 'question':
        $typeSuffix = 'Q';
        break;
    case 'answer':
        $typeSuffix = 'A';
        break;
    case 'all':
        $typeSuffix = 'QA';
        break;
    case 'detailed':
        $typeSuffix = 'DETAIL';
        break;
}

$filename = 'C'.$courseId.'-S'.($sessionId ?: 0).'-Q'.$quizId.'-'.$typeSuffix.'.pdf';
if ($detailed) {
    $content = $pdf->Output($filename, 'S');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="'.$filename.'"');
    header('Cache-Control: private, no-store');
    echo $content;
} else {
    $pdf->Output($filename, 'I');
}
