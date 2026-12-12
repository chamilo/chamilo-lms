<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\AiOpenAnswerScoreParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The teacher applies the suggested score to the grade field: a wrongly read score (810 for "8/10")
 * does not match any grade and the answer stays at 0.
 */
final class AiOpenAnswerScoreParserTest extends TestCase
{
    #[DataProvider('scoreProvider')]
    public function testParse(string $line, float $maxScore, bool $allowDecimals, float|int $expected): void
    {
        $this->assertSame($expected, AiOpenAnswerScoreParser::parse($line, $maxScore, $allowDecimals));
    }

    /**
     * @return iterable<string, array{string, float, bool, float|int}>
     */
    public static function scoreProvider(): iterable
    {
        yield 'plain integer' => ['8', 10.0, false, 8];

        yield 'fraction of the maximum' => ['8/10', 10.0, false, 8];

        yield 'with a label' => ['Score: 8/10', 10.0, false, 8];

        yield 'markdown bold' => ['**9**', 10.0, false, 9];

        yield 'decimal rounded when decimals are not allowed' => ['7.5', 10.0, false, 8];

        yield 'decimal kept when decimals are allowed' => ['7.5/10', 10.0, true, 7.5];

        yield 'decimal comma' => ['Puntuación: 7,25', 10.0, true, 7.25];

        yield 'above the maximum' => ['12', 10.0, false, 10];

        yield 'no number' => ['no score', 10.0, false, 0];

        yield 'empty' => ['', 10.0, false, 0];
    }
}
