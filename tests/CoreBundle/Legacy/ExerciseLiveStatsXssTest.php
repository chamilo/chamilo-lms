<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use ExerciseLib;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use const ENT_QUOTES;

/**
 * A learner's own firstname/lastname is stored without sanitizing. exercise.ajax.php's
 * get_live_stats action used to put it RAW into the jqGrid row ('cell' array), which free-jqgrid
 * then renders as HTML because Display::grid_js sets formatter='' on every column. That let a
 * malicious student's name execute as script in the teacher's own session (refs legacy-ajax-01).
 */
final class ExerciseLiveStatsXssTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const PAYLOAD_FIRSTNAME = '<script>alert(1)</script>';
    private const PAYLOAD_LASTNAME = '<img src=x onerror=alert(2)>';

    public function testGetLiveStatsSourceEscapesTheNameCellsBeforeBuildingTheResponse(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/exercise.ajax.php');

        $start = strpos($source, "case 'get_live_stats':");
        self::assertNotFalse($start, 'get_live_stats case is missing from exercise.ajax.php');
        $responseEcho = strpos($source, 'echo json_encode($response);', $start);
        self::assertNotFalse($responseEcho, 'get_live_stats must still echo the jqGrid response as JSON.');
        $end = strpos($source, 'break;', $responseEcho);
        self::assertNotFalse($end);
        $caseBody = substr($source, $start, $end - $start);

        self::assertStringContainsString(
            "htmlspecialchars((string) \$row['firstname']",
            $caseBody,
            'get_live_stats must escape the firstname cell before it reaches the jqGrid response.'
        );
        self::assertStringContainsString(
            "htmlspecialchars((string) \$row['lastname']",
            $caseBody,
            'get_live_stats must escape the lastname cell before it reaches the jqGrid response.'
        );
    }
}
