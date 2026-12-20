<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\OraclePlatform;
use GradebookUtils;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * GradebookUtils::resetForumThreadQualification() and resetAttendanceQualification(): what is cleared in the linked
 * resource when its gradebook link is deleted (gradebook/index.php?deletelink=).
 */
final class W22GradebookQualificationResetTest extends KernelTestCase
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
        $request = Request::create('/main/gradebook/index.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function attendance(string $title): int
    {
        $this->conn->executeStatement(
            'INSERT INTO c_attendance (title, active, attendance_qualify_title, attendance_qualify_max, attendance_weight, locked, require_unique) VALUES (?, 1, ?, 7, 3.5, 0, 0)',
            ['w22 att', $title]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function thread(string $title): int
    {
        $this->conn->executeStatement(
            "INSERT INTO c_forum_thread (title, thread_date, thread_sticky, locked, thread_title_qualify, thread_qualify_max, thread_weight, thread_peer_qualify) VALUES (?, '2020-01-01 00:00:00', 0, 0, ?, 9, 4.5, 0)",
            ['w22 thread', $title]
        );

        return (int) $this->conn->lastInsertId();
    }

    /**
     * What a raw query reads from a column that was written as the empty string: NULL on Oracle, which has no empty string.
     */
    private function rawEmpty(): ?string
    {
        return $this->conn->getDatabasePlatform() instanceof OraclePlatform ? null : '';
    }

    public function testTheForumThreadQualificationIsClearedOnlyOnTheGivenThread(): void
    {
        $a = $this->thread('graded A');
        $b = $this->thread('graded B');

        GradebookUtils::resetForumThreadQualification($a);

        $rowA = $this->conn->fetchAssociative('SELECT title, thread_title_qualify, thread_qualify_max, thread_weight FROM c_forum_thread WHERE iid = ?', [$a]);
        $rowB = $this->conn->fetchAssociative('SELECT thread_title_qualify, thread_qualify_max, thread_weight FROM c_forum_thread WHERE iid = ?', [$b]);
        $this->assertSame($this->rawEmpty(), $rowA['thread_title_qualify']);
        $this->assertEquals(0, $rowA['thread_qualify_max']);
        $this->assertEquals(0, $rowA['thread_weight']);
        $this->assertSame('w22 thread', $rowA['title'], 'the title of the thread itself is kept');
        $this->assertSame('graded B', $rowB['thread_title_qualify']);
        $this->assertEquals(9, $rowB['thread_qualify_max']);
        $this->assertEquals(4.5, $rowB['thread_weight']);
    }

    public function testTheAttendanceQualificationIsClearedOnlyOnTheGivenAttendanceAndKeepsItsMaximum(): void
    {
        $a = $this->attendance('graded A');
        $b = $this->attendance('graded B');

        GradebookUtils::resetAttendanceQualification($a);

        $rowA = $this->conn->fetchAssociative('SELECT attendance_qualify_title, attendance_qualify_max, attendance_weight FROM c_attendance WHERE iid = ?', [$a]);
        $rowB = $this->conn->fetchAssociative('SELECT attendance_qualify_title, attendance_qualify_max, attendance_weight FROM c_attendance WHERE iid = ?', [$b]);
        $this->assertSame($this->rawEmpty(), $rowA['attendance_qualify_title']);
        $this->assertEquals(0, $rowA['attendance_weight']);
        $this->assertEquals(7, $rowA['attendance_qualify_max'], 'the maximum of the attendance is not touched');
        $this->assertSame('graded B', $rowB['attendance_qualify_title']);
        $this->assertEquals(3.5, $rowB['attendance_weight']);
    }

    public function testAnUnknownIdChangesNothing(): void
    {
        $t = $this->thread('keep');
        $a = $this->attendance('keep');

        GradebookUtils::resetForumThreadQualification($t + 99999);
        GradebookUtils::resetAttendanceQualification($a + 99999);

        $this->assertSame('keep', $this->conn->fetchOne('SELECT thread_title_qualify FROM c_forum_thread WHERE iid = ?', [$t]));
        $this->assertSame('keep', $this->conn->fetchOne('SELECT attendance_qualify_title FROM c_attendance WHERE iid = ?', [$a]));
    }
}
