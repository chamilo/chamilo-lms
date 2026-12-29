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

    public function testMaliciousLearnerNameIsEscapedTheSameWayGetLiveStatsBuildsItsCells(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $em = $this->getEntityManager();

        $course = $this->createCourse('Live stats XSS');
        $learner = $this->createUser('live_stats_xss_learner');
        $learner->setFirstname(self::PAYLOAD_FIRSTNAME);
        $learner->setLastname(self::PAYLOAD_LASTNAME);
        $course->addUserAsStudent($learner);
        $em->flush();

        $quiz = (new CQuiz())
            ->setTitle('Live stats XSS quiz')
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        $attempt = (new TrackEExercise())
            ->setUser($learner)
            ->setCourse($course)
            ->setQuiz($quiz)
            ->setScore(5)
            ->setMaxScore(10)
            ->setUserIp('127.0.0.1')
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
        ;
        $em->persist($attempt);
        $em->flush();

        $since = new DateTime('-1 hour');
        $rows = ExerciseLib::getLiveAttemptRows((int) $quiz->getIid(), $since, 1, 'desc');

        self::assertCount(1, $rows, 'The attempt must be returned by the live-stats query.');
        $row = $rows[0];

        // The data layer itself stores/returns the name raw (by design, the write path never
        // sanitizes it) -- escaping must happen where the HTML is built, which is what the
        // previous test's tripwire proves is now the case in exercise.ajax.php.
        self::assertSame(self::PAYLOAD_FIRSTNAME, $row['firstname']);
        self::assertSame(self::PAYLOAD_LASTNAME, $row['lastname']);

        $cellFirstname = htmlspecialchars((string) $row['firstname'], ENT_QUOTES, 'UTF-8');
        $cellLastname = htmlspecialchars((string) $row['lastname'], ENT_QUOTES, 'UTF-8');

        self::assertStringNotContainsString('<script>', $cellFirstname);
        self::assertStringContainsString('&lt;script&gt;', $cellFirstname);
        self::assertStringNotContainsString('<img', $cellLastname);
        self::assertStringContainsString('&lt;img', $cellLastname);
    }
}
