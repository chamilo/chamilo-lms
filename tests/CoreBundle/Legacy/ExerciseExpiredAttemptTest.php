<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\OraclePlatform;
use ExerciseLib;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Throwable;

/**
 * ExerciseLib::completeExpiredAttempt(): what exercise_submit.php and result.php do when the time limit of an
 * attempt has passed. The expired-in-the-past cases are written to pass on the FROM_UNIXTIME(LEAST(UNIX_TIMESTAMP()))
 * implementation whatever the MySQL time zone is; the expired-in-the-future case was MySQL-time-zone dependent and
 * is pinned on the UTC computation that replaces it.
 */
final class ExerciseExpiredAttemptTest extends KernelTestCase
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
        $request = Request::create('/main/exercise/result.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
    }

    private function exe(string $status, string $exeDate = '2020-01-01 10:00:00'): int
    {
        $this->conn->insert('track_e_exercises', [
            'exe_user_id' => 1, 'c_id' => 1, 'session_id' => null, 'exe_exo_id' => null, 'exe_date' => $exeDate,
            'score' => 0, 'max_score' => 0, 'user_ip' => '10.0.0.1', 'status' => $status, 'data_tracking' => '',
            'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0, 'orig_lp_id' => 0, 'orig_lp_item_id' => 0,
            'exe_duration' => 0, 'orig_lp_item_view_id' => 0, 'questions_to_check' => '',
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function row(int $id): array
    {
        return $this->conn->fetchAssociative('SELECT status, exe_date FROM track_e_exercises WHERE exe_id = ?', [$id]);
    }

    public function testAnIncompleteAttemptEndsAtItsTimeLimitWhenThatIsInThePast(): void
    {
        $id = $this->exe('incomplete');

        ExerciseLib::completeExpiredAttempt($id, '2020-06-15 08:30:00');

        $this->assertSame(['status' => 'completed', 'exe_date' => '2020-06-15 08:30:00'], $this->row($id));
    }

    public function testOnlyTheGivenAttemptIsTouched(): void
    {
        $target = $this->exe('incomplete');
        $other = $this->exe('incomplete');

        ExerciseLib::completeExpiredAttempt($target, '2020-06-15 08:30:00');

        $this->assertSame(['status' => 'incomplete', 'exe_date' => '2020-01-01 10:00:00'], $this->row($other));
    }

    public function testAnAttemptThatIsNotIncompleteIsLeftAlone(): void
    {
        $completed = $this->exe('completed');
        $blank = $this->exe('');

        ExerciseLib::completeExpiredAttempt($completed, '2020-06-15 08:30:00');
        ExerciseLib::completeExpiredAttempt($blank, '2020-06-15 08:30:00');

        $this->assertSame(['status' => 'completed', 'exe_date' => '2020-01-01 10:00:00'], $this->row($completed));
        // The empty status is NULL on Oracle, which has no empty string.
        $emptyStatus = $this->conn->getDatabasePlatform() instanceof OraclePlatform ? null : '';
        $this->assertSame(['status' => $emptyStatus, 'exe_date' => '2020-01-01 10:00:00'], $this->row($blank));
    }

    public function testAQuoteInTheTimeLimitCannotBreakOutOfTheStatement(): void
    {
        $id = $this->exe('incomplete');

        try {
            ExerciseLib::completeExpiredAttempt($id, "2020-06-15' OR '1'='1");
        } catch (Throwable) {
            // an unreadable time limit may be refused or ignored, but it must never widen the update
        }

        $this->assertSame(0, (int) $this->conn->fetchOne(
            "SELECT COUNT(*) FROM track_e_exercises WHERE status = 'completed' AND exe_id <> ?",
            [$id]
        ));
    }

    public function testATimeLimitStillAheadEndsTheAttemptNowInUtc(): void
    {
        $id = $this->exe('incomplete');
        $before = time();

        ExerciseLib::completeExpiredAttempt($id, gmdate('Y-m-d H:i:s', $before + 7200));

        $row = $this->row($id);
        $this->assertSame('completed', $row['status']);
        $endedAt = (int) strtotime($row['exe_date'].' UTC');
        $this->assertGreaterThanOrEqual($before, $endedAt);
        $this->assertLessThanOrEqual(time(), $endedAt);
    }
}
