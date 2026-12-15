<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\UuidV4;
use TrackingCourseLog;

/**
 * Pins the corner cases of TrackingCourseLog::getCourseConnectedUsersSince(): the per-session time cap, the sessions
 * that do not count as time, the empty user filter and the limit clamp. Fixtures use the "ccu" prefix.
 */
final class TrackingCourseLogConnectedUsersCharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private const COURSE = 1;

    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new Session(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/tracking/course_activity_statistics.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Database::setManager($container->get('doctrine')->getManager());
        ChamiloSession::write('_real_cid', self::COURSE);
        ChamiloSession::write('sid', 0);
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_real_cid');
        ChamiloSession::erase('sid');
        parent::tearDown();
    }

    private function user(): int
    {
        $name = 'ccu_'.(++$this->seq).'_'.substr(md5((string) microtime(true)), 0, 6);
        $this->conn->executeStatement(
            "INSERT INTO user (username, username_canonical, locale, password, timezone, email, email_canonical,
                locked, expired, credentials_expired, salt, roles, status, active, uuid, created_at, updated_at,
                firstname, lastname)
             VALUES (?, ?, 'en_US', 'x', 'UTC', ?, ?, 0, 0, 0, 'x', '[]', 5, 1, ?,
                '2001-01-01 00:00:00', '2001-01-01 00:00:00', ?, 'ccu')",
            [$name, $name, $name.'@example.com', $name.'@example.com', UuidV4::v4()->toBinary(), $name]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function access(int $userId, string $in, ?string $out): void
    {
        $this->conn->executeStatement(
            "INSERT INTO track_e_course_access (user_id, c_id, login_course_date, logout_course_date, counter, session_id, user_ip)
             VALUES (?, ?, ?, ?, 1, 0, '127.0.0.1')",
            [$userId, self::COURSE, $in, $out]
        );
    }

    private function setCapMinutes(int $minutes): void
    {
        $this->conn->executeStatement(
            "DELETE FROM settings WHERE variable = 'max_time_spent_per_session_threshold'"
        );
        $this->conn->executeStatement(
            "INSERT INTO settings (access_url, variable, subkey, type, category, selected_value, title, comment, scope, subkeytext, access_url_locked, access_url_changeable, confidential)
             VALUES (1, 'max_time_spent_per_session_threshold', NULL, 'text', 'tracking', ?, 'ccu', 'ccu', NULL, NULL, 0, 0, 0)",
            [(string) $minutes]
        );
    }

    /**
     * @return array<int, array<string, mixed>> rows indexed by user id
     */
    private function since(array $userIds, int $limit = 500): array
    {
        $rows = TrackingCourseLog::getCourseConnectedUsersSince(
            self::COURSE,
            0,
            new DateTimeImmutable('2001-03-01 00:00:00'),
            $userIds,
            $limit
        );
        $byUser = [];
        foreach ($rows as $row) {
            $byUser[(int) $row['user_id']] = $row;
        }

        return $byUser;
    }

    public function testEachSessionIsCappedAtTheConfiguredMinutes(): void
    {
        $this->setCapMinutes(1);
        $u = $this->user();
        $this->access($u, '2001-03-01 10:00:00', '2001-03-01 10:10:00');
        $this->access($u, '2001-03-02 10:00:00', '2001-03-02 10:00:30');

        $rows = $this->since([$u]);

        $this->assertSame(90, (int) $rows[$u]['total_seconds']);
    }

    public function testTheCapDefaultsToSixHoursWhenTheSettingIsMissing(): void
    {
        $this->conn->executeStatement("DELETE FROM settings WHERE variable = 'max_time_spent_per_session_threshold'");
        $u = $this->user();
        $this->access($u, '2001-03-01 10:00:00', '2001-03-01 20:00:00');

        $this->assertSame(21600, (int) $this->since([$u])[$u]['total_seconds']);
    }

    public function testSessionsWithoutALaterLogoutAddNoTimeButStillCount(): void
    {
        $this->conn->executeStatement("DELETE FROM settings WHERE variable = 'max_time_spent_per_session_threshold'");
        $u = $this->user();
        $this->access($u, '2001-03-01 10:00:00', '2001-03-01 10:00:00');
        $this->access($u, '2001-03-02 10:00:00', null);
        $this->access($u, '2001-03-03 10:00:00', '2001-03-03 09:00:00');
        $this->access($u, '2001-03-04 10:00:00', '2001-03-04 10:01:40');

        $row = $this->since([$u])[$u];

        $this->assertSame(4, (int) $row['connection_count']);
        $this->assertSame(100, (int) $row['total_seconds']);
    }

    public function testNothingBeforeTheSinceDateIsCounted(): void
    {
        $u = $this->user();
        $this->access($u, '2001-02-28 23:59:59', '2001-02-28 23:59:59');
        $this->access($u, '2001-03-01 00:00:00', '2001-03-01 00:00:10');

        $this->assertSame(1, (int) $this->since([$u])[$u]['connection_count']);
    }

    public function testAnEmptyUserListMeansNoUserFilter(): void
    {
        $a = $this->user();
        $b = $this->user();
        $this->access($a, '2001-03-01 10:00:00', '2001-03-01 10:01:00');
        $this->access($b, '2001-03-02 10:00:00', '2001-03-02 10:01:00');

        $rows = $this->since([]);

        $this->assertArrayHasKey($a, $rows);
        $this->assertArrayHasKey($b, $rows);
        $this->assertSame([$a], array_keys($this->since([$a])));
        // Non-positive ids are ignored, so the filter stays empty.
        $this->assertArrayHasKey($b, $this->since([0, -3]));
    }

    public function testTheLimitIsClampedBetweenOneAndOneThousand(): void
    {
        $a = $this->user();
        $b = $this->user();
        $this->access($a, '2001-03-01 10:00:00', '2001-03-01 10:01:00');
        $this->access($b, '2001-03-02 10:00:00', '2001-03-02 10:01:00');

        $this->assertCount(1, $this->since([$a, $b], 0));
        $this->assertCount(1, $this->since([$a, $b], -7));
        $this->assertSame([$b], array_keys($this->since([$a, $b], 1)), 'most recent connection first');
        $this->assertCount(2, $this->since([$a, $b], 5000));
    }
}
