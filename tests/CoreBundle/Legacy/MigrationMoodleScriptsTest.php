<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use DateTime;
use Doctrine\DBAL\Connection;
use PDO;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use const PHP_BINARY;

/**
 * The writes of the MigrationMoodle loaders and progress scripts that moved from inline SQL to DBAL: the learning
 * path item path set after a document, quiz or link is created, the item view score, the course access log, the
 * user lookup (username bound, not interpolated), the creation date and URL of a migrated user, and the progress
 * scripts that read the plugin tables (plugin_migrationmoodle_*, created by the plugin installer in a child process
 * because DDL cannot run inside the DAMA transaction).
 */
final class MigrationMoodleScriptsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private Course $course;
    private User $user;

    public static function setUpBeforeClass(): void
    {
        PluginTestDatabase::skipUnlessMySql();
        parent::setUpBeforeClass();
        $pdo = new PDO(
            \sprintf(
                'mysql:host=%s;port=%s;dbname=%s',
                $_SERVER['DATABASE_HOST'] ?? '127.0.0.1',
                $_SERVER['DATABASE_PORT'] ?? '3306',
                ($_SERVER['DATABASE_NAME'] ?? 'chamilo').($_SERVER['DATABASE_TEST_SUFFIX'] ?? '_test').($_SERVER['TEST_TOKEN'] ?? '')
            ),
            $_SERVER['DATABASE_USER'] ?? 'root',
            $_SERVER['DATABASE_PASSWORD'] ?? ''
        );
        if (!$pdo->query("SHOW TABLES LIKE 'plugin_migrationmoodle_item'")->fetch()) {
            exec('APP_ENV=test '.escapeshellarg(PHP_BINARY).' -d memory_limit=2G '.escapeshellarg(__DIR__.'/MigrationMoodleInstallSchema.php').' 2>&1', $out, $status);
            if (0 !== $status) {
                throw new RuntimeException('MigrationMoodle schema install failed: '.implode("\n", $out));
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/plugin/MigrationMoodle/admin.php');
        $request->setSession($session);
        $request->setLocale('en_US');
        Container::setRequest($request);

        $plugin = api_get_path(SYS_PLUGIN_PATH).'MigrationMoodle/src/';

        require_once $plugin.'Interfaces/LoaderInterface.php';
        foreach (glob($plugin.'Loader/*.php') as $file) {
            require_once $file;
        }

        require_once $plugin.'Traits/MapTrait.php';

        require_once $plugin.'Script/BaseScript.php';

        require_once $plugin.'Script/UserLearnPathsProgressScript.php';

        require_once $plugin.'Script/UserScormsProgressScript.php';

        $admin = $this->getUser('admin');
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));

        ChamiloSession::write('_user', ['id' => $admin->getId()]);

        $this->course = $this->createCourse('moodle-migration-w6');
        $this->user = $this->createUser('moodle_w6_student');
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function loader(string $class): object
    {
        $class = 'Chamilo\PluginBundle\MigrationMoodle\Loader\\'.$class;

        return new $class();
    }

    private function newLp(int $type = 1, string $title = 'lp'): CLp
    {
        $lp = (new CLp())
            ->setLpType($type)
            ->setTitle($title)
            ->setCreator($this->getUser('admin'))
            ->setParent($this->course)
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);

        return $lp;
    }

    private function newItem(CLp $lp, string $title, string $type, int $order): CLpItem
    {
        $root = $this->getEntityManager()->getRepository(CLpItem::class)->findOneBy(['lp' => $lp, 'itemType' => 'root']);
        $item = (new CLpItem())
            ->setTitle($title)
            ->setItemType($type)
            ->setPath('0')
            ->setLp($lp)
            ->setParent($root)
            ->setDisplayOrder($order)
        ;
        $this->getEntityManager()->persist($item);
        $this->getEntityManager()->flush();

        return $item;
    }

    private function newView(CLp $lp): CLpView
    {
        $view = (new CLpView())
            ->setCourse($this->course)
            ->setLp($lp)
            ->setUser($this->user)
            ->setViewCount(1)
            ->setSession(null)
            ->setLastItem(0)
        ;
        $this->getEntityManager()->persist($view);
        $this->getEntityManager()->flush();

        return $view;
    }

    private function newItemView(CLpView $view, CLpItem $item, string $status, float $score = 0.0): CLpItemView
    {
        $itemView = (new CLpItemView())
            ->setItem($item)
            ->setView($view)
            ->setViewCount(1)
            ->setStatus($status)
            ->setStartTime(0)
            ->setTotalTime(0)
            ->setScore($score)
            ->setMaxScore('100')
        ;
        $this->getEntityManager()->persist($itemView);
        $this->getEntityManager()->flush();

        return $itemView;
    }

    private function loadedIn(string $task, int $loadedId): void
    {
        $taskId = $this->conn()->fetchOne('SELECT id FROM plugin_migrationmoodle_task WHERE name = ?', [$task]);
        if (false === $taskId) {
            $this->conn()->insert('plugin_migrationmoodle_task', ['name' => $task]);
            $taskId = (int) $this->conn()->lastInsertId();
        }
        $this->conn()->insert('plugin_migrationmoodle_item', [
            'task_id' => (int) $taskId, 'hash' => 'h'.$loadedId, 'extracted_id' => $loadedId, 'loaded_id' => $loadedId,
        ]);
    }

    private function itemPath(CLpItem $item): string
    {
        return (string) $this->conn()->fetchOne('SELECT path FROM c_lp_item WHERE iid = ?', [$item->getIid()]);
    }

    public function testUrlLoaderPointsTheLpItemToTheNewLinkOnly(): void
    {
        $lp = $this->newLp();
        $item = $this->newItem($lp, 'link', 'link', 1);
        $other = $this->newItem($lp, 'other', 'link', 2);

        $linkId = $this->loader('UrlLoader')->load([
            'c_id' => $this->course->getId(), 'url' => 'https://example.com/w6', 'title' => 'W6 link', 'item_id' => $item->getIid(),
        ]);

        $this->assertGreaterThan(0, (int) $linkId);
        $this->assertSame((string) $linkId, $this->itemPath($item));
        $this->assertSame('0', $this->itemPath($other));
    }

    public function testAttemptLoaderZeroesTheScoreOfAnIncorrectAttemptOnly(): void
    {
        $lp = $this->newLp();
        $item = $this->newItem($lp, 'only', 'document', 1);
        $otherItem = $this->newItem($lp, 'other', 'document', 2);
        $view = $this->newView($lp);
        $itemView = $this->newItemView($view, $item, 'completed', 80.0);
        $otherView = $this->newItemView($view, $otherItem, 'completed', 55.0);

        $this->loader('UserLearnPathLessonAttemptLoader')->load([
            'item_id' => $item->getIid(), 'user_id' => $this->user->getId(), 'end_time' => 10, 'is_correct' => 0,
        ]);

        $this->assertSame(0.0, (float) $this->conn()->fetchOne('SELECT score FROM c_lp_item_view WHERE iid = ?', [$itemView->getIid()]));
        $this->assertSame(55.0, (float) $this->conn()->fetchOne('SELECT score FROM c_lp_item_view WHERE iid = ?', [$otherView->getIid()]));
    }

    public function testCourseAccessLoaderExtendsTheRecentVisitAndCreatesOtherOnes(): void
    {
        $login = new DateTime('2031-03-03 10:00:00');
        $data = fn (DateTime $date, int $session): array => [
            'user_id' => $this->user->getId(), 'c_id' => $this->course->getId(), 'login_course_date' => clone $date, 'user_ip' => '10.0.0.1',
            'session_id' => $session,
        ];

        $first = $this->loader('TrackCourseAccessLoader')->load($data($login, 0));
        $again = $this->loader('TrackCourseAccessLoader')->load($data(new DateTime('2031-03-03 10:05:00'), 0));
        $otherSession = $this->loader('TrackCourseAccessLoader')->load($data(new DateTime('2031-03-03 10:06:00'), 7));

        $this->assertSame((int) $first, (int) $again, 'a visit shortly after the previous one extends it');
        $this->assertNotSame((int) $first, (int) $otherSession, 'another session is another visit');
        $row = $this->conn()->fetchAssociative('SELECT logout_course_date, counter FROM track_e_course_access WHERE course_access_id = ?', [(int) $first]);
        $this->assertSame(['2031-03-03 10:05:00', 2], [$row['logout_course_date'], (int) $row['counter']]);
        $this->assertSame(1, (int) $this->conn()->fetchOne('SELECT counter FROM track_e_course_access WHERE course_access_id = ?', [(int) $otherSession]));
    }

    public function testCourseAccessLoaderExtendsTheLatestOfSeveralRecentVisits(): void
    {
        $data = fn (string $date): array => [
            'user_id' => $this->user->getId(), 'c_id' => $this->course->getId(), 'login_course_date' => new DateTime($date),
            'user_ip' => '10.0.0.1', 'session_id' => 0,
        ];
        $older = (int) $this->loader('TrackCourseAccessLoader')->load($data('2032-04-04 10:00:00'));
        $this->conn()->update('track_e_course_access', ['login_course_date' => '2032-04-04 10:00:00', 'logout_course_date' => '2032-04-04 10:01:00'], ['course_access_id' => $older]);
        $this->conn()->insert('track_e_course_access', [
            'c_id' => $this->course->getId(), 'user_ip' => '10.0.0.1', 'user_id' => $this->user->getId(),
            'login_course_date' => '2032-04-04 10:20:00', 'logout_course_date' => '2032-04-04 10:21:00', 'counter' => 1, 'session_id' => 0,
        ]);
        $newer = (int) $this->conn()->lastInsertId();

        $extended = (int) $this->loader('TrackCourseAccessLoader')->load($data('2032-04-04 10:30:00'));

        $this->assertSame($newer, $extended);
        $this->assertSame(1, (int) $this->conn()->fetchOne('SELECT counter FROM track_e_course_access WHERE course_access_id = ?', [$older]));
    }

    public function testUsersLoaderReusesTheUserOfThatUsernameAndTreatsQuotesAsText(): void
    {
        $loader = $this->loader('UsersLoader');
        $mode = (new ReflectionClass($loader))->getProperty('loadMode');
        $mode->setAccessible(true);
        $mode->setValue($loader, 'reuse');

        $found = $loader->load(['username' => 'moodle_w6_student']);

        $this->assertSame($this->user->getId(), (int) $found);

        // A quote is part of the name looked up, not SQL: no user has that name, so the loader creates a new user with
        // that exact name instead of reusing the user the OR would have matched.
        $quoted = "moodle_w6_student' OR '1'='1";
        $createdId = (int) $loader->load([
            'firstname' => 'Quo', 'lastname' => 'Ted', 'status' => 5, 'email' => 'moodle-w6-quote@example.com',
            'username' => $quoted, 'language' => 'english', 'phone' => '', 'auth_source' => 'platform', 'active' => 1,
            'address' => '', 'created_at' => new DateTime('2020-02-03 04:05:06'), 'plain_password' => 'Secret1!',
        ]);

        $this->assertGreaterThan(0, $createdId);
        $this->assertNotSame((int) $this->user->getId(), $createdId, 'the quoted name must not match the existing user');
        $this->assertSame($quoted, $this->conn()->fetchOne('SELECT username FROM user WHERE id = ?', [$createdId]));
    }

    public function testUsersLoaderStoresTheCreationDateAndTheAccessUrlOfANewUser(): void
    {
        $loader = $this->loader('UsersLoader');

        $userId = (int) $loader->load([
            'firstname' => 'Moo', 'lastname' => 'Dle', 'status' => 5, 'email' => 'moodle-w6@example.com',
            'username' => 'moodle_w6_new', 'language' => 'english', 'phone' => '', 'auth_source' => 'platform', 'active' => 1,
            'address' => '', 'created_at' => new DateTime('2020-02-03 04:05:06'), 'plain_password' => 'Secret1!',
        ]);

        $this->assertGreaterThan(0, $userId);
        $this->assertSame('2020-02-03 04:05:06', $this->conn()->fetchOne('SELECT created_at FROM user WHERE id = ?', [$userId]));
        $this->assertSame(1, (int) $this->conn()->fetchOne('SELECT access_url_id FROM access_url_rel_user WHERE user_id = ?', [$userId]));
        $this->assertNotSame('2020-02-03 04:05:06', $this->conn()->fetchOne('SELECT created_at FROM user WHERE id = ?', [$this->user->getId()]));
    }

    private function runProgressScript(string $class): string
    {
        $script = new $class();
        ob_start();
        $script->process();

        return (string) ob_get_clean();
    }

    private function progressOf(CLpView $view): int
    {
        return (int) $this->conn()->fetchOne('SELECT progress FROM c_lp_view WHERE iid = ?', [$view->getIid()]);
    }

    public function testLearningPathsProgressScriptUpdatesOnlyTheViewsOfMigratedUsersAndLearningPaths(): void
    {
        $lp = $this->newLp(1);
        $notMigrated = $this->newLp(1, 'not migrated');
        $a = $this->newItem($lp, 'a', 'document', 1);
        $this->newItem($lp, 'b', 'document', 2);
        $view = $this->newView($lp);
        $this->newItemView($view, $a, 'completed');
        $notMigratedItem = $this->newItem($notMigrated, 'x', 'document', 1);
        $notMigratedView = $this->newView($notMigrated);
        $this->newItemView($notMigratedView, $notMigratedItem, 'completed');
        $this->loadedIn('users_task', $this->user->getId());
        $this->loadedIn('course_sections_task', $lp->getIid());

        $output = $this->runProgressScript('Chamilo\PluginBundle\MigrationMoodle\Script\UserLearnPathsProgressScript');

        // The root counts as an item: 1 completed of 3 (root, a, b).
        $this->assertSame(33, $this->progressOf($view));
        $this->assertSame(0, $this->progressOf($notMigratedView), 'a learning path that was not migrated is left alone');
        $this->assertStringContainsString('Updated: c_lp_view '.$view->getIid().' with progress 33.', $output);
    }

    public function testScormsProgressScriptCountsTheScoItemsOfTheMigratedScormsOnly(): void
    {
        $scorm = $this->newLp(2, 'scorm');
        $notMigrated = $this->newLp(2, 'scorm not migrated');
        $lpType1 = $this->newLp(1, 'lp');
        $a = $this->newItem($scorm, 'a', 'sco', 1);
        $b = $this->newItem($scorm, 'b', 'sco', 2);
        $this->newItem($scorm, 'c', 'sco', 3);
        $this->newItem($scorm, 'dir', 'dir', 4);
        $view = $this->newView($scorm);
        $this->newItemView($view, $a, 'completed');
        $this->newItemView($view, $b, 'completed');
        $otherItem = $this->newItem($notMigrated, 'x', 'sco', 1);
        $otherView = $this->newView($notMigrated);
        $this->newItemView($otherView, $otherItem, 'completed');
        $lpView = $this->newView($lpType1);
        $this->loadedIn('users_task', $this->user->getId());
        $this->loadedIn('course_modules_scorm_task', $scorm->getIid());

        $this->runProgressScript('Chamilo\PluginBundle\MigrationMoodle\Script\UserScormsProgressScript');

        $this->assertSame(66, $this->progressOf($view), '2 completed of the 3 sco items (the dir is not counted)');
        $this->assertSame(0, $this->progressOf($otherView));
        $this->assertSame(0, $this->progressOf($lpView), 'a chamilo learning path is not a scorm');
    }

    public function testProgressScriptsDoNothingForUsersThatWereNotMigrated(): void
    {
        $scorm = $this->newLp(2, 'scorm');
        $a = $this->newItem($scorm, 'a', 'sco', 1);
        $view = $this->newView($scorm);
        $this->newItemView($view, $a, 'completed');
        $this->loadedIn('course_modules_scorm_task', $scorm->getIid());

        $this->runProgressScript('Chamilo\PluginBundle\MigrationMoodle\Script\UserScormsProgressScript');

        $this->assertSame(0, $this->progressOf($view));
    }
}
