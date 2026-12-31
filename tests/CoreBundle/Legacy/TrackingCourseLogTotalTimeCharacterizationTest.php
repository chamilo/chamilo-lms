<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SortableTable;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\UuidV4;
use TrackingCourseLog;

/**
 * Pins the user list of the "total time" report (public/main/tracking/total_time.php, a SortableTable callback):
 * which users are listed (id list, invitees, access URL scope), the ordering by each column in both directions and
 * the paging. Fixtures use the "ttr" prefix.
 */
final class TrackingCourseLogTotalTimeCharacterizationTest extends KernelTestCase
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
        $request = Request::create('/main/tracking/total_time.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Database::setManager($container->get('doctrine')->getManager());
        ChamiloSession::write('_real_cid', self::COURSE);
        ChamiloSession::write('sid', 0);
        $_GET = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        unset($GLOBALS['user_ids'], $GLOBALS['course_code'], $GLOBALS['export_csv'], $GLOBALS['session_id']);
        ChamiloSession::erase('_real_cid');
        ChamiloSession::erase('sid');
        parent::tearDown();
    }

    /**
     * Four users whose five sortable values rank differently in each column.
     *
     * @return array<string, int> ids by key a..d
     */
    private function fourUsers(): array
    {
        // code order: b < d < a < c ; lastname: c < a < d < b ; firstname: d < c < b < a ; username: a < b < c < d
        $ids = [
            'a' => $this->user('ttr_a', 'C3', 'Lb', 'Fd'),
            'b' => $this->user('ttr_b', 'C1', 'Ld', 'Fc'),
            'c' => $this->user('ttr_c', 'C4', 'La', 'Fb'),
            'd' => $this->user('ttr_d', 'C2', 'Lc', 'Fa'),
        ];
        $this->reportContext(array_values($ids));

        return $ids;
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     *
     * @return string[] the usernames' prefix (ttr_x) in row order
     */
    private function usernames(array $rows): array
    {
        return array_map(static fn (array $row): string => substr((string) $row[3], 0, 5), $rows);
    }

    /**
     * total_time.php builds a SortableTable on these callbacks: the count one did not exist any more and the data
     * one received the parameters of the table as its "include invited users" flag.
     */
    public function testTheSortableTableOfThePageCountsAndListsTheUsers(): void
    {
        $ids = $this->fourUsers();
        $invitee = $this->user('ttr_inv', 'C9', 'Lz', 'Fz', INVITEE);
        $GLOBALS['user_ids'] = array_merge(array_values($ids), [$invitee]);

        $table = new SortableTable(
            'users_tracking',
            ['TrackingCourseLog', 'getNumberOfTotalTimeReportUsers'],
            ['TrackingCourseLog', 'getTotalTimeReportForTable'],
            2
        );
        $table->setDataFunctionParams(['cid' => 1, 'sid' => 0]);

        $this->assertSame(4, $table->get_total_number_of_items(), 'the invitee is not listed, so it is not counted');
        $this->assertSame(['ttr_d', 'ttr_c', 'ttr_b', 'ttr_a'], $this->usernames($table->get_table_data()), 'sorted by the first name');

        $GLOBALS['user_ids'] = [];
        $empty = new SortableTable('users_tracking', ['TrackingCourseLog', 'getNumberOfTotalTimeReportUsers'], ['TrackingCourseLog', 'getTotalTimeReportForTable'], 2);
        $this->assertSame(0, $empty->get_total_number_of_items());
        $this->assertSame([], $empty->get_table_data());
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('orderProvider')]
    public function testRowsAreSortedByTheRequestedColumnAndDirection(int $column, string $direction, array $expected): void
    {
        $this->fourUsers();

        $rows = TrackingCourseLog::getTotalTimeReport(0, 10, $column, $direction);

        $this->assertSame($expected, $this->usernames($rows));
    }

    /**
     * @return iterable<string, array{int, string, string[]}>
     */
    public static function orderProvider(): iterable
    {
        yield 'code asc' => [0, 'ASC', ['ttr_b', 'ttr_d', 'ttr_a', 'ttr_c']];

        yield 'code desc' => [0, 'DESC', ['ttr_c', 'ttr_a', 'ttr_d', 'ttr_b']];

        yield 'lastname asc' => [1, 'ASC', ['ttr_c', 'ttr_a', 'ttr_d', 'ttr_b']];

        yield 'lastname desc' => [1, 'DESC', ['ttr_b', 'ttr_d', 'ttr_a', 'ttr_c']];

        yield 'firstname asc' => [2, 'ASC', ['ttr_d', 'ttr_c', 'ttr_b', 'ttr_a']];

        yield 'firstname desc' => [2, 'DESC', ['ttr_a', 'ttr_b', 'ttr_c', 'ttr_d']];

        yield 'username asc' => [3, 'ASC', ['ttr_a', 'ttr_b', 'ttr_c', 'ttr_d']];

        yield 'username desc' => [3, 'DESC', ['ttr_d', 'ttr_c', 'ttr_b', 'ttr_a']];
    }

    public function testAnUnknownDirectionSortsAscending(): void
    {
        $this->fourUsers();

        $this->assertSame(
            ['ttr_b', 'ttr_d', 'ttr_a', 'ttr_c'],
            $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'desc; DROP TABLE user'))
        );
    }

    public function testThePageIsTakenFromTheOffsetWithTheRequestedSize(): void
    {
        $this->fourUsers();

        $this->assertSame(['ttr_b', 'ttr_d'], $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 2, 0, 'ASC')));
        $this->assertSame(['ttr_a', 'ttr_c'], $this->usernames(TrackingCourseLog::getTotalTimeReport(2, 2, 0, 'ASC')));
        $this->assertSame(['ttr_d'], $this->usernames(TrackingCourseLog::getTotalTimeReport(1, 1, 0, 'ASC')));
        $this->assertSame([], TrackingCourseLog::getTotalTimeReport(4, 2, 0, 'ASC'));
        $this->assertSame([], TrackingCourseLog::getTotalTimeReport(0, 0, 0, 'ASC'));
    }

    public function testStringArgumentsFromTheSortableTableAreAccepted(): void
    {
        $this->fourUsers();

        $this->assertSame(
            ['ttr_a', 'ttr_c'],
            $this->usernames(TrackingCourseLog::getTotalTimeReport('2', '2', '0', 'ASC'))
        );
    }

    public function testOnlyTheRequestedIdsAreListedAndInviteesAreExcludedUnlessRequested(): void
    {
        $a = $this->user('ttr_a', 'C1', 'L', 'F');
        $inv = $this->user('ttr_b', 'C2', 'L', 'F', INVITEE);
        $this->user('ttr_c', 'C3', 'L', 'F');
        $this->reportContext([$a, $inv]);

        $this->assertSame(['ttr_a'], $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'ASC')));
        $this->assertSame(
            ['ttr_a', 'ttr_b'],
            $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'ASC', true))
        );
    }

    public function testASingleIdIsAcceptedAndAnInviteeSingleIdIsExcluded(): void
    {
        $a = $this->user('ttr_a', 'C1', 'L', 'F');
        $inv = $this->user('ttr_b', 'C2', 'L', 'F', INVITEE);

        $this->reportContext($a);
        $this->assertSame(['ttr_a'], $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'ASC')));

        $this->reportContext($inv);
        $this->assertSame([], TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'ASC'));
        $this->assertSame(['ttr_b'], $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'ASC', true)));
    }

    public function testAMultiUrlPlatformListsOnlyTheUsersOfTheCurrentUrl(): void
    {
        $in = $this->user('ttr_a', 'C1', 'L', 'F');
        $out = $this->user('ttr_b', 'C2', 'L', 'F');
        $this->conn->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (1, ?)', [$in]);
        $this->reportContext([$in, $out]);

        $this->assertSame(
            ['ttr_a', 'ttr_b'],
            $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'ASC')),
            'single URL platform: no scoping'
        );

        $this->secondUrl();
        $this->assertSame(['ttr_a'], $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'ASC')));
    }

    public function testTheRowsKeepTheNineColumnsOfTheSortableTable(): void
    {
        $a = $this->user('ttr_a', 'C1', 'Lname', 'Fname');
        $this->reportContext([$a]);

        $row = TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'ASC')[0];

        $this->assertCount(9, $row);
        $this->assertSame('C1', $row[0]);
        $names = \array_slice($row, 1, 2);
        sort($names);
        $this->assertSame(['Fname', 'Lname'], $names);
        $this->assertStringStartsWith('ttr_a', (string) $row[3]);
        $this->assertStringContainsString('/reporting/learners/'.$a.'/', (string) $row[8]);
    }

    public function testAnUnknownColumnFallsBackToTheOfficialCodeInsteadOfFailing(): void
    {
        $this->fourUsers();

        // Before the allowlist, col4 and col-1 raised an SQL error (unknown column).
        $this->assertSame(['ttr_b', 'ttr_d', 'ttr_a', 'ttr_c'], $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 4, 'ASC')));
        $this->assertSame(['ttr_b', 'ttr_d', 'ttr_a', 'ttr_c'], $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, -1, 'ASC')));
        $this->assertSame(['ttr_b', 'ttr_d', 'ttr_a', 'ttr_c'], $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 5, 'ASC')));
        $this->assertSame(['ttr_b', 'ttr_d', 'ttr_a', 'ttr_c'], $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 99, 'ASC')));
    }

    public function testAnEmptyIdListReturnsNoRows(): void
    {
        $this->fourUsers();
        $this->reportContext([]);

        // Before, IN () was an SQL error.
        $this->assertSame([], TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'ASC'));
    }

    public function testNegativeOffsetAndCountAreClampedAndTheCountIsCapped(): void
    {
        $this->fourUsers();

        // Before, a negative offset or count was an SQL error.
        $this->assertSame(['ttr_b', 'ttr_d'], $this->usernames(TrackingCourseLog::getTotalTimeReport(-5, 2, 0, 'ASC')));
        $this->assertSame([], TrackingCourseLog::getTotalTimeReport(0, -3, 0, 'ASC'));
        $this->assertCount(4, TrackingCourseLog::getTotalTimeReport(0, 1000000, 0, 'ASC'));
    }

    public function testUsersWithTheSameSortValueAreListedByIncreasingId(): void
    {
        $first = $this->user('ttr_a', 'SAME', 'L', 'F');
        $second = $this->user('ttr_b', 'SAME', 'L', 'F');
        $this->reportContext([$second, $first]);

        $this->assertSame(['ttr_a', 'ttr_b'], $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'ASC')));
        $this->assertSame(['ttr_a', 'ttr_b'], $this->usernames(TrackingCourseLog::getTotalTimeReport(0, 10, 0, 'DESC')));
    }

    private function secondUrl(): void
    {
        $this->conn->executeStatement(
            "INSERT INTO access_url (lft, lvl, rgt, url, description, active, created_by, is_login_only)
             VALUES (1, 0, 2, 'http://ttr.example.test/', 'ttr', 1, 1, 0)"
        );
    }

    /**
     * @param int|int[] $userIds
     */
    private function reportContext($userIds): void
    {
        $GLOBALS['user_ids'] = $userIds;
        $GLOBALS['course_code'] = (string) $this->conn->fetchOne('SELECT code FROM course WHERE id = ?', [self::COURSE]);
        $GLOBALS['export_csv'] = false;
        $GLOBALS['session_id'] = 0;
    }

    private function user(string $name, string $code, string $lastname, string $firstname, int $status = 5): int
    {
        $username = $name.'_'.(++$this->seq).'_'.substr(md5((string) microtime(true)), 0, 6);
        $this->conn->executeStatement(
            "INSERT INTO user (username, username_canonical, locale, password, timezone, email, email_canonical,
                locked, expired, credentials_expired, salt, roles, status, active, uuid, created_at, updated_at,
                firstname, lastname, official_code)
             VALUES (?, ?, 'en_US', 'x', 'UTC', ?, ?, 0, 0, 0, 'x', '[]', ?, 1, ?,
                '2001-01-01 00:00:00', '2001-01-01 00:00:00', ?, ?, ?)",
            [$username, $username, $username.'@example.com', $username.'@example.com', $status, UuidV4::v4()->toBinary(), $firstname, $lastname, $code]
        );

        return (int) $this->conn->lastInsertId();
    }
}
