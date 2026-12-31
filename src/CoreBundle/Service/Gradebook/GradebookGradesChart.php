<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Gradebook;

use CpChart\Data;
use CpChart\Image;

/**
 * The lines of the scores of a learner and of the average of the group, as a picture for the PDF of the grades.
 */
final class GradebookGradesChart
{
    private const int WIDTH = 700;
    private const int HEIGHT = 500;

    /**
     * @param array{labels: list<string>, mine: list<float>, average: list<float>} $chart
     *
     * @return string a data: URI
     */
    public static function render(array $chart, string $title, string $mineLabel, string $averageLabel): string
    {
        $data = new Data();
        $data->addPoints(array_map(strval(...), $chart['mine']), $mineLabel);
        $data->addPoints(array_map(strval(...), $chart['average']), $averageLabel);
        $data->addPoints(array_map(
            static fn (string $label): string => mb_strimwidth($label, 0, 30, '…'),
            $chart['labels'],
        ), 'labels');
        $data->setAbscissa('labels');

        $image = new Image(self::WIDTH, self::HEIGHT, $data);
        $image->Antialias = false;
        $image->setFontProperties([
            'FontName' => \dirname(__DIR__, 4).'/public/fonts/Harmattan/Harmattan-Regular.ttf',
            'FontSize' => 10,
        ]);
        $image->drawRectangle(0, 0, self::WIDTH - 1, self::HEIGHT - 1, ['R' => 0, 'G' => 0, 'B' => 0]);
        $image->drawText(20, 18, $title, ['FontSize' => 11, 'Align' => TEXT_ALIGN_BOTTOMLEFT]);
        $image->setGraphArea(50, 30, self::WIDTH - 50, self::HEIGHT - 70);
        $image->drawScale([
            'XMargin' => AUTO,
            'YMargin' => 10,
            'Floating' => true,
            'GridR' => 200,
            'GridG' => 200,
            'GridB' => 200,
            'DrawSubTicks' => true,
            'CycleBackground' => true,
            'LabelRotation' => 10,
        ]);
        $image->drawLineChart();
        $image->drawPlotChart([
            'DisplayValues' => true,
            'PlotBorder' => true,
            'BorderSize' => 2,
            'Surrounding' => -60,
            'BorderAlpha' => 80,
        ]);
        $image->drawLegend(self::WIDTH - 180, 9, [
            'Style' => LEGEND_NOBORDER,
            'Mode' => LEGEND_HORIZONTAL,
            'FontR' => 0,
            'FontG' => 0,
            'FontB' => 0,
        ]);

        return $image->toDataURI();
    }
}
