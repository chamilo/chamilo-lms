<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

/*
 * Standalone script (run by PluginDdlScenarioTrait in a child process, in the "test" environment, outside PHPUnit and
 * outside the DAMA transaction): runs one DDL scenario of a plugin installer / updater / uninstaller, which cannot
 * run inside a test (DDL breaks the DAMA savepoint), and prints its outcome as JSON: the schema of the tables
 * involved (see snapshot()) plus whatever the scenario observed.
 *
 * Usage: php PluginDdlScenario.php <scenario>
 */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

$root = dirname(__DIR__, 3);

require $root.'/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
(new Dotenv())->bootEnv($root.'/.env');

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
Container::setContainer($container);
Container::setLegacyServices($container);
$session = new Session(new MockArraySessionStorage());
Container::setSession($session);
$request = Request::create('/plugin/index.php');
$request->setSession($session);
$request->setLocale('en_US');
Container::setRequest($request);

/** @var Connection $connection */
$connection = $container->get('doctrine')->getConnection();

/**
 * Every table a scenario may leave behind; dropped (children first) by the "cleanup" scenario.
 */
const PLUGIN_TABLES = [
    'sfu_post',
    'plugin_card_game',
    'plugin_notebook_teacher',
    'plugin_customcertificate',
    'gradebook_certificate_alternative',
    'c_item_property',
    'plugin_positioning_exercise',
    'plugin_user_remote_service',
];

function dropTables(Connection $connection, array $tables): void
{
    $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $table) {
        if ($connection->createSchemaManager()->tablesExist([$table])) {
            $connection->createSchemaManager()->dropTable($table);
        }
    }
    $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
}

function describeColumn(Column $column): string
{
    $type = Type::lookupName($column->getType());
    $parts = [$column->getName(), $type];
    if (null !== $column->getLength()) {
        $parts[] = 'length='.$column->getLength();
    }
    if ($column->getUnsigned()) {
        $parts[] = 'unsigned';
    }
    $parts[] = $column->getNotnull() ? 'NOT NULL' : 'NULL';
    if (null !== $column->getDefault()) {
        $parts[] = 'default='.var_export($column->getDefault(), true);
    }
    if ($column->getAutoincrement()) {
        $parts[] = 'auto_increment';
    }
    if ('' !== (string) $column->getComment()) {
        $parts[] = 'comment='.$column->getComment();
    }

    return implode(' ', $parts);
}

/**
 * Platform-neutral description of a table (columns, indexes, foreign keys) plus, on MySQL, its engine and character set.
 *
 * @return array<string, mixed>
 */
function snapshot(Connection $connection, string $tableName): array
{
    $sm = $connection->createSchemaManager();
    if (!$sm->tablesExist([$tableName])) {
        return ['exists' => false];
    }

    /** @var Table $table */
    $table = $sm->introspectTable($tableName);
    $columns = [];
    foreach ($table->getColumns() as $column) {
        $columns[] = describeColumn($column);
    }
    $indexes = [];
    foreach ($table->getIndexes() as $index) {
        $indexes[] = ($index->isPrimary() ? 'PRIMARY ' : ($index->isUnique() ? 'UNIQUE ' : 'INDEX ')).$index->getName().' ('.implode(',', $index->getColumns()).')';
    }
    sort($indexes);
    $foreignKeys = [];
    foreach ($table->getForeignKeys() as $fk) {
        $foreignKeys[] = $fk->getName().' ('.implode(',', $fk->getLocalColumns()).') -> '
            .$fk->getForeignTableName().' ('.implode(',', $fk->getForeignColumns()).') onDelete='.var_export($fk->onDelete(), true);
    }
    sort($foreignKeys);

    $options = $connection->fetchAssociative(
        'SELECT engine, table_collation FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
        [$tableName]
    );

    return [
        'exists' => true,
        'columns' => $columns,
        'indexes' => $indexes,
        'foreignKeys' => $foreignKeys,
        'engine' => $options['engine'] ?? $options['ENGINE'] ?? null,
        'charset' => explode('_', (string) ($options['table_collation'] ?? $options['TABLE_COLLATION'] ?? ''))[0],
    ];
}

function plugin(string $file): void
{
    require_once api_get_path(SYS_PLUGIN_PATH).$file;
}

$scenario = $argv[1] ?? '';
$result = [];

switch ($scenario) {
    case 'cleanup':
        dropTables($connection, PLUGIN_TABLES);

        break;

    case 'notebook_fresh':
        dropTables($connection, ['plugin_notebook_teacher']);
        plugin('NotebookTeacher/src/NotebookTeacherPlugin.php');

        require api_get_path(SYS_PLUGIN_PATH).'NotebookTeacher/database.php';
        $result['table'] = snapshot($connection, 'plugin_notebook_teacher');

        break;

    case 'notebook_update':
    case 'notebook_update_noop':
        dropTables($connection, ['plugin_notebook_teacher']);
        plugin('NotebookTeacher/src/NotebookTeacherPlugin.php');
        if ('notebook_update_noop' === $scenario) {
            require api_get_path(SYS_PLUGIN_PATH).'NotebookTeacher/database.php';
        } else {
            // The table as the pre-student_id version of the plugin created it.
            $connection->executeStatement(
                'CREATE TABLE plugin_notebook_teacher (id INT UNSIGNED AUTO_INCREMENT NOT NULL, c_id INT UNSIGNED NOT NULL, session_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, course VARCHAR(255) NOT NULL, title LONGTEXT NOT NULL, description LONGTEXT NOT NULL, creation_date DATETIME NOT NULL, update_date DATETIME NOT NULL, status INT UNSIGNED NOT NULL, INDEX IDX_NT_C_ID (c_id), PRIMARY KEY(id))'
            );
        }
        $connection->executeStatement(
            'INSERT INTO plugin_notebook_teacher (c_id, session_id, user_id, course, title, description, creation_date, update_date, status'.('notebook_update_noop' === $scenario ? ', student_id' : '').") VALUES (1, 0, 7, 'X', 't', 'd', '2030-01-02 03:04:05', '2030-01-02 03:04:05', 0".('notebook_update_noop' === $scenario ? ', 42' : '').')'
        );
        // update() renders a whole page and exits (Display::display_footer()): report from a shutdown function.
        Container::$twig = $container->get('twig');
        register_shutdown_function(static function () use ($connection): void {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $result = [
                // The page rendering fails after the schema work in the test kernel; anything about the schema would be a bug.
                'fatal' => (string) (error_get_last()['message'] ?? ''),
                'table' => snapshot($connection, 'plugin_notebook_teacher'),
                'studentIds' => array_map('intval', $connection->fetchFirstColumn('SELECT student_id FROM plugin_notebook_teacher')),
            ];
            echo "\n##JSON##".json_encode($result, \JSON_UNESCAPED_SLASHES)."\n";
        });
        ob_start();
        NotebookTeacherPlugin::create()->update();

        break;

    case 'card_game_install':
    case 'card_game_install_twice':
        dropTables($connection, ['plugin_card_game']);
        plugin('CardGame/CardGame.php');
        CardGame::create()->install();
        if ('card_game_install_twice' === $scenario) {
            $connection->executeStatement("INSERT INTO plugin_card_game (user_id, pan, access_date, parts) VALUES (5, 3, '2030-01-02', '1,2')");
            CardGame::create()->install();
            $result['rows'] = $connection->fetchAllAssociative('SELECT user_id, pan, access_date, parts FROM plugin_card_game');
        }
        $result['table'] = snapshot($connection, 'plugin_card_game');

        break;

    case 'card_game_upgrade':
        // A table left by an older install, with looser column definitions: install() must bring them to the current ones.
        dropTables($connection, ['plugin_card_game']);
        plugin('CardGame/CardGame.php');
        $connection->executeStatement(
            'CREATE TABLE plugin_card_game (id INT NOT NULL AUTO_INCREMENT, user_id BIGINT NULL, pan SMALLINT NULL, access_date DATETIME NULL, parts LONGTEXT NULL, PRIMARY KEY (id), INDEX idx_card_game_user_id (user_id), INDEX idx_card_game_access_date (access_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        CardGame::create()->install();
        $result['table'] = snapshot($connection, 'plugin_card_game');

        break;

    case 'card_game_uninstall':
        dropTables($connection, ['plugin_card_game']);
        plugin('CardGame/CardGame.php');
        CardGame::create()->install();
        $result['before'] = $connection->createSchemaManager()->tablesExist(['plugin_card_game']);
        CardGame::create()->uninstall();
        $result['after'] = $connection->createSchemaManager()->tablesExist(['plugin_card_game']);
        CardGame::create()->uninstall();
        $result['afterTwice'] = $connection->createSchemaManager()->tablesExist(['plugin_card_game']);

        break;

    case 'sfu_install':
        dropTables($connection, ['sfu_post']);
        plugin('StudentFollowUp/StudentFollowUpPlugin.php');
        StudentFollowUpPlugin::create()->install();
        $result['table'] = snapshot($connection, 'sfu_post');
        StudentFollowUpPlugin::create()->install();
        $result['tableAfterSecondInstall'] = snapshot($connection, 'sfu_post');

        break;

    case 'sfu_uninstall':
        dropTables($connection, ['sfu_post']);
        plugin('StudentFollowUp/StudentFollowUpPlugin.php');
        StudentFollowUpPlugin::create()->install();
        $result['before'] = $connection->createSchemaManager()->tablesExist(['sfu_post']);
        StudentFollowUpPlugin::create()->uninstall();
        $result['after'] = $connection->createSchemaManager()->tablesExist(['sfu_post']);
        StudentFollowUpPlugin::create()->uninstall();
        $result['afterTwice'] = $connection->createSchemaManager()->tablesExist(['sfu_post']);

        break;

    default:
        fwrite(\STDERR, "Unknown scenario $scenario\n");

        exit(1);
}

echo "\n##JSON##".json_encode($result, \JSON_UNESCAPED_SLASHES)."\n";
