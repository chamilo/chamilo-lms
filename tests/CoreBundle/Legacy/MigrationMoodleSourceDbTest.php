<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\PluginBundle\MigrationMoodle\Extractor\BaseExtractor;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Exception;
use MigrationMoodlePlugin;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin;
use ReflectionClass;
use RuntimeException;

use const PHP_BINARY;

/**
 * The extractor and the transformers of the MigrationMoodle plugin that query the Moodle database.
 *
 * They used the DBAL 2 API (DBALException, FetchMode, Result::fetch(), Connection::fetchAssoc()), which DBAL 4 does not
 * have. The Moodle database is a handful of mdl_* tables created in the test database (and dropped afterwards) with a
 * separate connection, because DDL cannot run inside the DAMA transaction; the plugin is pointed at it by its settings.
 */
final class MigrationMoodleSourceDbTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const TABLES = [
        'mdl_role' => 'id INT, archetype VARCHAR(50)',
        'mdl_role_assignments' => 'id INT, roleid INT, userid INT',
        'mdl_modules' => 'id INT, name VARCHAR(50)',
        'mdl_course_modules' => 'id INT, course INT, module INT, instance INT, section INT',
        'mdl_course_sections' => 'id INT, course INT',
        'mdl_lesson' => 'id INT, course INT',
        'mdl_quiz' => 'id INT, course INT',
        'mdl_qtype_multichoice_options' => 'questionid INT, single INT',
        'mdl_quiz_slots' => 'quizid INT, slot INT, questionid INT',
        'mdl_lesson_answers' => 'id INT, lessonid INT, pageid INT, score INT, response VARCHAR(50) NULL',
    ];

    private static function pdo(): PDO
    {
        return new PDO(
            \sprintf(
                'mysql:host=%s;port=%s;dbname=%s',
                $_SERVER['DATABASE_HOST'] ?? '127.0.0.1',
                $_SERVER['DATABASE_PORT'] ?? '3306',
                ($_SERVER['DATABASE_NAME'] ?? 'chamilo').($_SERVER['DATABASE_TEST_SUFFIX'] ?? '_test').($_SERVER['TEST_TOKEN'] ?? '')
            ),
            $_SERVER['DATABASE_USER'] ?? 'root',
            $_SERVER['DATABASE_PASSWORD'] ?? ''
        );
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // The plugin tables are created through a MySQL connection of their own (see the class comment).
        PluginTestDatabase::skipUnlessMySql();
        $pdo = self::pdo();
        if (!$pdo->query("SHOW TABLES LIKE 'plugin_migrationmoodle_item'")->fetch()) {
            exec('APP_ENV=test '.escapeshellarg(PHP_BINARY).' -d memory_limit=2G '.escapeshellarg(__DIR__.'/MigrationMoodleInstallSchema.php').' 2>&1', $out, $status);
            if (0 !== $status) {
                throw new RuntimeException('MigrationMoodle schema install failed: '.implode("\n", $out));
            }
        }
        foreach (self::TABLES as $table => $columns) {
            $pdo->exec("DROP TABLE IF EXISTS $table");
            $pdo->exec("CREATE TABLE $table ($columns)");
        }
    }

    public static function tearDownAfterClass(): void
    {
        $pdo = self::pdo();
        foreach (array_keys(self::TABLES) as $table) {
            $pdo->exec("DROP TABLE IF EXISTS $table");
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());

        $plugin = api_get_path(SYS_PLUGIN_PATH).'MigrationMoodle/src/';

        require_once $plugin.'MigrationMoodlePlugin.php';

        require_once $plugin.'Interfaces/ExtractorInterface.php';

        require_once $plugin.'Interfaces/TransformPropertyInterface.php';

        require_once $plugin.'Traits/MapTrait.php';
        foreach (['Extractor/BaseExtractor.php', 'Transformer/Property/LoadedKeyLookup.php'] as $file) {
            require_once $plugin.$file;
        }

        $pdo = self::pdo();
        foreach (array_keys(self::TABLES) as $table) {
            $pdo->exec("DELETE FROM $table");
        }

        $this->pointThePluginAtTheTestDatabase();
    }

    protected function tearDown(): void
    {
        $property = (new ReflectionClass(Plugin::class))->getProperty('settings');
        $property->setAccessible(true);
        $property->setValue(MigrationMoodlePlugin::create(), []);
        parent::tearDown();
    }

    private function pointThePluginAtTheTestDatabase(): void
    {
        $property = (new ReflectionClass(Plugin::class))->getProperty('settings');
        $property->setAccessible(true);
        $property->setValue(MigrationMoodlePlugin::create(), [
            'db_host' => $_SERVER['DATABASE_HOST'] ?? '127.0.0.1',
            'db_user' => $_SERVER['DATABASE_USER'] ?? 'root',
            'db_password' => $_SERVER['DATABASE_PASSWORD'] ?? '',
            'db_name' => ($_SERVER['DATABASE_NAME'] ?? 'chamilo').($_SERVER['DATABASE_TEST_SUFFIX'] ?? '_test').($_SERVER['TEST_TOKEN'] ?? ''),
        ]);
    }

    private function insert(string $sql): void
    {
        self::pdo()->exec($sql);
    }

    private function transformer(string $class): object
    {
        $file = api_get_path(SYS_PLUGIN_PATH).'MigrationMoodle/src/Transformer/Property/'.$class.'.php';

        require_once $file;
        $class = 'Chamilo\PluginBundle\MigrationMoodle\Transformer\Property\\'.$class;

        return new $class();
    }

    public function testBaseExtractorYieldsTheRowsOfTheQueryAsAssociativeArrays(): void
    {
        $this->insert("INSERT INTO mdl_role VALUES (1, 'student'), (2, 'teacher')");

        $rows = iterator_to_array((new BaseExtractor(['query' => 'SELECT id, archetype FROM mdl_role ORDER BY id']))->extract(), false);

        $this->assertSame([['id' => 1, 'archetype' => 'student'], ['id' => 2, 'archetype' => 'teacher']], $rows);
    }

    public function testBaseExtractorReportsAFailingQueryWithTheQuery(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Unable to execute query "SELECT nothing FROM mdl_missing"');

        iterator_to_array((new BaseExtractor(['query' => 'SELECT nothing FROM mdl_missing']))->extract());
    }

    #[DataProvider('archetypes')]
    public function testUserStatusTakesTheStatusOfTheFirstMatchingMoodleArchetype(array $archetypes, int $expected): void
    {
        $this->insert("INSERT INTO mdl_role VALUES (1, 'student'), (2, 'editingteacher'), (3, 'guest')");
        $this->insert('INSERT INTO mdl_role_assignments VALUES '.implode(',', array_map(
            static fn (int $roleId, int $i) => "($i, $roleId, 7)",
            $archetypes,
            array_keys($archetypes)
        )));

        $this->assertSame($expected, $this->transformer('UserStatus')->transform(['id' => 7]));
    }

    public static function archetypes(): array
    {
        return [
            'teacher wins over student' => [[1, 2], COURSEMANAGER],
            'student' => [[1], STUDENT],
            'guest' => [[3], INVITEE],
        ];
    }

    public function testUserStatusIsStudentWithoutRoles(): void
    {
        $this->assertSame(STUDENT, $this->transformer('UserStatus')->transform(['id' => 99]));
    }

    public function testQuestionTypeTellsSingleFromMultipleChoice(): void
    {
        $this->insert('INSERT INTO mdl_qtype_multichoice_options VALUES (1, 1), (2, 0)');
        $type = $this->transformer('QuestionType');

        $this->assertSame(UNIQUE_ANSWER, $type->transform(['multichoice', 1]));
        $this->assertSame(MULTIPLE_ANSWER, $type->transform(['multichoice', 2]));
    }

    public function testLessonAnswersMatchingScoreDividesTheScoreByTheWrongAnswers(): void
    {
        $this->insert('INSERT INTO mdl_lesson VALUES (3, 5)');
        $this->insert("INSERT INTO mdl_lesson_answers VALUES (1, 3, 10, 0, 'resp'), (2, 3, 10, 0, 'resp2')");

        $this->assertSame(0.0, (float) $this->transformer('LessonAnswersMatchingScore')->transform([10, 3, 5]));
        $this->assertSame(0, $this->transformer('LessonAnswersMatchingScore')->transform([11, 3, 5]));
    }

    private function loaded(string $taskClass, int $extractedId, int $loadedId): void
    {
        // The lookups search the items by the underscored name of the task class.
        $task = api_camel_case_to_underscore($taskClass);
        $conn = $this->getEntityManager()->getConnection();
        $taskId = $conn->fetchOne('SELECT id FROM plugin_migrationmoodle_task WHERE name = ?', [$task]);
        if (false === $taskId) {
            $conn->insert('plugin_migrationmoodle_task', ['name' => $task]);
            $taskId = $conn->lastInsertId();
        }
        $conn->insert('plugin_migrationmoodle_item', [
            'task_id' => $taskId,
            'hash' => md5($task.$extractedId),
            'extracted_id' => $extractedId,
            'loaded_id' => $loadedId,
        ]);
    }

    public function testLessonAndQuizLookupsMapTheMoodleModuleToTheLoadedLpItem(): void
    {
        $this->insert("INSERT INTO mdl_modules VALUES (1, 'lesson'), (2, 'quiz')");
        $this->insert('INSERT INTO mdl_course_modules VALUES (10, 5, 1, 3, 20), (11, 5, 2, 4, 20)');
        $this->insert('INSERT INTO mdl_course_sections VALUES (20, 5)');
        $this->insert('INSERT INTO mdl_lesson VALUES (3, 5)');
        $this->insert('INSERT INTO mdl_quiz VALUES (4, 5)');
        $this->loaded('CourseModulesLessonTask', 10, 701);
        $this->loaded('CourseModulesQuizTask', 11, 702);
        $this->loaded('CourseSectionsTask', 20, 703);

        $this->assertSame(701, (int) $this->transformer('LoadedCourseModuleLessonLookup')->transform([3]));
        $this->assertSame(702, (int) $this->transformer('LoadedCourseModuleQuizByQuizLookup')->transform([4]));
        $this->assertSame(703, (int) $this->transformer('LoadedCourseSectionFromLessonLookup')->transform([3]));
    }

    public function testSectionSequenceListsTheLoadedItemsOfTheModulesInOrder(): void
    {
        $this->insert("INSERT INTO mdl_modules VALUES (1, 'lesson'), (2, 'quiz')");
        $this->insert('INSERT INTO mdl_course_modules VALUES (10, 5, 1, 3, 20), (11, 5, 2, 4, 20)');
        $this->loaded('CourseModulesLessonTask', 10, 701);
        $this->loaded('CourseModulesQuizTask', 11, 702);

        $order = $this->transformer('SectionSequenceLookup')->transform(['sequence' => '11,10,99']);

        $this->assertSame([702, 701], array_keys($order));
    }

    public function testQuizDataTrackingMapsTheSlotsOfTheAttemptLayoutToTheLoadedQuestions(): void
    {
        $this->insert('INSERT INTO mdl_quiz_slots VALUES (4, 1, 31), (4, 2, 32)');
        $this->loaded('QuestionsTask', 31, 801);
        $this->loaded('QuestionsTask', 32, 802);

        $this->assertSame('801,802', $this->transformer('QuizDataTracking')->transform([4, '1,2,0']));
    }

    public function testCourseOfAQuestionCategoryIsFoundThroughTheModuleContext(): void
    {
        $this->insert('INSERT INTO mdl_course_modules VALUES (10, 5, 1, 3, 20)');
        $this->loaded('CoursesTask', 5, 901);

        $lookup = $this->transformer('LoadedCourseFromQuestionCategoryLookup');

        $this->assertSame(901, (int) $lookup->transform(['contextlevel' => 70, 'instanceid' => 10]));
        $this->assertSame(901, (int) $lookup->transform(['contextlevel' => 50, 'instanceid' => 5]));
    }

    public function testGapselectAnswerBuildsTheFillBlanksTextWithTheOptionsOfEachGroup(): void
    {
        $answer = $this->transformer('QuestionGapselectAnswer')->transform([
            'answers' => '1==>>red@||@1==>>blue@||@2==>>big',
            'questiontext' => 'Roses are [[1]] and [[2]]',
            'maxmark' => 2,
        ]);

        $this->assertSame('Roses are [red|blue] and [blue|red]::1,1:300,300:0@', $answer);
    }
}
