<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use ExerciseLib;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * ExerciseLib::getAttemptRevisionHistory(): the table of exercise/exercise_history.php. The page joined
 * c_quiz_question.id (now iid) and user.user_id (now id), so it listed nothing.
 */
final class W23AttemptRevisionHistoryTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function question(string $text, int $position): int
    {
        $conn = $this->getEntityManager()->getConnection();
        $conn->insert('c_quiz_question', ['question' => $text, 'ponderation' => 1.0, 'position' => $position, 'type' => 1, 'level' => 0, 'mandatory' => 0, 'extra' => '']);

        return (int) $conn->lastInsertId();
    }

    private function attempt(): int
    {
        $conn = $this->getEntityManager()->getConnection();
        $conn->insert('track_e_exercises', [
            'exe_user_id' => 1, 'c_id' => 1, 'session_id' => null, 'exe_exo_id' => null,
            'exe_date' => '2020-01-01 10:00:00', 'score' => 0, 'max_score' => 10, 'user_ip' => '10.0.0.1',
            'status' => '', 'data_tracking' => '', 'start_date' => '2020-01-01 09:00:00', 'steps_counter' => 0,
            'orig_lp_id' => 0, 'orig_lp_item_id' => 0, 'exe_duration' => 0, 'orig_lp_item_view_id' => 0,
            'questions_to_check' => '',
        ]);

        return (int) $conn->lastInsertId();
    }

    private function revision(int $exeId, int $questionId, float $marks, int $author, string $comment, string $date): void
    {
        $this->getEntityManager()->getConnection()->insert('track_e_attempt_qualify', [
            'exe_id' => $exeId, 'question_id' => $questionId, 'marks' => $marks, 'insert_date' => $date,
            'author' => $author, 'teacher_comment' => $comment, 'session_id' => 0, 'final' => 1,
        ]);
    }

    public function testTheRevisionsOfTheAttemptAreListedByQuestionPositionWithTheirAuthor(): void
    {
        $conn = $this->getEntityManager()->getConnection();
        $teacher = $this->createUser('w23rh-teacher');
        $this->getEntityManager()->flush();
        $conn->update('user', ['firstname' => 'Tina', 'lastname' => 'Teacher'], ['id' => $teacher->getId()]);
        $second = $this->question('w23 second', 2);
        $first = $this->question('w23 first', 1);
        $exe = $this->attempt();
        $otherExe = $this->attempt();
        $this->revision($exe, $second, 2.5, (int) $teacher->getId(), 'good', '2020-02-02 10:00:00');
        $this->revision($exe, $first, 1.0, (int) $teacher->getId(), '', '2020-02-01 10:00:00');
        $this->revision($otherExe, $first, 9.0, (int) $teacher->getId(), 'other attempt', '2020-02-03 10:00:00');
        $this->getEntityManager()->clear();

        $rows = ExerciseLib::getAttemptRevisionHistory($exe);

        $this->assertSame(['w23 first', 'w23 second'], array_column($rows, 'question'));
        $this->assertSame([1.0, 2.5], array_column($rows, 'marks'));
        $this->assertSame(['', 'good'], array_column($rows, 'teacher_comment'));
        $this->assertSame(['Tina', 'Tina'], array_column($rows, 'firstname'));
        $this->assertSame(['Teacher', 'Teacher'], array_column($rows, 'lastname'));
        $this->assertSame(['2020-02-01 10:00:00', '2020-02-02 10:00:00'], array_column($rows, 'insert_date'));
        $this->assertSame([], ExerciseLib::getAttemptRevisionHistory(987654321));
    }

    public function testSeveralRevisionsOfOneQuestionKeepTheirSavingOrder(): void
    {
        $q = $this->question('w23 same', 1);
        $exe = $this->attempt();
        $this->revision($exe, $q, 1.0, 0, 'first', '2020-04-01 10:00:00');
        $this->revision($exe, $q, 2.0, 0, 'second', '2020-04-02 10:00:00');
        $this->revision($exe, $q, 3.0, 0, 'third', '2020-04-03 10:00:00');

        $this->assertSame(['first', 'second', 'third'], array_column(ExerciseLib::getAttemptRevisionHistory($exe), 'teacher_comment'));
    }

    public function testARevisionWithoutAuthorIsTheOriginalValueAndIsKept(): void
    {
        $q = $this->question('w23 q', 1);
        $exe = $this->attempt();
        $this->revision($exe, $q, 3.0, 0, '', '2020-03-01 10:00:00');

        $rows = ExerciseLib::getAttemptRevisionHistory($exe);

        $this->assertCount(1, $rows);
        $this->assertSame($this->rawEmpty(), $rows[0]['firstname']);
        $this->assertSame($this->rawEmpty(), $rows[0]['lastname']);
    }
}
