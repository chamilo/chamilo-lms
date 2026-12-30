<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\PluginBundle\MigrationMoodle\Transformer\Property\UserStatus;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Doctrine\DBAL\Connection;
use MigrationMoodlePlugin;
use Plugin;
use ReflectionClass;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The course, user, tracking and link loaders of the MigrationMoodle plugin against the current Chamilo API.
 *
 * They called APIs that changed: CourseManager::subscribeUser() takes a course id (the loader gave it a code),
 * UserManager::create_user() needs a creator and a string encryption method, SessionManager::create_session() takes a
 * list of coaches, UserStatus read the removed User::TEACHER/STUDENT constants, track_e_attempt lost c_id and
 * session_id, and DocumentManager::upload_document() is gone. The Moodle database is never touched: every loader
 * receives the row the transformers would have produced.
 */
final class MigrationMoodleChamiloLoadersTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private Course $course;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());

        $plugin = api_get_path(SYS_PLUGIN_PATH).'MigrationMoodle/src/';

        require_once $plugin.'Interfaces/LoaderInterface.php';
        foreach (glob($plugin.'Loader/*.php') as $file) {
            require_once $file;
        }
        foreach (glob($plugin.'Traits/*.php') as $file) {
            require_once $file;
        }

        require_once $plugin.'MigrationMoodlePlugin.php';

        $this->course = $this->createCourse('moodle-users');
        $this->user = $this->createUser('moodle_user');
        MigrationMoodlePlugin::create()->prepareCliContext();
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

    private function load(string $class, array $row): mixed
    {
        return $this->loader($class)->load($row);
    }

    private function userRow(string $username = 'moodle_new'): array
    {
        return [
            'lastname' => 'Lovelace',
            'firstname' => 'Ada',
            'email' => $username.'@example.com',
            'username' => $username,
            'plain_password' => 'secret',
            'language' => 'english',
            'phone' => '123',
            'address' => 'Somewhere',
            'auth_source' => 'platform',
            'created_at' => new DateTime('2020-05-04 10:00:00'),
            'status' => COURSEMANAGER,
            'active' => 1,
        ];
    }

    public function testUsersLoaderCreatesTheUserWithTheMoodleDataAndDate(): void
    {
        $id = $this->load('UsersLoader', $this->userRow());

        $user = $this->conn()->fetchAssociative('SELECT * FROM user WHERE id = ?', [$id]);
        $this->assertSame('moodle_new', $user['username']);
        $this->assertSame('Ada', $user['firstname']);
        $this->assertSame(COURSEMANAGER, (int) $user['status']);
        $this->assertSame('2020-05-04 10:00:00', $user['created_at']);
        $this->assertSame(
            1,
            (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM access_url_rel_user WHERE user_id = ?', [$id])
        );
    }

    public function testUsersLoaderGivesAPasswordThatCannotBeDerivedFromTheImportTime(): void
    {
        $before = time();
        $id = $this->load('UsersLoader', $this->userRow());
        $after = time();

        $user = $this->getEntityManager()->find(User::class, $id);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        $this->assertNotEmpty($user->getPassword());
        for ($second = $before; $second <= $after; ++$second) {
            $this->assertFalse($hasher->isPasswordValid($user, md5((string) $second)));
        }
    }

    public function testUsersLoaderDuplicatesTheUsernameByDefaultAndReusesTheUserInReuseMode(): void
    {
        $first = $this->load('UsersLoader', $this->userRow());
        $duplicate = $this->load('UsersLoader', $this->userRow());
        $this->assertNotSame($first, $duplicate);

        $loader = $this->loader('UsersLoader');
        $property = (new ReflectionClass($loader))->getProperty('loadMode');
        $property->setAccessible(true);
        $property->setValue($loader, 'reuse');

        $this->assertSame($first, $loader->load($this->userRow()));
    }

    public function testUserStatusRolesAreKeyedByTheChamiloStatus(): void
    {
        require_once api_get_path(SYS_PLUGIN_PATH).'MigrationMoodle/src/Transformer/Property/UserStatus.php';
        $roles = UserStatus::ROLES;

        $this->assertContains('editingteacher', $roles[COURSEMANAGER]);
        $this->assertContains('student', $roles[STUDENT]);
        $this->assertContains('guest', $roles[INVITEE]);
    }

    public function testUserLastLoginLoaderSetsTheLastLoginOfTheUser(): void
    {
        $returned = $this->load('UserLastLoginLoader', [
            'user_id' => $this->user->getId(),
            'last_login' => new DateTime('2021-03-02 04:05:06'),
        ]);

        $this->assertSame($this->user->getId(), $returned);
        $this->assertSame(
            '2021-03-02 04:05:06',
            $this->conn()->fetchOne('SELECT last_login FROM user WHERE id = ?', [$this->user->getId()])
        );
    }

    public function testTrackLoginLoaderWritesTheFirstAndLastAccess(): void
    {
        $this->load('TrackLoginLoader', [
            'login_user_id' => $this->user->getId(),
            'login_date' => new DateTime('2021-01-01 10:00:00'),
            'logout_date' => new DateTime('2021-01-01 11:00:00'),
        ]);

        $rows = $this->conn()->fetchAllAssociative(
            'SELECT login_date, logout_date FROM track_e_login WHERE login_user_id = ? ORDER BY login_id',
            [$this->user->getId()]
        );
        $this->assertCount(2, $rows);
        $this->assertSame('2021-01-01 10:00:00', $rows[0]['login_date']);
        $this->assertSame('2021-01-01 11:00:00', $rows[0]['logout_date']);
    }

    public function testTrackCourseAccessLoaderMergesVisitsCloseInTimeAndSplitsTheOthers(): void
    {
        $row = [
            'user_id' => $this->user->getId(),
            'c_id' => $this->course->getId(),
            'login_course_date' => new DateTime('2021-01-01 10:00:00'),
            'ip' => '127.0.0.1',
            'session_id' => 0,
        ];
        $first = $this->load('TrackCourseAccessLoader', $row);
        $row['login_course_date'] = new DateTime('2021-01-01 10:05:00');
        $merged = $this->load('TrackCourseAccessLoader', $row);
        $row['login_course_date'] = new DateTime('2021-02-01 10:00:00');
        $other = $this->load('TrackCourseAccessLoader', $row);

        $this->assertEquals($first, $merged);
        $this->assertNotEquals($first, $other);
        $this->assertSame(
            2,
            (int) $this->conn()->fetchOne('SELECT counter FROM track_e_course_access WHERE course_access_id = ?', [$first])
        );
    }

    public function testUserQuestionAttemptLoaderWritesTheAttemptOfTheExerciseResult(): void
    {
        $quiz = (new CQuiz())
            ->setTitle('quiz')
            ->setParent($this->course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);
        $exe = (new TrackEExercise())
            ->setUser($this->user)
            ->setCourse($this->course)
            ->setQuiz($quiz)
            ->setExeDate(new DateTime('2021-01-01 10:00:00'))
            ->setStartDate(new DateTime('2021-01-01 10:00:00'))
            ->setUserIp('')
            ->setStatus('')
            ->setDataTracking('')
            ->setQuestionsToCheck('')
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
            ->setScore(0.0)
            ->setMaxScore(0.0)
        ;
        $this->getEntityManager()->persist($exe);
        $this->getEntityManager()->flush();

        $id = $this->load('UserQuestionAttemptLoader', [
            'exe_id' => $exe->getExeId(),
            'user_id' => $this->user->getId(),
            'question_id' => 77,
            'answer' => '3',
            'marks' => '1.5',
            'c_id' => $this->course->getId(),
            'tms' => new DateTime('2021-01-01 10:30:00'),
            'session_id' => 0,
        ]);

        $row = $this->conn()->fetchAssociative('SELECT * FROM track_e_attempt WHERE id = ?', [$id]);
        $this->assertSame($exe->getExeId(), (int) $row['exe_id']);
        $this->assertSame(77, (int) $row['question_id']);
        $this->assertSame(1.5, (float) $row['marks']);
        $this->assertSame('2021-01-01 10:30:00', $row['tms']);
    }

    public function testCoursesLoaderCreatesTheCourseAndReusesItByCode(): void
    {
        $row = [
            'title' => 'Moodle course',
            'wanted_code' => 'MOODLE1',
            'course_category' => null,
            'course_language' => 'english',
            'visibility' => COURSE_VISIBILITY_OPEN_PLATFORM,
            'description' => 'About',
            'creation_date' => new DateTime('2020-01-01 00:00:00'),
        ];

        $id = $this->load('CoursesLoader', $row);

        $this->assertSame('Moodle course', $this->conn()->fetchOne('SELECT title FROM course WHERE id = ?', [$id]));

        $loader = $this->loader('CoursesLoader');
        $property = (new ReflectionClass($loader))->getProperty('loadMode');
        $property->setAccessible(true);
        $property->setValue($loader, 'reuse');
        $this->assertSame($id, $loader->load($row));
    }

    public function testCourseCategoriesLoaderCreatesTheCategoryThenReusesIt(): void
    {
        $row = ['code' => 'MDLCAT', 'name' => 'Moodle category', 'description' => 'd', 'parent_id' => ''];

        $id = $this->load('CourseCategoriesLoader', $row);
        $again = $this->load('CourseCategoriesLoader', $row);

        $this->assertSame($id, $again);
        $this->assertSame('Moodle category', $this->conn()->fetchOne('SELECT title FROM course_category WHERE id = ?', [$id]));
    }

    public function testRoleAssignmentsLoaderSubscribesTheUserToTheCourseByItsCode(): void
    {
        $returned = $this->load('RoleAssignmentsLoader', [
            'user_id' => $this->user->getId(),
            'course_code' => $this->course->getCode(),
            'status' => STUDENT,
        ]);

        $this->assertSame(1, $returned);
        $this->assertSame(
            1,
            (int) $this->conn()->fetchOne(
                'SELECT COUNT(*) FROM course_rel_user WHERE user_id = ? AND c_id = ?',
                [$this->user->getId(), $this->course->getId()]
            )
        );
    }

    public function testUserSessionLoaderCreatesTheSessionWithTheCourseAndTheUser(): void
    {
        $id = $this->load('UserSessionLoader', [
            'name' => 'Moodle session',
            'course_ids' => [$this->course->getId()],
            'user_id' => $this->user->getId(),
        ]);

        $this->assertSame('Moodle session', $this->conn()->fetchOne('SELECT title FROM session WHERE id = ?', [$id]));
        $this->assertSame(
            1,
            (int) $this->conn()->fetchOne(
                'SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ? AND c_id = ?',
                [$id, $this->user->getId(), $this->course->getId()]
            )
        );
    }

    public function testQuestionCategoriesLoaderCreatesTheCategoryOfTheCourse(): void
    {
        $id = $this->load('QuestionCategoriesLoader', [
            'c_id' => $this->course->getId(),
            'name' => 'Algebra',
            'description' => 'maths',
        ]);

        $this->assertNotEmpty($id);
        $this->assertSame('Algebra', $this->conn()->fetchOne('SELECT title FROM c_quiz_question_category WHERE iid = ?', [$id]));
    }

    public function testUrlLoaderCreatesTheLinkAndPointsTheLpItemAtIt(): void
    {
        $lp = (new CLp())
            ->setLpType(1)
            ->setTitle('lp')
            ->setCreator($this->getUser('admin'))
            ->setParent($this->course)
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $itemId = $this->load('CourseModulesUrlLoader', [
            'c_code' => $this->course->getCode(),
            'lp_id' => $lp->getIid(),
            'title' => 'Link item',
        ]);

        $linkId = $this->load('UrlLoader', [
            'c_id' => $this->course->getId(),
            'item_id' => $itemId,
            'title' => 'Moodle link',
            'url' => 'https://example.com/page',
        ]);

        $this->assertNotEmpty($linkId);
        $this->assertSame('https://example.com/page', $this->conn()->fetchOne('SELECT url FROM c_link WHERE iid = ?', [$linkId]));
        $this->assertSame((string) $linkId, $this->conn()->fetchOne('SELECT path FROM c_lp_item WHERE iid = ?', [$itemId]));
    }

    public function testCourseFilesLoaderStoresTheMoodleFileAsADocumentOfTheCourse(): void
    {
        $dir = sys_get_temp_dir().'/moodledata_'.uniqid();
        $hash = sha1('hello');
        mkdir($dir.'/filedir/'.substr($hash, 0, 2).'/'.substr($hash, 2, 2), 0777, true);
        file_put_contents($dir.'/filedir/'.substr($hash, 0, 2).'/'.substr($hash, 2, 2).'/'.$hash, 'hello');

        $plugin = MigrationMoodlePlugin::create();
        $settings = new ReflectionClass(Plugin::class);
        $property = $settings->getProperty('settings');
        $property->setAccessible(true);
        $property->setValue($plugin, [MigrationMoodlePlugin::SETTING_MOODLE_PATH => $dir]);

        try {
            $docId = $this->load('CourseFilesLoader', [
                'contenthash' => $hash,
                'filepath' => '/',
                'filename' => 'hello.txt',
                'filesize' => 5,
                'mimetype' => 'text/plain',
                'course' => $this->course->getId(),
            ]);
        } finally {
            $property->setValue($plugin, []);
        }

        $this->assertGreaterThan(0, (int) $docId);
        $this->assertSame('hello.txt', $this->conn()->fetchOne('SELECT title FROM c_document WHERE iid = ?', [$docId]));
        $this->assertSame(
            5,
            (int) $this->conn()->fetchOne(
                'SELECT rf.size FROM resource_file rf INNER JOIN c_document d ON d.resource_node_id = rf.resource_node_id WHERE d.iid = ?',
                [$docId]
            ),
            'The content of the Moodle file is stored with the document'
        );
        $this->assertFileExists($dir.'/filedir/'.substr($hash, 0, 2).'/'.substr($hash, 2, 2).'/'.$hash, 'The Moodle data is left as it was');
    }
}
