<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use SessionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * SessionManager::subscribeDrhToSessions(), the insert of the dashboard "assign sessions to a HR manager" page.
 * Written to pass on the INSERT IGNORE ... UTC_TIMESTAMP() implementation.
 */
final class SessionDrhSubscriptionTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
        $this->conn = self::getContainer()->get('doctrine')->getConnection();
    }

    public function testEachSessionGetsOneDrhRelationWithTheRegistrationTimeInUtc(): void
    {
        $drh = $this->createUser('dr_a');
        $s1 = $this->createSession('dr_s1');
        $s2 = $this->createSession('dr_s2');
        $before = time();

        SessionManager::subscribeDrhToSessions($drh->getId(), [$s1->getId(), $s2->getId()]);

        $rows = $this->conn->fetchAllAssociative('SELECT session_id, relation_type, duration, registered_at FROM session_rel_user WHERE user_id = ? ORDER BY session_id', [$drh->getId()]);
        $this->assertCount(2, $rows);
        $this->assertSame([$s1->getId(), $s2->getId()], array_map(static fn ($r) => (int) $r['session_id'], $rows));
        foreach ($rows as $row) {
            $this->assertSame(Session::DRH, (int) $row['relation_type']);
            $this->assertSame(0, (int) $row['duration']);
            $registered = strtotime($row['registered_at'].' UTC');
            $this->assertGreaterThanOrEqual($before - 2, $registered);
            $this->assertLessThanOrEqual(time() + 2, $registered);
        }
    }

    public function testAnExistingRelationIsKeptAsItWas(): void
    {
        $drh = $this->createUser('dr_b');
        $s1 = $this->createSession('dr_s3');
        $this->conn->insert('session_rel_user', ['session_id' => $s1->getId(), 'user_id' => $drh->getId(), 'relation_type' => Session::DRH, 'duration' => 5, 'registered_at' => '2001-02-03 04:05:06']);

        SessionManager::subscribeDrhToSessions($drh->getId(), [$s1->getId()]);

        $rows = $this->conn->fetchAllAssociative('SELECT duration, registered_at FROM session_rel_user WHERE user_id = ? AND session_id = ?', [$drh->getId(), $s1->getId()]);
        $this->assertSame([['duration' => 5, 'registered_at' => '2001-02-03 04:05:06']], array_map(static fn ($r) => ['duration' => (int) $r['duration'], 'registered_at' => $r['registered_at']], $rows));
    }

    public function testAnotherRelationTypeOfTheSameUserAndSessionDoesNotPreventTheDrhOne(): void
    {
        $drh = $this->createUser('dr_c');
        $s1 = $this->createSession('dr_s4');
        $this->conn->insert('session_rel_user', ['session_id' => $s1->getId(), 'user_id' => $drh->getId(), 'relation_type' => Session::GENERAL_COACH, 'duration' => 0, 'registered_at' => '2001-02-03 04:05:06']);

        SessionManager::subscribeDrhToSessions($drh->getId(), [$s1->getId(), $s1->getId()]);

        $this->assertSame(2, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE user_id = ? AND session_id = ?', [$drh->getId(), $s1->getId()]));
        $this->assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE user_id = ? AND relation_type = ?', [$drh->getId(), Session::DRH]), 'a repeated session is subscribed once');
    }

    public function testNoSessionMeansNoRow(): void
    {
        $drh = $this->createUser('dr_d');

        SessionManager::subscribeDrhToSessions($drh->getId(), []);

        $this->assertSame(0, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE user_id = ?', [$drh->getId()]));
    }
}
