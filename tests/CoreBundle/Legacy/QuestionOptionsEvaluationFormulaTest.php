<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionOptionsEvaluationPlugin;

/**
 * The plugin penalty is a question-count formula: two right answers and one wrong answer on a
 * three-question test must score one third of the maximum with "Successes - Failures", not two thirds.
 */
final class QuestionOptionsEvaluationFormulaTest extends TestCase
{
    #[DataProvider('formulaProvider')]
    public function testPenaltyFormulasScaleToTheExerciseMaximum(
        int $formula,
        int $correct,
        int $incorrect,
        int $totalQuestions,
        float $maxScore,
        float $expected,
    ): void {
        self::assertEqualsWithDelta(
            $expected,
            QuestionOptionsEvaluationPlugin::computeFormulaScore(
                $formula,
                $correct,
                $incorrect,
                $totalQuestions,
                $maxScore,
            ),
            0.0001,
        );
    }

    /**
     * @return iterable<string, array{int, int, int, int, float, float}>
     */
    public static function formulaProvider(): iterable
    {
        yield 'successes minus failures on the reported 2/1/3 quiz' => [
            QuestionOptionsEvaluationPlugin::FORMULA_SUCCESS_MINUS_FAILURES,
            2,
            1,
            3,
            20.0,
            20.0 / 3.0,
        ];

        yield 'successes minus half failures' => [
            QuestionOptionsEvaluationPlugin::FORMULA_SUCCESS_MINUS_HALF_FAILURES,
            2,
            1,
            3,
            20.0,
            10.0,
        ];

        yield 'successes minus a third of failures' => [
            QuestionOptionsEvaluationPlugin::FORMULA_SUCCESS_MINUS_THIRD_FAILURES,
            2,
            1,
            3,
            20.0,
            100.0 / 9.0,
        ];

        yield 'all correct keeps the full maximum' => [
            QuestionOptionsEvaluationPlugin::FORMULA_SUCCESS_MINUS_FAILURES,
            3,
            0,
            3,
            20.0,
            20.0,
        ];

        yield 'more failures than successes cannot go below zero' => [
            QuestionOptionsEvaluationPlugin::FORMULA_SUCCESS_MINUS_FAILURES,
            0,
            3,
            3,
            20.0,
            0.0,
        ];
    }

    public function testUnpenalizedNativeScoreIsNotThePluginResult(): void
    {
        $nativeScore = (2 / 3) * 20;
        $penalizedScore = QuestionOptionsEvaluationPlugin::computeFormulaScore(
            QuestionOptionsEvaluationPlugin::FORMULA_SUCCESS_MINUS_FAILURES,
            2,
            1,
            3,
            20.0,
        );

        self::assertEqualsWithDelta(40.0 / 3.0, $nativeScore, 0.0001);
        self::assertEqualsWithDelta(20.0 / 3.0, $penalizedScore, 0.0001);
        self::assertNotEqualsWithDelta($nativeScore, $penalizedScore, 0.0001);
    }
}
