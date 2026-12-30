<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

/**
 * Reads the score the AI returns on the first line of an open answer grading.
 *
 * The line is free text ("8", "8/10", "Score: 7,5 out of 10"), so the first number is used. Digits of
 * the "/10" part, or the decimal separator, must never be glued to it.
 */
final class AiOpenAnswerScoreParser
{
    /**
     * @return float|int the first number of the line, kept between 0 and the question maximum, as an integer
     *                   unless decimal scores are allowed
     */
    public static function parse(string $scoreLine, float $maxScore, bool $allowDecimals): float|int
    {
        if (1 !== preg_match('/\d+(?:[.,]\d+)?/', $scoreLine, $matches)) {
            return 0;
        }

        $score = (float) str_replace(',', '.', $matches[0]);
        $score = max(0.0, $maxScore > 0.0 ? min($score, $maxScore) : $score);

        return $allowDecimals ? round($score, 2) : (int) round($score);
    }
}
