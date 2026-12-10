<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as SymfonySession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Class MigrationMoodlePlugin.
 */
class MigrationMoodlePlugin extends Plugin
{
    public const SETTING_USER_FILTER = 'user_filter';
    public const SETTING_URL_ID = 'url_id';
    public const SETTING_MOODLE_PATH = 'moodle_path';

    public $isAdminPlugin = true;

    protected function __construct()
    {
        $version = '0.0.1';
        $author = 'Angel Fernando Quiroz Campos';
        $settings = [
            'db_host' => 'text',
            'db_user' => 'text',
            'db_password' => 'text',
            'db_name' => 'text',
            self::SETTING_USER_FILTER => 'text',
            self::SETTING_URL_ID => 'text',
            self::SETTING_MOODLE_PATH => 'text',
        ];

        parent::__construct($version, $author, $settings);
    }

    /**
     * @return MigrationMoodlePlugin|null
     */
    public static function create()
    {
        static $result = null;

        return $result ? $result : $result = new self();
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     *
     * @return Connection
     */
    public function getConnection()
    {
        if (!$this->hasRequiredDatabaseConfiguration()) {
            throw new \RuntimeException('Missing Moodle database configuration.');
        }

        $params = [
            'host' => $this->get('db_host'),
            'user' => $this->get('db_user'),
            'password' => $this->get('db_password'),
            'dbname' => $this->get('db_name'),
            'driver' => 'pdo_mysql',
            'charset' => 'utf8mb4',
        ];

        $connection = DriverManager::getConnection($params, new Configuration());

        return $connection;
    }

    /**
     * The migration runs on the CLI: no request, no PHP session and no logged in user. The legacy code and the
     * resource listener the loaders reach read the session (api_get_session_id()), the access URL of the request and
     * the user (api_get_user_id(), the creator of the resources) and fail without them, so the migration runs on the
     * access URL of the plugin settings as the platform admin (id 1), like the former item_property rows.
     */
    public function prepareCliContext(): void
    {
        try {
            $session = Container::getSession();
        } catch (\Throwable) {
            $session = false;
        }

        if (!$session instanceof SymfonySession) {
            $session = new SymfonySession(new MockArraySessionStorage());
            Container::setSession($session);
        }

        $requestStack = Container::$container->get('request_stack');

        if (null === $requestStack->getCurrentRequest()) {
            $request = Request::create('/');
            $request->setSession($session);
            $requestStack->push($request);
        }

        $session->set('access_url_id', $this->getAccessUrlId());

        if (0 !== api_get_user_id()) {
            return;
        }

        $admin = Database::getManager()->find(User::class, 1);

        if (!$admin) {
            throw new \RuntimeException('The admin user (1) is required to run the migration.');
        }

        Container::getTokenStorage()->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        ChamiloSession::write('_user', api_get_user_info(1));
    }

    public function hasRequiredDatabaseConfiguration(): bool
    {
        return '' !== trim((string) $this->get('db_host'))
            && '' !== trim((string) $this->get('db_user'))
            && '' !== trim((string) $this->get('db_name'));
    }

    /**
     * @return string
     */
    public function getUserFilterSetting()
    {
        $userFilter = $this->get(self::SETTING_USER_FILTER);

        return trim((string) $userFilter);
    }

    /**
     * @return int
     */
    public function getAccessUrlId()
    {
        $urlId = (int) $this->get(self::SETTING_URL_ID);

        return $urlId ?: 1;
    }

    /**
     * @return string
     */
    public function getMoodledataPath()
    {
        $path = $this->get(self::SETTING_MOODLE_PATH);

        return rtrim(trim((string) $path), ' /');
    }

    public function getAdminTaskMenu(): array
    {
        return [
            '_' => [
                'course_categories',
                'courses',
                'users',
            ],
            'courses' => [
                'course_introductions',
                'course_sections',
                'course_modules_scorm',
            ],
            'course_sections' => [
                'files_for_course_sections',
                'course_modules_lesson',
                'course_modules_quiz',
                'course_modules_url',
                'sort_section_modules',
            ],
            'course_modules_lesson' => [
                'lesson_pages',
            ],
            'lesson_pages' => [
                'lesson_pages_document',
                'lesson_pages_quiz',
            ],
            'lesson_pages_document' => [
                'files_for_lesson_pages',
            ],
            'lesson_pages_quiz' => [
                'lesson_pages_quiz_question',
                'files_for_lesson_answers',
            ],
            'lesson_pages_quiz_question' => [
                'lesson_answers_true_false',
                'lesson_answers_multiple_choice',
                'lesson_answers_multiple_answer',
                'lesson_answers_matching',
                'lesson_answers_essay',
                'lesson_answers_short_answer',
            ],
            'course_modules_quiz' => [
                'quizzes',
                'quizzes_scores',
            ],
            'quizzes' => [
                'files_for_quizzes',
                'question_categories',
                'questions',
            ],
            'questions' => [
                'question_multi_choice_single',
                'question_multi_choice_multiple',
                'questions_true_false',
                'question_short_answer',
                'question_gapselect',
            ],
            'course_introductions' => [
                'files_for_course_introductions',
            ],
            'course_modules_url' => [
                'urls',
            ],
            'users' => [
                'users_last_login',
                'track_login',
                'user_sessions',
            ],
            'user_sessions' => [
                'users_learn_paths',
                'users_scorms_view',
                'track_course_access',
            ],
            'users_learn_paths' => [
                'users_learn_paths_lesson_timer',
                'users_learn_paths_lesson_branch',
                'users_learn_paths_lesson_attempts',
                'users_learn_paths_quizzes',
            ],
            'users_learn_paths_quizzes' => [
                'users_quizzes_attempts',
                'user_question_attempts_shortanswer',
                'user_question_attempts_gapselect',
                'user_question_attempts_truefalse',
            ],
        ];
    }

    public function getAdminScriptMenu(): array
    {
        return [
            '_' => [
                'user_learn_paths_progress',
                'user_scorms_progress',
            ],
        ];
    }

    public function getCliTaskNames(): array
    {
        return [
            'course_categories',
            'courses',
            'course_introductions',
            'files_for_course_introductions',
            'course_sections',
            'files_for_course_sections',
            'course_modules_lesson',
            'lesson_pages',
            'lesson_pages_document',
            'files_for_lesson_pages',
            'lesson_pages_quiz',
            'lesson_pages_quiz_question',
            'lesson_answers_true_false',
            'lesson_answers_multiple_choice',
            'lesson_answers_multiple_answer',
            'lesson_answers_matching',
            'lesson_answers_essay',
            'lesson_answers_short_answer',
            'files_for_lesson_answers',
            'course_modules_quiz',
            'quizzes',
            'files_for_quizzes',
            'question_categories',
            'questions',
            'question_multi_choice_single',
            'question_multi_choice_multiple',
            'questions_true_false',
            'question_short_answer',
            'question_gapselect',
            'quizzes_scores',
            'course_modules_url',
            'urls',
            'sort_section_modules',
            'course_modules_scorm',
            'users',
            'users_last_login',
            'track_login',
            'user_sessions',
            'users_learn_paths',
            'users_learn_paths_lesson_timer',
            'users_learn_paths_lesson_branch',
            'users_learn_paths_lesson_attempts',
            'users_learn_paths_quizzes',
            'users_quizzes_attempts',
            'user_question_attempts_shortanswer',
            'user_question_attempts_gapselect',
            'user_question_attempts_truefalse',
            'users_scorms_view',
            'track_course_access',
        ];
    }

    public function getCliScriptNames(): array
    {
        return [
            'user_learn_paths_progress',
            'user_scorms_progress',
        ];
    }


    public function ensureInternalTables(): void
    {
        static $ensured = false;

        if ($ensured) {
            return;
        }

        $this->installInternalTables();

        $ensured = true;
    }

    /**
     * Create the tables of the plugin that are missing, and the foreign key of the items to their task.
     */
    public function installInternalTables(): void
    {
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();

        if (!$schemaManager->tablesExist(['plugin_migrationmoodle_task'])) {
            $task = new Table('plugin_migrationmoodle_task');
            $task->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
            $task->addColumn('name', Types::STRING, ['length' => 255]);
            $task->setPrimaryKey(['id']);
            $this->setTableOptions($task);
            PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $task);
        }

        if (!$schemaManager->tablesExist(['plugin_migrationmoodle_item'])) {
            $item = new Table('plugin_migrationmoodle_item');
            $item->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
            $item->addColumn('task_id', Types::INTEGER);
            $item->addColumn('hash', Types::STRING, ['length' => 255]);
            $item->addColumn('extracted_id', Types::INTEGER);
            $item->addColumn('loaded_id', Types::INTEGER);
            $item->addIndex(['hash'], 'IDX_HASH');
            $item->addIndex(['extracted_id', 'loaded_id'], 'IDX_EXTRACTED_LOADED');
            $item->addIndex(['loaded_id'], 'IDX_LOADED');
            $item->addIndex(['task_id'], 'IDX_TASK');
            $item->setPrimaryKey(['id']);
            $this->setTableOptions($item);
            PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $item);
        }

        if (!$this->migrationMoodleForeignKeyExists()) {
            $schemaManager->createForeignKey(
                new ForeignKeyConstraint(['task_id'], 'plugin_migrationmoodle_task', ['id'], 'FK_TASK', ['onDelete' => 'CASCADE']),
                'plugin_migrationmoodle_item'
            );
        }
    }

    /**
     * Drop the tables of the plugin (the items first: they reference the tasks).
     */
    public function dropInternalTables(): void
    {
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();

        foreach (['plugin_migrationmoodle_item', 'plugin_migrationmoodle_task'] as $table) {
            if ($schemaManager->tablesExist([$table])) {
                $schemaManager->dropTable($table);
            }
        }
    }

    private function setTableOptions(Table $table): void
    {
        $table->addOption('engine', 'InnoDB');
        $table->addOption('charset', 'utf8');
        $table->addOption('collate', 'utf8_unicode_ci');
    }

    private function migrationMoodleForeignKeyExists(): bool
    {
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();

        foreach ($schemaManager->introspectTable('plugin_migrationmoodle_item')->getForeignKeys() as $foreignKey) {
            if ('FK_TASK' === $foreignKey->getName()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $name
     *
     * @return bool
     */
    public function isTaskDone($name)
    {
        $this->ensureInternalTables();

        $result = Database::select(
            'COUNT(1) c',
            'plugin_migrationmoodle_task',
            [
                'where' => [
                    'name = ?' => Database::escape_string($name.'_task'),
                    'or name = ?' => Database::escape_string($name.'_script'),
                ],
            ],
            'first'
        );

        return !empty($result) && (int) $result['c'] > 0;
    }
}
