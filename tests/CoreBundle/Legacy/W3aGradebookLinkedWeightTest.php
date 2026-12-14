<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use GradebookUtils;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * GradebookUtils::setAttendanceWeight() and setForumThreadWeight(): the weight copied into the linked resource when
 * a gradebook link is edited (gradebook_edit_link.php).
 */
final class W3aGradebookLinkedWeightTest extends KernelTestCase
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
        $request = Request::create('/main/gradebook/gradebook_edit_link.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function attendance(float $weight): int
    {
        $this->conn->executeStatement(
            'INSERT INTO c_attendance (title, active, attendance_qualify_max, attendance_weight, locked, require_unique) VALUES (?, 1, 0, ?, 0, 0)',
            ['w3a att', $weight]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function thread(float $weight): int
    {
        $this->conn->executeStatement(
            "INSERT INTO c_forum_thread (title, thread_date, thread_sticky, locked, thread_qualify_max, thread_weight, thread_peer_qualify) VALUES (?, '2020-01-01 00:00:00', 0, 0, 0, ?, 0)",
            ['w3a thread', $weight]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function weight(string $table, string $column, int $iid): float
    {
        return (float) $this->conn->fetchOne("SELECT $column FROM $table WHERE iid = ?", [$iid]);
    }

    public function testTheAttendanceWeightIsSetOnlyOnTheGivenAttendance(): void
    {
        $a = $this->attendance(1.0);
        $b = $this->attendance(4.0);

        GradebookUtils::setAttendanceWeight($a, 2.5);

        $this->assertSame(2.5, $this->weight('c_attendance', 'attendance_weight', $a));
        $this->assertSame(4.0, $this->weight('c_attendance', 'attendance_weight', $b));
    }

    public function testTheForumThreadWeightIsSetOnlyOnTheGivenThread(): void
    {
        $a = $this->thread(1.0);
        $b = $this->thread(4.0);

        GradebookUtils::setForumThreadWeight($a, 7.25);

        $this->assertSame(7.25, $this->weight('c_forum_thread', 'thread_weight', $a));
        $this->assertSame(4.0, $this->weight('c_forum_thread', 'thread_weight', $b));
    }

    public function testAWeightOfZeroAndAnUnknownIdAreHandled(): void
    {
        $a = $this->attendance(3.0);
        $t = $this->thread(3.0);

        GradebookUtils::setAttendanceWeight($a, 0.0);
        GradebookUtils::setForumThreadWeight($t, 0.0);
        GradebookUtils::setAttendanceWeight($a + 99999, 9.0);
        GradebookUtils::setForumThreadWeight($t + 99999, 9.0);

        $this->assertSame(0.0, $this->weight('c_attendance', 'attendance_weight', $a));
        $this->assertSame(0.0, $this->weight('c_forum_thread', 'thread_weight', $t));
    }
}
