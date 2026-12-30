<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The queries of main/cron/import_csv.php (a CLI script that runs on include, so its class is loaded
 * from the source, without the bootstrap). Why they matter: the import resets and rewrites users, so a
 * wrong WHERE would delete administrators or rewrite their emails; the backups of what a person had
 * (course category, group memberships) are read back by the column names of the 1.11 tables.
 */
final class ImportCsvQueriesTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private object $import;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        Container::setSession(new Session(new MockArraySessionStorage()));

        $this->import = $this->loadImport();
    }

    public function testEmailsBecomeDummyExceptForAdministrators(): void
    {
        $plain = $this->person('plain');
        $admin = $this->person('adm', 'ROLE_ADMIN');
        $global = $this->person('glob', 'ROLE_GLOBAL_ADMIN');
        foreach ([$plain, $admin, $global] as $user) {
            $this->conn()->executeStatement('UPDATE user SET email = ? WHERE id = ?', ['real'.$user->getId().'@corp.test', $user->getId()]);
        }
        $before = [$this->email($admin), $this->email($global)];

        $this->import->setUpdateEmailToDummy(false);
        $this->import->updateUsersEmails();
        $this->assertSame('real'.$plain->getId().'@corp.test', $this->email($plain));

        $this->import->setUpdateEmailToDummy(true);
        $this->import->updateUsersEmails();

        $this->assertSame($plain->getUsername().'@example.com', $this->email($plain));
        $this->assertSame($before, [$this->email($admin), $this->email($global)]);
    }

    public function testResetDeletesUsersExceptAdministratorsAndAnonymous(): void
    {
        $plain = $this->person('plain');
        $admin = $this->person('adm', 'ROLE_ADMIN');
        $global = $this->person('glob', 'ROLE_GLOBAL_ADMIN');
        $anonymous = $this->person('anon');
        $this->conn()->executeStatement('UPDATE user SET status = ? WHERE id = ?', [User::ANONYMOUS, $anonymous->getId()]);

        $this->call('deleteNonAdminUsers');

        $this->assertFalse($this->exists('user', (int) $plain->getId()));
        $this->assertTrue($this->exists('user', (int) $admin->getId()));
        $this->assertTrue($this->exists('user', (int) $global->getId()));
        $this->assertTrue($this->exists('user', (int) $anonymous->getId()));
    }

    public function testTeacherNameIsFirstAndLastNameOrTheUsernameWhenUnknown(): void
    {
        $user = $this->person('teach');
        $this->conn()->executeStatement('UPDATE user SET firstname = ?, lastname = ? WHERE id = ?', ['Ada', 'Lovelace', $user->getId()]);

        $this->assertSame('Ada Lovelace', $this->call('getTeacherDisplayName', $user->getUsername()));
        $this->assertSame('nobody_here', $this->call('getTeacherDisplayName', 'nobody_here'));
    }

    public function testBackupsKeepTheColumnNamesTheImportReadsBack(): void
    {
        $user = $this->person('stud');
        $other = $this->person('other');
        $course = $this->createCourse('Import backup');
        $otherCourse = $this->createCourse('Import backup other');
        $group = $this->createGroup('G1', $course);
        $userId = (int) $user->getId();
        $courseId = (int) $course->getId();
        $groupId = (int) $group->getIid();

        $this->conn()->executeStatement(
            'INSERT INTO course_rel_user (user_id, c_id, relation_type, status, visibility, is_tutor, sort, user_course_cat, progress)
             VALUES (?, ?, 0, 1, 1, 1, 3, 7, 0), (?, ?, 0, 5, 1, 0, 0, NULL, 0)',
            [$userId, $courseId, $other->getId(), $courseId]
        );
        $this->conn()->executeStatement(
            "INSERT INTO c_group_rel_user (c_id, user_id, group_id, status, role, ready_autogroup) VALUES (?, ?, ?, 0, 'r', 0), (?, ?, ?, 0, 'r', 0)",
            [$courseId, $userId, $groupId, $courseId, $other->getId(), $groupId]
        );
        $this->conn()->executeStatement(
            'INSERT INTO c_group_rel_tutor (c_id, user_id, group_id) VALUES (?, ?, ?), (?, ?, ?)',
            [$courseId, $userId, $groupId, $courseId, $other->getId(), $groupId]
        );

        $row = $this->call('getCourseRelUserRow', $userId, $courseId);
        $this->assertSame(7, (int) $row['user_course_cat']);
        $this->assertSame($userId, (int) $row['user_id']);
        $this->assertSame($courseId, (int) $row['c_id']);
        $this->assertSame(1, (int) $row['status']);
        $this->assertSame([], $this->call('getCourseRelUserRow', $userId, (int) $otherCourse->getId()));

        $members = $this->call('getGroupRelUserRows', $userId, $courseId);
        $this->assertCount(1, $members);
        $this->assertSame($groupId, (int) $members[0]['group_id']);
        $this->assertSame($courseId, (int) $members[0]['c_id']);
        $this->assertSame([], $this->call('getGroupRelUserRows', $userId, (int) $otherCourse->getId()));

        $tutors = $this->call('getGroupRelTutorRows', $userId, $courseId);
        $this->assertCount(1, $tutors);
        $this->assertSame($groupId, (int) $tutors[0]['group_id']);
        $this->assertSame($courseId, (int) $tutors[0]['c_id']);
    }

    public function testDeletingACalendarEventRemovesItAndItsLinksOnly(): void
    {
        $course = $this->createCourse('Import events');
        $gone = $this->event($course, 'gone');
        $kept = $this->event($course, 'kept');
        $goneId = (int) $gone->getIid();
        $keptId = (int) $kept->getIid();
        $goneNode = (int) $gone->getResourceNode()->getId();
        $keptNode = (int) $kept->getResourceNode()->getId();

        $this->call('deleteCalendarEvent', $goneId);

        $this->assertFalse($this->exists('c_calendar_event', $goneId, 'iid'));
        $this->assertSame(0, $this->linkCount($goneNode));
        $this->assertTrue($this->exists('c_calendar_event', $keptId, 'iid'));
        $this->assertSame(1, $this->linkCount($keptNode));
    }

    public function testResetDropsTheLinksOfCalendarEventsButNotOfOtherResources(): void
    {
        $course = $this->createCourse('Import event links');
        $first = $this->event($course, 'e1');
        $second = $this->event($course, 'e2');
        $nonCalendarLinks = 'SELECT COUNT(*) FROM resource_link rl WHERE rl.resource_node_id NOT IN (SELECT resource_node_id FROM c_calendar_event WHERE resource_node_id IS NOT NULL)';
        $before = (int) $this->conn()->fetchOne($nonCalendarLinks);
        $this->assertGreaterThan(0, $before);

        $this->call('deleteCalendarEventLinks');

        $this->assertSame(0, $this->linkCount((int) $first->getResourceNode()->getId()));
        $this->assertSame(0, $this->linkCount((int) $second->getResourceNode()->getId()));
        $this->assertSame($before, (int) $this->conn()->fetchOne($nonCalendarLinks));
    }

    public function testTruncateSkipsMissingTablesAndEmptiesExistingOnes(): void
    {
        if ($this->isOracle()) {
            self::markTestSkipped('The import script quotes the table names in lower case, and Oracle keeps them in upper case (a known gap of that script).');
        }

        // TRUNCATE/CREATE are DDL (implicit commit): use a connection of its own, outside the test transaction.
        $params = $this->conn()->getParams();
        $own = DriverManager::getConnection($params);
        $table = 'zz_import_csv_scratch';
        $own->executeStatement("DROP TABLE IF EXISTS $table");
        $own->executeStatement("CREATE TABLE $table (id INT NOT NULL)");
        $own->executeStatement("INSERT INTO $table (id) VALUES (1), (2)");

        try {
            $truncated = $this->call('truncateExistingTables', [$table, 'zz_import_csv_missing'], $own);

            $this->assertSame([$table], $truncated);
            $this->assertSame(0, (int) $own->fetchOne("SELECT COUNT(*) FROM $table"));
        } finally {
            $own->executeStatement("DROP TABLE IF EXISTS $table");
        }
    }

    public function testTruncateEmptiesATableThatAForeignKeyReferencesAndRestoresTheChecks(): void
    {
        if (!$this->conn()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('The test builds InnoDB tables and reads the MySQL variable FOREIGN_KEY_CHECKS.');
        }

        // The reset of --dump empties the parent and the child tables in one list, in any order: the server refuses to
        // TRUNCATE a referenced table unless the foreign key checks are off.
        $own = DriverManager::getConnection($this->conn()->getParams());
        $parent = 'zz_import_csv_parent';
        $child = 'zz_import_csv_child';
        $own->executeStatement("DROP TABLE IF EXISTS $child");
        $own->executeStatement("DROP TABLE IF EXISTS $parent");
        $own->executeStatement("CREATE TABLE $parent (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB");
        $own->executeStatement("CREATE TABLE $child (id INT NOT NULL PRIMARY KEY, parent_id INT NOT NULL, CONSTRAINT zz_import_csv_fk FOREIGN KEY (parent_id) REFERENCES $parent (id)) ENGINE=InnoDB");
        $own->executeStatement("INSERT INTO $parent (id) VALUES (1)");
        $own->executeStatement("INSERT INTO $child (id, parent_id) VALUES (1, 1)");

        try {
            $truncated = $this->call('truncateExistingTables', [$parent, $child], $own);

            $this->assertSame([$parent, $child], $truncated);
            $this->assertSame(0, (int) $own->fetchOne("SELECT COUNT(*) FROM $parent"));
            $this->assertSame(0, (int) $own->fetchOne("SELECT COUNT(*) FROM $child"));
            $this->assertSame(1, (int) $own->fetchOne('SELECT @@FOREIGN_KEY_CHECKS'), 'the checks are back on');
        } finally {
            $own->executeStatement("DROP TABLE IF EXISTS $child");
            $own->executeStatement("DROP TABLE IF EXISTS $parent");
        }
    }

    private function event(object $course, string $title): CCalendarEvent
    {
        $em = $this->getEntityManager();
        $start = new DateTime('2030-01-01 10:00:00');
        $event = (new CCalendarEvent())
            ->setTitle($title)
            ->setContent('')
            ->setStartDate($start)
            ->setEndDate((clone $start)->modify('+1 hour'))
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course)
        ;
        $em->persist($event);
        $em->flush();

        return $event;
    }

    private function linkCount(int $nodeId): int
    {
        return (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM resource_link WHERE resource_node_id = ?', [$nodeId]);
    }

    private function person(string $prefix, string $role = ''): User
    {
        return $this->createUser('icsv_'.$prefix.(++$this->seq).substr(md5((string) microtime(true)), 0, 5), '', '', $role);
    }

    private function email(User $user): string
    {
        return (string) $this->conn()->fetchOne('SELECT email FROM user WHERE id = ?', [$user->getId()]);
    }

    private function exists(string $table, int $id, string $column = 'id'): bool
    {
        return false !== $this->conn()->fetchOne("SELECT 1 FROM $table WHERE $column = ?", [$id]);
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    /**
     * @param mixed ...$arguments
     *
     * @return mixed
     */
    private function call(string $method, ...$arguments)
    {
        $reflection = new ReflectionClass($this->import);

        return $reflection->getMethod($method)->invoke($this->import, ...$arguments);
    }

    /**
     * Loads the ImportCsv class of the script without running the script: the imports and the class
     * body, up to the bootstrap that starts the import.
     */
    private function loadImport(): object
    {
        if (!class_exists('ImportCsv', false)) {
            $source = (string) file_get_contents(\dirname(__DIR__, 3).'/public/main/cron/import_csv.php');
            preg_match_all('/^use [^;]+;$/m', $source, $uses);
            $start = strpos($source, "/**\n * Class ImportCsv.");
            $end = strpos($source, '$logger = new Logger(');
            $this->assertNotFalse($start);
            $this->assertNotFalse($end);
            eval(implode("\n", $uses[0])."\n".substr($source, $start, $end - $start));
        }

        return (new ReflectionClass('ImportCsv'))->newInstanceWithoutConstructor();
    }
}
