<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Answer;
use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The answer table reads and writes of exercise/multiple_answer_dropdown_admin.php, extracted as static methods
 * of Answer.
 */
final class W3aQuizAnswerRowsTest extends KernelTestCase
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
        $request = Request::create('/main/exercise/admin.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function question(): int
    {
        $this->conn->executeStatement(
            'INSERT INTO c_quiz_question (question, description, ponderation, position, type, level, mandatory) VALUES (?, ?, 1, 1, 1, 1, 0)',
            ['w3a q', '']
        );

        return (int) $this->conn->lastInsertId();
    }

    private function answer(int $questionId, string $text, int $correct, float $weight, int $position): int
    {
        $this->conn->executeStatement(
            'INSERT INTO c_quiz_answer (question_id, answer, correct, ponderation, position) VALUES (?, ?, ?, ?, ?)',
            [$questionId, $text, $correct, $weight, $position]
        );

        return (int) $this->conn->lastInsertId();
    }

    /**
     * @return array<int, array{0: int, 1: float}>
     */
    private function state(int $questionId): array
    {
        $out = [];
        foreach ($this->conn->fetchAllAssociative('SELECT iid, correct, ponderation FROM c_quiz_answer WHERE question_id = ? ORDER BY iid', [$questionId]) as $r) {
            $out[(int) $r['iid']] = [(int) $r['correct'], (float) $r['ponderation']];
        }

        return $out;
    }

    public function testTheOptionsOfOnlyTheQuestionAreListedInPositionOrder(): void
    {
        $q = $this->question();
        $other = $this->question();
        $second = $this->answer($q, 'second', 0, 0, 2);
        $first = $this->answer($q, 'first', 1, 3, 1);
        $this->answer($other, 'foreign', 0, 0, 1);

        $rows = Answer::getAnswerOptionRows($q);

        $this->assertSame([$first, $second], array_map('intval', array_column($rows, 'iid')));
        $this->assertSame(['first', 'second'], array_column($rows, 'answer'));
        $this->assertSame([], Answer::getAnswerOptionRows($q + 99999));
    }

    public function testOnlyTheCorrectOptionsAreListedWithTheirWeightInPositionOrder(): void
    {
        $q = $this->question();
        $other = $this->question();
        $b = $this->answer($q, 'b', 1, 2.5, 2);
        $this->answer($q, 'wrong', 0, 9, 1);
        $a = $this->answer($q, 'a', 1, 1.5, 0);
        $this->answer($other, 'foreign', 1, 4, 1);

        $rows = Answer::getCorrectAnswerRows($q);

        $this->assertSame([$a, $b], array_map('intval', array_column($rows, 'iid')));
        $this->assertSame([1.5, 2.5], array_map('floatval', array_column($rows, 'ponderation')));
        foreach (['iid', 'answer', 'ponderation'] as $key) {
            $this->assertArrayHasKey($key, $rows[0]);
        }
    }

    public function testTheResetClearsOnlyTheQuestion(): void
    {
        $q = $this->question();
        $other = $this->question();
        $a = $this->answer($q, 'a', 1, 2, 1);
        $b = $this->answer($q, 'b', 1, 3, 2);
        $c = $this->answer($other, 'c', 1, 4, 1);

        Answer::resetCorrectAndWeighting($q);

        $this->assertSame([$a => [0, 0.0], $b => [0, 0.0]], $this->state($q));
        $this->assertSame([$c => [1, 4.0]], $this->state($other));
    }

    public function testOnlyTheGivenOptionsOfTheQuestionAreMarkedCorrect(): void
    {
        $q = $this->question();
        $other = $this->question();
        $a = $this->answer($q, 'a', 0, 0, 1);
        $b = $this->answer($q, 'b', 0, 0, 2);
        $c = $this->answer($q, 'c', 0, 0, 3);
        $foreign = $this->answer($other, 'f', 0, 0, 1);

        Answer::markAnswersCorrect($q, [$a, $c, $foreign]);

        $this->assertSame([$a => [1, 0.0], $b => [0, 0.0], $c => [1, 0.0]], $this->state($q));
        $this->assertSame([$foreign => [0, 0.0]], $this->state($other), 'an option of another question is not touched');
    }

    public function testTheWeightIsSetOnlyOnTheGivenOptionOfTheQuestion(): void
    {
        $q = $this->question();
        $other = $this->question();
        $a = $this->answer($q, 'a', 1, 0, 1);
        $b = $this->answer($q, 'b', 1, 0, 2);
        $foreign = $this->answer($other, 'f', 1, 0, 1);

        Answer::setAnswerWeighting($q, $a, 2.5);
        Answer::setAnswerWeighting($q, $foreign, 7.0);

        $this->assertSame([$a => [1, 2.5], $b => [1, 0.0]], $this->state($q));
        $this->assertSame([$foreign => [1, 0.0]], $this->state($other), 'the question id scopes the update');
    }
}
