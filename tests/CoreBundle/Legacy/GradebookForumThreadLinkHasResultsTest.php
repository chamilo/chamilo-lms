<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use ForumThreadLink;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * ForumThreadLink::has_results() is true when at least one learner has a score for THIS thread, that is when
 * c_forum_thread_qualify holds a row for the thread. Owner decision: the old query was a syntax error.
 */
final class GradebookForumThreadLinkHasResultsTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/gradebook/index.php');
        $request->setSession($session);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        if (!class_exists(ForumThreadLink::class, false)) {
            require_once __DIR__.'/../../../public/main/gradebook/lib/be/forumthreadlink.class.php';
        }
    }

    private function thread(): int
    {
        $this->conn->insert('c_forum_thread', [
            'title' => 'hr_thread_'.(++$this->seq),
            'thread_date' => '2020-01-01 00:00:00',
            'thread_sticky' => 0,
            'locked' => 0,
            'thread_qualify_max' => 10,
            'thread_weight' => 0,
            'thread_peer_qualify' => 0,
        ]);

        return (int) $this->conn->lastInsertId();
    }

    private function score(int $threadId): void
    {
        $userId = (int) $this->conn->fetchOne('SELECT id FROM user ORDER BY id LIMIT 1');
        $this->conn->executeStatement(
            'INSERT INTO c_forum_thread_qualify (user_id, thread_id, qualify_user_id, c_id, `qualify`, qualify_time) VALUES (?, ?, ?, 1, 5, \'2020-01-01 10:00:00\')',
            [$userId, $threadId, $userId]
        );
    }

    private function hasResults(int $threadId): bool
    {
        $link = new ForumThreadLink();
        $link->set_ref_id($threadId);

        return $link->has_results();
    }

    public function testThreadWithoutScoresHasNoResults(): void
    {
        $this->assertFalse($this->hasResults($this->thread()));
    }

    public function testThreadWithAScoreHasResults(): void
    {
        $thread = $this->thread();
        $this->score($thread);

        $this->assertTrue($this->hasResults($thread));
    }

    public function testScoresOfAnotherThreadDoNotCount(): void
    {
        $scored = $this->thread();
        $empty = $this->thread();
        $this->score($scored);

        $this->assertFalse($this->hasResults($empty));
        $this->assertTrue($this->hasResults($scored));
    }
}
