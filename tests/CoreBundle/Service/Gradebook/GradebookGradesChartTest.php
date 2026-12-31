<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Gradebook;

use Chamilo\CoreBundle\Service\Gradebook\GradebookGradesChart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GradebookGradesChartTest extends TestCase
{
    /**
     * @param list<string> $labels
     * @param list<float>  $mine
     * @param list<float>  $average
     */
    #[DataProvider('charts')]
    public function testItDrawsAPicture(array $labels, array $mine, array $average): void
    {
        $uri = GradebookGradesChart::render(['labels' => $labels, 'mine' => $mine, 'average' => $average], 'Results', 'Me', 'Average');

        self::assertStringStartsWith('data:image/png;base64,', $uri);
        $size = getimagesizefromstring((string) base64_decode(substr($uri, 22), true));
        self::assertIsArray($size);
        self::assertSame([700, 500], [$size[0], $size[1]]);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: list<float>, 2: list<float>}>
     */
    public static function charts(): iterable
    {
        yield 'one assessment' => [['Final'], [45.0], [67.5]];

        yield 'nobody has a score' => [['Final', 'Oral'], [0.0, 0.0], [0.0, 0.0]];

        yield 'the same score everywhere' => [['Final', 'Oral'], [50.0, 50.0], [50.0, 50.0]];

        yield 'many assessments with long names' => [
            array_map(static fn (int $n): string => 'Évaluation écrite du chapitre número '.$n, range(1, 30)),
            array_map('floatval', range(1, 30)),
            array_map('floatval', range(30, 1)),
        ];
    }
}
