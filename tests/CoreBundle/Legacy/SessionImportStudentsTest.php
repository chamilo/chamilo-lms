<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use SessionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * SessionManager::ensureStudentsInSessionCourse(): the idempotent post-step of the session CSV import. Written to pass
 * on the INSERT IGNORE / UPDATE with alias implementation.
 */
final class SessionImportStudentsTest extends KernelTestCase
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

    private function courseRow(int $sessionId, int $courseId): array|false
    {
        return $this->conn->fetchAssociative('SELECT position, nbr_users FROM session_rel_course WHERE session_id = ? AND c_id = ?', [$sessionId, $courseId]);
    }

    private function students(int $sessionId, int $courseId): array
    {
        $rows = $this->conn->fetchFirstColumn('SELECT user_id FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND status = ?', [$sessionId, $courseId, STUDENT]);
        $rows = array_map('intval', $rows);
        sort($rows);

        return $rows;
    }

    public function testCourseIsLinkedStudentsSubscribedAndTheCountRefreshed(): void
    {
        $session = $this->createSession('si_basic');
        $a = $this->createUser('si_a');
        $b = $this->createUser('si_b');

        SessionManager::ensureStudentsInSessionCourse($session->getId(), 1, [$a->getId(), $b->getId()]);

        $this->assertSame(['position' => 0, 'nbr_users' => 2], array_map('intval', $this->courseRow($session->getId(), 1)));
        $this->assertSame([$a->getId(), $b->getId()], array_values(array_unique($this->students($session->getId(), 1))));
        $row = $this->conn->fetchAssociative('SELECT visibility, legal_agreement, progress FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ?', [$session->getId(), $a->getId()]);
        $this->assertSame(['visibility' => 1, 'legal_agreement' => 0, 'progress' => 0], array_map('intval', $row));
    }

    public function testRunningItTwiceChangesNothing(): void
    {
        $session = $this->createSession('si_twice');
        $a = $this->createUser('si_twice_a');

        SessionManager::ensureStudentsInSessionCourse($session->getId(), 1, [$a->getId()]);
        SessionManager::ensureStudentsInSessionCourse($session->getId(), 1, [$a->getId()]);

        $this->assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM session_rel_course WHERE session_id = ? AND c_id = 1', [$session->getId()]));
        $this->assertSame([$a->getId()], $this->students($session->getId(), 1));
        $this->assertSame(1, (int) $this->courseRow($session->getId(), 1)['nbr_users']);
    }

    public function testAnExistingCourseLinkKeepsItsPositionAndAnExistingSubscriptionKeepsItsData(): void
    {
        $session = $this->createSession('si_keep');
        $a = $this->createUser('si_keep_a');
        $this->conn->insert('session_rel_course', ['session_id' => $session->getId(), 'c_id' => 1, 'position' => 7, 'nbr_users' => 99]);
        $this->conn->insert('session_rel_course_rel_user', [
            'session_id' => $session->getId(), 'c_id' => 1, 'user_id' => $a->getId(), 'status' => STUDENT,
            'visibility' => 0, 'legal_agreement' => 1, 'progress' => 42,
        ]);

        SessionManager::ensureStudentsInSessionCourse($session->getId(), 1, [$a->getId()]);

        $this->assertSame(['position' => 7, 'nbr_users' => 1], array_map('intval', $this->courseRow($session->getId(), 1)), 'position kept, count recomputed');
        $row = $this->conn->fetchAssociative('SELECT visibility, legal_agreement, progress FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ?', [$session->getId(), $a->getId()]);
        $this->assertSame(['visibility' => 0, 'legal_agreement' => 1, 'progress' => 42], array_map('intval', $row));
    }

    public function testTheCountOnlyCountsStudentsOfThatSessionAndCourse(): void
    {
        $session = $this->createSession('si_count');
        $other = $this->createSession('si_count_other');
        $a = $this->createUser('si_count_a');
        $coach = $this->createUser('si_count_coach');
        $stranger = $this->createUser('si_count_stranger');
        $this->conn->insert('session_rel_course_rel_user', ['session_id' => $session->getId(), 'c_id' => 1, 'user_id' => $coach->getId(), 'status' => 2, 'visibility' => 1, 'legal_agreement' => 0, 'progress' => 0]);
        $this->conn->insert('session_rel_course_rel_user', ['session_id' => $other->getId(), 'c_id' => 1, 'user_id' => $stranger->getId(), 'status' => STUDENT, 'visibility' => 1, 'legal_agreement' => 0, 'progress' => 0]);
        $this->conn->insert('session_rel_course', ['session_id' => $other->getId(), 'c_id' => 1, 'position' => 0, 'nbr_users' => 0]);

        SessionManager::ensureStudentsInSessionCourse($session->getId(), 1, [$a->getId()]);

        $this->assertSame(1, (int) $this->courseRow($session->getId(), 1)['nbr_users'], 'the coach and the other session are not students of this one');
        $this->assertSame(0, (int) $this->courseRow($other->getId(), 1)['nbr_users'], 'the other session is not refreshed');
    }

    public function testAUserAlreadyCoachOfTheCourseIsSubscribedAsAStudentToo(): void
    {
        $session = $this->createSession('si_both');
        $a = $this->createUser('si_both_a');
        $this->conn->insert('session_rel_course_rel_user', ['session_id' => $session->getId(), 'c_id' => 1, 'user_id' => $a->getId(), 'status' => 2, 'visibility' => 1, 'legal_agreement' => 0, 'progress' => 0]);

        SessionManager::ensureStudentsInSessionCourse($session->getId(), 1, [$a->getId()]);

        $this->assertSame([$a->getId()], $this->students($session->getId(), 1), 'the unique key includes the status');
        $this->assertSame(2, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ?', [$session->getId(), $a->getId()]));
    }

    public function testAnEmptyUserListStillLinksTheCourseWithAZeroCount(): void
    {
        $session = $this->createSession('si_empty');

        SessionManager::ensureStudentsInSessionCourse($session->getId(), 2, []);

        $this->assertSame(['position' => 0, 'nbr_users' => 0], array_map('intval', $this->courseRow($session->getId(), 2)));
    }
}
