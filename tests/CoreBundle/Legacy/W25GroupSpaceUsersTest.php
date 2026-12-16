<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use GroupManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * GroupManager::countGroupUsers() and getGroupUserRows(): the member count and the member table of
 * group/group_space.php. Members are the rows of c_group_rel_user of one group AND one course; users are never
 * filtered by their status (a soft-deleted member stays listed). The e-mail column is shown unless a student
 * browses a platform that hides addresses.
 */
final class W25GroupSpaceUsersTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $courseId;
    private int $otherCourseId;
    private int $groupId;
    private int $otherGroupId;

    /**
     * @var array<string, int>
     */
    private array $u = [];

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

        $this->courseId = (int) $this->createCourse('w25gs-course')->getId();
        $this->otherCourseId = (int) $this->createCourse('w25gs-other')->getId();
        $conn = $this->getEntityManager()->getConnection();
        $this->groupId = $this->group($conn, 'w25 g1');
        $this->otherGroupId = $this->group($conn, 'w25 g2');

        // name: [first, last, active]
        $defs = [
            'a' => ['Alice', 'Zed', 1],
            'b' => ['Bob', 'Yan', 0],
            'c' => ['Carl', 'Xu', 1],
            'd' => ['Dora', 'Wu', -2],   // soft-deleted member: still listed
            'out' => ['Eve', 'Vo', 1],     // not in the group
            'other' => ['Finn', 'Ut', 1],  // member of the other group only
        ];
        foreach ($defs as $key => [$first, $last, $active]) {
            $id = (int) $this->createUser('w25gs-'.$key)->getId();
            $conn->update('user', ['firstname' => $first, 'lastname' => $last, 'active' => $active, 'email' => $key.'@w25.test'], ['id' => $id]);
            $this->u[$key] = $id;
        }
        foreach (['a', 'b', 'c', 'd'] as $k) {
            $this->member($conn, $this->u[$k], $this->groupId, $this->courseId);
        }
        // Duplicate subscription row of 'a' (same group and course).
        $this->member($conn, $this->u['a'], $this->groupId, $this->courseId);
        // 'c' also has a row of the same group under another course id: not a member there.
        $this->member($conn, $this->u['out'], $this->groupId, $this->otherCourseId);
        $this->member($conn, $this->u['other'], $this->otherGroupId, $this->courseId);
    }

    private function group($conn, string $title): int
    {
        $conn->insert('c_group_info', ['title' => $title, 'status' => 1, 'max_student' => 0, 'doc_state' => 0, 'calendar_state' => 0, 'work_state' => 0, 'announcements_state' => 0, 'forum_state' => 0, 'wiki_state' => 0, 'chat_state' => 0, 'self_registration_allowed' => 0, 'self_unregistration_allowed' => 0]);

        return (int) $conn->lastInsertId();
    }

    private function member($conn, int $user, int $group, int $course): void
    {
        $conn->insert('c_group_rel_user', ['user_id' => $user, 'group_id' => $group, 'c_id' => $course, 'status' => 0, 'role' => '']);
    }

    private function rows(int $column = 0, string $dir = 'asc', bool $email = true, bool $edit = true, bool $western = true, int $from = 0, int $n = 100): array
    {
        return GroupManager::getGroupUserRows($this->courseId, $this->groupId, $from, $n, $column, $dir, $email, $edit, $western);
    }

    private function ids(array $rows): array
    {
        return array_map(static fn (array $r): int => (int) $r[0], $rows);
    }

    public function testCountIsTheNumberOfSubscriptionRowsOfThisGroupAndCourse(): void
    {
        // 4 members, one of them twice: the count is of rows.
        self::assertSame(5, GroupManager::countGroupUsers($this->courseId, $this->groupId));
        self::assertSame(1, GroupManager::countGroupUsers($this->courseId, $this->otherGroupId));
        self::assertSame(1, GroupManager::countGroupUsers($this->otherCourseId, $this->groupId));
        self::assertSame(0, GroupManager::countGroupUsers($this->otherCourseId, $this->otherGroupId));
    }

    public function testEmailSettingListsEveryRowWithoutDistinctAndExposesFiveColumns(): void
    {
        $rows = $this->rows(2, 'asc', true, false);
        // Duplicate row of Alice stays (no DISTINCT in this branch); soft-deleted Dora is listed; foreign users are not.
        self::assertSame([$this->u['d'], $this->u['c'], $this->u['b'], $this->u['a'], $this->u['a']], $this->ids($rows));
        self::assertCount(5, $rows[0]);
        self::assertSame('Dora', $rows[0][1]);
        self::assertSame('Wu', $rows[0][2]);
        self::assertSame('d@w25.test', $rows[0][3]);
        self::assertSame(-2, (int) $rows[0][4]);
        self::assertSame(0, (int) $rows[2][4]);
    }

    public function testTeacherBranchIsDistinctWithEmailAndStudentBranchHasNoEmail(): void
    {
        $teacher = $this->rows(1, 'asc', false, true);
        self::assertSame([$this->u['a'], $this->u['b'], $this->u['c'], $this->u['d']], $this->ids($teacher));
        self::assertCount(5, $teacher[0]);
        self::assertSame('a@w25.test', $teacher[0][3]);

        $student = $this->rows(1, 'asc', false, false);
        self::assertSame([$this->u['a'], $this->u['b'], $this->u['c'], $this->u['d']], $this->ids($student));
        self::assertCount(4, $student[0]);
        self::assertSame(['Alice', 'Zed'], [$student[0][1], $student[0][2]]);
        self::assertSame(1, (int) $student[0][3]);
        self::assertSame(0, (int) $student[1][3]);
    }

    public function testNameOrderSwapsTheNameColumns(): void
    {
        $western = $this->rows(1, 'asc', true, true, true);
        $eastern = $this->rows(1, 'asc', false, true, false);
        self::assertSame(['Alice', 'Zed'], [$western[0][1], $western[0][2]]);
        // Eastern: col1 is the last name, so the order is by last name.
        self::assertSame([$this->u['d'], $this->u['c'], $this->u['b'], $this->u['a']], $this->ids($eastern));
        self::assertSame(['Wu', 'Dora'], [$eastern[0][1], $eastern[0][2]]);
        $student = $this->rows(1, 'asc', false, false, false);
        self::assertSame(['Wu', 'Dora'], [$student[0][1], $student[0][2]]);
    }

    public function testDirectionAndColumnOrderTheRowsAndLimitOffsetSlice(): void
    {
        self::assertSame([$this->u['d'], $this->u['c'], $this->u['b'], $this->u['a']], $this->ids($this->rows(1, 'desc', false, true)));
        self::assertSame([$this->u['a'], $this->u['b'], $this->u['c'], $this->u['d']], $this->ids($this->rows(2, 'desc', false, true)));
        self::assertSame([$this->u['a'], $this->u['b'], $this->u['c'], $this->u['d']], $this->ids($this->rows(0, 'asc', false, true)));
        self::assertSame([$this->u['d'], $this->u['c'], $this->u['b'], $this->u['a']], $this->ids($this->rows(0, 'desc', false, true)));
        // Order by e-mail (col3), by active (col4: -2, 0, 1, 1).
        self::assertSame([$this->u['d']], \array_slice($this->ids($this->rows(4, 'asc', false, true)), 0, 1));
        self::assertSame($this->u['b'], $this->ids($this->rows(4, 'asc', false, true))[1]);
        self::assertSame([$this->u['d'], $this->u['c']], \array_slice($this->ids($this->rows(3, 'desc', false, true)), 0, 2));
        self::assertSame([$this->u['b'], $this->u['c']], $this->ids($this->rows(1, 'asc', false, true, true, 1, 2)));
        self::assertSame([$this->u['d']], $this->ids($this->rows(1, 'asc', false, true, true, 3, 5)));
        self::assertSame([], $this->rows(1, 'asc', false, true, true, 0, 0));
    }

    public function testStudentBranchOrdersByActiveFlagAtColumnThree(): void
    {
        $ids = $this->ids($this->rows(3, 'asc', false, false));
        self::assertSame($this->u['d'], $ids[0]);
        self::assertSame($this->u['b'], $ids[1]);
    }

    public function testOtherGroupAndCourseGiveTheirOwnMembers(): void
    {
        $other = GroupManager::getGroupUserRows($this->courseId, $this->otherGroupId, 0, 10, 0, 'asc', true, true, true);
        self::assertSame([$this->u['other']], $this->ids($other));
        $foreignCourse = GroupManager::getGroupUserRows($this->otherCourseId, $this->groupId, 0, 10, 0, 'asc', true, true, true);
        self::assertSame([$this->u['out']], $this->ids($foreignCourse));
        self::assertSame([], GroupManager::getGroupUserRows($this->otherCourseId, $this->otherGroupId, 0, 10, 0, 'asc', true, true, true));
    }
}
