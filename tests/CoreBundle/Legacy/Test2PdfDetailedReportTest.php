<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

final class Test2PdfDetailedReportTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once \dirname(__DIR__, 3).'/public/plugin/Test2Pdf/src/test2pdf.lib.php';
    }

    public function testChoiceLabelsContinueAfterZ(): void
    {
        self::assertSame('a', test2pdf_report_choice_label(0));
        self::assertSame('z', test2pdf_report_choice_label(25));
        self::assertSame('aa', test2pdf_report_choice_label(26));
        self::assertSame('ab', test2pdf_report_choice_label(27));
        self::assertSame('ba', test2pdf_report_choice_label(52));
    }

    public function testChoiceAnswerKeyOnlyContainsCorrectChoices(): void
    {
        $answers = [
            ['correct' => '1', 'position' => 1, 'answer' => '<b>Correct &amp; safe</b>'],
            ['correct' => 0, 'position' => 2, 'answer' => 'Wrong'],
            ['correct' => 1, 'position' => 3, 'answer' => '0'],
            ['correct' => 1, 'position' => 666, 'answer' => "Don't know"],
        ];

        foreach ([1, 2, 9, 10, 14] as $type) {
            self::assertSame(
                [['label' => 'a', 'answer' => 'Correct & safe'], ['label' => 'c', 'answer' => '0']],
                test2pdf_report_choice_answers($type, $answers, [])
            );
        }
        self::assertSame([], test2pdf_report_choice_answers(1, [], []));
    }

    public function testTrueFalseKeysResolveOptionIdsBeforeLegacyPositions(): void
    {
        $options = [
            ['iid' => 40, 'position' => 1, 'title' => 'True'],
            ['iid' => 41, 'position' => 2, 'title' => 'False'],
        ];
        $answers = [
            ['correct' => 41, 'position' => 1, 'answer' => 'A'],
            ['correct' => 1, 'position' => 2, 'answer' => 'B'],
            ['correct' => 999, 'position' => 3, 'answer' => 'C'],
            ['correct' => 0, 'position' => 4, 'answer' => 'D'],
        ];

        foreach ([11, 12] as $type) {
            self::assertSame(
                [
                    ['label' => 'a', 'answer' => 'False'],
                    ['label' => 'b', 'answer' => 'True'],
                    ['label' => 'c', 'answer' => null],
                    ['label' => 'd', 'answer' => null],
                ],
                test2pdf_report_choice_answers($type, $answers, $options)
            );
        }
        $options[1]['iid'] = 1;
        self::assertSame('False', test2pdf_report_choice_answers(11, [$answers[1]], $options)[0]['answer']);
    }

    public function testBlankKeysDistinguishMenuDistractorsFromAcceptedAlternatives(): void
    {
        self::assertSame(
            ['Paris', 'red / crimson', 'A & B', '0'],
            test2pdf_report_blank_answers(['Paris|Rome|Berlin', 'red||crimson', '<b>A &amp; B</b>', '0'])
        );
        self::assertSame([], test2pdf_report_blank_answers([]));
    }

    public function testSummarySeparatesExportableQuestionsAndCountsUncategorizedEntries(): void
    {
        $rows = [
            ['questionId' => 1, 'questionType' => 1, 'difficulty' => 2, 'score' => 1.25],
            ['questionId' => 2, 'questionType' => 5, 'difficulty' => 0, 'score' => 3.5],
            ['questionId' => 3, 'questionType' => 3, 'difficulty' => 2, 'score' => 0.75],
        ];
        $summary = test2pdf_build_report_summary($rows, [1 => [10 => 'Same', 11 => 'Same'], 2 => [10 => 'Same']]);

        self::assertSame(3, $summary['total']);
        self::assertSame(2, $summary['exported']);
        self::assertSame(5.5, $summary['score']);
        self::assertSame(2.0, $summary['exportedScore']);
        self::assertSame([0 => 1, 2 => 2], $summary['levels']);
        self::assertSame(['title' => 'Same', 'count' => 2], $summary['categories'][10]);
        self::assertSame(['title' => 'Same', 'count' => 1], $summary['categories'][11]);
        self::assertSame(['title' => '', 'count' => 1], $summary['categories'][0]);
        $empty = test2pdf_build_report_summary([], []);
        self::assertSame(0, $empty['total']);
        self::assertSame(0.0, $empty['score']);
        self::assertSame([], $empty['categories']);
    }
}
