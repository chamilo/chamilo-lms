<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Event;
use Exercise;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Exercise::setBlockedCategories() (exercise_question_reminder.php) and Event::moveExerciseAttemptDate()
 * (exercise_submit.php, resume of a test with a time control): the two writes of the test pages.
 */
final class W3aExerciseAttemptWritesTest extends KernelTestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/exercise/exercise_submit.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function exe(): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => 1, 'c_id' => 1, 'session_id' => null, 'exe_exo_id' => null, 'exe_date' => '2020-01-01 10:00:00',
            'score' => 0, 'max_score' => 0, 'user_ip' => '10.0.0.1', 'status' => 'incomplete', 'data_tracking' => '',
            'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0, 'orig_lp_id' => 0, 'orig_lp_item_id' => 0,
            'exe_duration' => 0, 'orig_lp_item_view_id' => 0, 'questions_to_check' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function attempt(int $exeId, int $questionId, string $tms): int
    {
        $this->conn->insert('track_e_attempt', [
            'exe_id' => $exeId, 'user_id' => 1, 'question_id' => $questionId, 'answer' => '', 'teacher_comment' => '',
            'marks' => 0, 'tms' => $tms, 'seconds_spent' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function blocked(int $exeId): ?string
    {
        $v = $this->conn->fetchOne('SELECT blocked_categories FROM track_e_exercises WHERE exe_id = ?', [$exeId]);

        return false === $v ? null : $v;
    }

    private function tms(int $id): string
    {
        return (string) $this->conn->fetchOne('SELECT tms FROM track_e_attempt WHERE id = ?', [$id]);
    }

    public function testTheBlockedCategoriesOfOnlyTheGivenAttemptAreStored(): void
    {
        $a = $this->exe();
        $b = $this->exe();

        (new Exercise())->setBlockedCategories($a, '3,7');

        $this->assertSame('3,7', $this->blocked($a));
        $this->assertNotSame('3,7', $this->blocked($b));
        (new Exercise())->setBlockedCategories($a, '3,7,9');
        $this->assertSame('3,7,9', $this->blocked($a));
    }

    public function testAQuoteInTheBlockedCategoriesIsStoredAsIs(): void
    {
        $a = $this->exe();

        (new Exercise())->setBlockedCategories($a, "1,'2");

        $this->assertSame("1,'2", $this->blocked($a));
    }

    public function testOnlyTheAnswersOfTheAttemptWithTheExactDateAreMoved(): void
    {
        $a = $this->exe();
        $b = $this->exe();
        $match = $this->attempt($a, 1, '2020-03-04 05:06:07');
        $sameDateOtherQuestion = $this->attempt($a, 2, '2020-03-04 05:06:07');
        $otherDate = $this->attempt($a, 3, '2020-03-04 05:06:08');
        $otherAttempt = $this->attempt($b, 1, '2020-03-04 05:06:07');

        Event::moveExerciseAttemptDate($a, '2020-03-04 05:06:07', '2021-01-02 03:04:05');

        $this->assertSame('2021-01-02 03:04:05', $this->tms($match));
        $this->assertSame('2021-01-02 03:04:05', $this->tms($sameDateOtherQuestion));
        $this->assertSame('2020-03-04 05:06:08', $this->tms($otherDate));
        $this->assertSame('2020-03-04 05:06:07', $this->tms($otherAttempt));
    }

    public function testADateThatMatchesNothingChangesNothing(): void
    {
        $a = $this->exe();
        $row = $this->attempt($a, 1, '2020-03-04 05:06:07');

        Event::moveExerciseAttemptDate($a, '2019-01-01 00:00:00', '2021-01-02 03:04:05');

        $this->assertSame('2020-03-04 05:06:07', $this->tms($row));
    }

    public function testAnUnreadableDateChangesNothing(): void
    {
        $a = $this->exe();
        $row = $this->attempt($a, 1, '2020-03-04 05:06:07');

        Event::moveExerciseAttemptDate($a, "2020-03-04' OR '1'='1", '2021-01-02 03:04:05');
        Event::moveExerciseAttemptDate($a, '2020-03-04 05:06:07', 'garbage');

        $this->assertSame('2020-03-04 05:06:07', $this->tms($row));
    }
}
