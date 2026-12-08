<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Result;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Result::deleteAttempt(): the delete of one attempt of a result in gradebook_view_result.php.
 */
final class W3aGradebookResultAttemptDeleteTest extends KernelTestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/gradebook/gradebook_view_result.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function createResult(): int
    {
        $this->conn->executeStatement("INSERT INTO gradebook_result (created_at, score) VALUES ('2020-01-01 00:00:00', 1)");

        return (int) $this->conn->lastInsertId();
    }

    private function attempt(int $resultId): int
    {
        $this->conn->executeStatement(
            "INSERT INTO gradebook_result_attempt (result_id, score, created_at, updated_at) VALUES (?, 2, '2020-01-01 00:00:00', '2020-01-01 00:00:00')",
            [$resultId]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function exists(int $attemptId): bool
    {
        return false !== $this->conn->fetchOne('SELECT id FROM gradebook_result_attempt WHERE id = ?', [$attemptId]);
    }

    public function testOnlyTheGivenAttemptOfTheGivenResultIsDeleted(): void
    {
        $result = $this->createResult();
        $other = $this->createResult();
        $target = $this->attempt($result);
        $sibling = $this->attempt($result);
        $foreign = $this->attempt($other);

        Result::deleteAttempt($result, $target);

        $this->assertFalse($this->exists($target));
        $this->assertTrue($this->exists($sibling));
        $this->assertTrue($this->exists($foreign));
    }

    public function testAnAttemptOfAnotherResultIsNotDeletedThroughThisResult(): void
    {
        $result = $this->createResult();
        $other = $this->createResult();
        $foreign = $this->attempt($other);

        Result::deleteAttempt($result, $foreign);

        $this->assertTrue($this->exists($foreign), 'the result id scopes the delete: a teacher cannot reach another result');
    }
}
