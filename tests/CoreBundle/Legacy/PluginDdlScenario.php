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
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\Tools\SchemaTool;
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
    'plugin_campusconnect_remote_enrolment',
    'plugin_campusconnect_assignment',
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

/**
 * A table mapped by an entity belongs to the schema of the test database (a database created from the entities has
 * it): after a scenario dropped it, create it again so that the tests that run later still find it.
 *
 * @param string[] $tables
 */
function restoreMappedTables(object $container, array $tables): void
{
    $entityManager = $container->get('doctrine')->getManager();
    $schemaManager = $entityManager->getConnection()->createSchemaManager();
    $missing = [];
    foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
        if (in_array($metadata->getTableName(), $tables, true) && !$schemaManager->tablesExist([$metadata->getTableName()])) {
            $missing[] = $metadata;
        }
    }
    if ([] === $missing) {
        return;
    }
    // The session handler listener adds php_session to every schema it generates: it is not ours to create.
    foreach ((new SchemaTool($entityManager))->getCreateSchemaSql($missing) as $statement) {
        if (!str_contains($statement, 'php_session')) {
            $entityManager->getConnection()->executeStatement($statement);
        }
    }
}

function describeColumn(Column $column): string
{
    $type = Type::lookupName($column->getType());
    $parts = [$column->getName(), $type];
    if ($column->getLength()) {
        $parts[] = 'length='.$column->getLength();
    }
    if ($column->getUnsigned()) {
        $parts[] = 'unsigned';
    }
    $parts[] = $column->getNotnull() ? 'NOT NULL' : 'NULL';
    // MariaDB reports the implicit DEFAULT NULL of a nullable column as the string 'NULL', MySQL reports no default.
    $default = !$column->getNotnull() && 'NULL' === $column->getDefault() ? null : $column->getDefault();
    if (null !== $default) {
        $parts[] = 'default='.var_export($default, true);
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
 * A column type of information_schema as MySQL 8 reports it: MariaDB keeps the display width of an integer, MySQL 8 drops
 * it (the width changes neither the storage nor the range).
 */
function portableColumnType(string $type): string
{
    return (string) preg_replace('/\b(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', $type);
}

/**
 * A column default of information_schema as MySQL 8 reports it: MariaDB writes NULL for a column without a default and
 * quotes a string literal, MySQL 8 gives null and the bare value.
 */
function portableDefault(?string $default): ?string
{
    if (null === $default || 'NULL' === $default) {
        return null;
    }
    if (1 === preg_match("/\\A'(.*)'\\z/s", $default, $match)) {
        return str_replace("''", "'", $match[1]);
    }

    return str_ireplace('current_timestamp()', 'CURRENT_TIMESTAMP', $default);
}

/**
 * The extra of information_schema as MariaDB reports it: MySQL 8 adds DEFAULT_GENERATED to an expression default.
 */
function portableExtra(string $extra): string
{
    return trim(str_ireplace(['DEFAULT_GENERATED', 'current_timestamp()'], ['', 'CURRENT_TIMESTAMP'], $extra));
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

    // MySQL/MariaDB only: what the server stores, to compare before/after a refactoring of an installer.
    $raw = $connection->fetchAllAssociative(
        'SELECT column_name AS name, column_type AS type, is_nullable AS nullable, column_default AS dflt, extra AS extra, column_comment AS comment FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position',
        [$tableName]
    );

    return [
        'exists' => true,
        'raw' => array_map(static fn (array $c): string => implode('|', [
            $c['name'],
            portableColumnType((string) $c['type']),
            $c['nullable'],
            (string) portableDefault($c['dflt']),
            portableExtra((string) $c['extra']),
            $c['comment'],
        ]), $raw),
        'columns' => $columns,
        'indexes' => $indexes,
        'foreignKeys' => $foreignKeys,
        'engine' => $options['engine'] ?? $options['ENGINE'] ?? null,
        'collation' => $options['table_collation'] ?? $options['TABLE_COLLATION'] ?? null,
        'charset' => explode('_', (string) ($options['table_collation'] ?? $options['TABLE_COLLATION'] ?? ''))[0],
    ];
}

/**
 * @return string[]
 */
function buyCoursesTableNames(Connection $connection): array
{
    $names = $connection->fetchFirstColumn(
        "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'plugin\\_buycourses\\_%' ORDER BY table_name"
    );

    return array_map('strval', $names);
}

function buyCoursesDropTables(Connection $connection, array $tables): void
{
    dropTables($connection, array_intersect($tables, buyCoursesTableNames($connection)));
}

function buyCoursesDropAll(Connection $connection): void
{
    buyCoursesDropTables($connection, buyCoursesTableNames($connection));
}

/**
 * @return array<string, array<string, mixed>>
 */
function buyCoursesSnapshotAll(Connection $connection): array
{
    $all = [];
    foreach (buyCoursesTableNames($connection) as $name) {
        $all[$name] = snapshot($connection, $name);
    }

    return $all;
}

/**
 * Collation of every text column of the plugin tables, "table.column" => collation.
 *
 * @return array<string, string>
 */
function buyCoursesColumnCharsets(Connection $connection): array
{
    $charsets = [];
    foreach ($connection->fetchAllAssociative("SELECT table_name AS t, column_name AS c, collation_name AS cs FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name LIKE 'plugin\\_buycourses\\_%' AND character_set_name IS NOT NULL ORDER BY table_name, ordinal_position") as $row) {
        $charsets[$row['t'].'.'.$row['c']] = $row['cs'];
    }

    return $charsets;
}

/**
 * Largest index key of the plugin tables, in bytes (a character column counts its octet length, or the prefix times 4).
 */
function buyCoursesMaxIndexBytes(Connection $connection): int
{
    $rows = $connection->fetchAllAssociative("SELECT s.table_name AS t, s.index_name AS i, SUM(COALESCE(s.sub_part * 4, c.character_octet_length, 8)) AS bytes FROM information_schema.statistics s JOIN information_schema.columns c ON c.table_schema = s.table_schema AND c.table_name = s.table_name AND c.column_name = s.column_name WHERE s.table_schema = DATABASE() AND s.table_name LIKE 'plugin\\_buycourses\\_%' GROUP BY s.table_name, s.index_name");

    return (int) max(array_map(static fn (array $r): int => (int) $r['bytes'], $rows));
}

/**
 * Number of rows of the tables the installer seeds.
 *
 * @return array<string, int>
 */
function buyCoursesRowCounts(Connection $connection): array
{
    $counts = [];
    foreach (buyCoursesTableNames($connection) as $name) {
        $counts[$name] = (int) $connection->fetchOne('SELECT COUNT(*) FROM '.$name);
    }

    return $counts;
}

/**
 * The plugin installers pinned by the "installer_*" scenarios: what to load, how to create the plugin, the tables it
 * owns (dropped first), a row per table to prove an install over existing tables keeps the data, and how to
 * install / uninstall it.
 *
 * @return array<string, array<string, mixed>>
 */
function installerPlugins(): array
{
    $plain = static fn (object $p, Connection $c) => $p->install();

    return [
        'learning_calendar' => [
            'require' => ['LearningCalendar/LearningCalendarPlugin.php'],
            'create' => static fn (): object => LearningCalendarPlugin::create(),
            'tables' => ['learning_calendar', 'learning_calendar_events', 'learning_calendar_user', 'learning_calendar_control_point'],
            'seed' => [
                'learning_calendar' => ['title' => 'c', 'author_id' => 1],
                'learning_calendar_events' => ['calendar_id' => 1, 'start_date' => '2030-01-02', 'end_date' => '2030-01-03', 'type' => 1],
                'learning_calendar_user' => ['user_id' => 1, 'calendar_id' => 1],
                'learning_calendar_control_point' => ['user_id' => 1, 'control_date' => '2030-01-02', 'control_value' => 1, 'created_at' => '2030-01-02 00:00:00', 'updated_at' => '2030-01-02 00:00:00'],
            ],
            'install' => $plain,
            'uninstall' => static fn (object $p, Connection $c) => $p->uninstall(),
        ],
        'course_legal' => [
            'require' => ['CourseLegal/CourseLegalPlugin.php'],
            'create' => static fn (): object => CourseLegalPlugin::create(),
            'tables' => ['session_rel_course_legal', 'session_rel_course_rel_user_legal'],
            'seed' => [
                'session_rel_course_legal' => ['c_id' => 1, 'session_id' => 0, 'content' => 'x', 'filename' => 'f'],
                'session_rel_course_rel_user_legal' => ['user_id' => 1, 'c_id' => 1, 'session_id' => 0],
            ],
            'install' => $plain,
            'uninstall' => static fn (object $p, Connection $c) => $p->uninstall(),
        ],
        'justification' => [
            'require' => ['Justification/Justification.php'],
            'create' => static fn (): object => Justification::create(),
            'tables' => ['justification_document', 'justification_document_rel_users'],
            'seed' => [
                'justification_document' => ['code' => 'c', 'title' => 't', 'validity_duration' => 1, 'comment' => '', 'date_manual_on' => 0],
                'justification_document_rel_users' => ['justification_document_id' => 1, 'file_path' => 'p', 'user_id' => 1, 'date_validity' => '2030-01-02'],
            ],
            'install' => $plain,
            'uninstall' => static fn (object $p, Connection $c) => $p->uninstall(),
        ],
        'dictionary' => [
            'require' => ['Dictionary/DictionaryPlugin.php'],
            'create' => static fn (): object => DictionaryPlugin::create(),
            'tables' => ['plugin_dictionary'],
            'seed' => ['plugin_dictionary' => ['term' => 't', 'definition' => 'd']],
            'install' => $plain,
            'uninstall' => static fn (object $p, Connection $c) => $p->uninstall(),
        ],
        'pens' => [
            'require' => ['Pens/lib/PENSPlugin.php'],
            'create' => static fn (): object => PENSPlugin::create(),
            'tables' => ['plugin_pens'],
            'seed' => ['plugin_pens' => ['pens_version' => '1', 'package_type' => 't', 'package_type_version' => '1', 'package_format' => 'f', 'package_id' => 'p', 'client' => 'c', 'package_name' => 'n', 'created_at' => '2030-01-02 00:00:00']],
            'install' => $plain,
            'uninstall' => static fn (object $p, Connection $c) => $p->uninstall(),
        ],
        'redirection' => [
            'require' => ['Redirection/RedirectionPlugin.php'],
            'create' => static fn (): object => RedirectionPlugin::create(),
            'tables' => ['plugin_redirection'],
            'seed' => ['plugin_redirection' => ['user_id' => 5, 'url' => 'u']],
            'install' => $plain,
            'uninstall' => static fn (object $p, Connection $c) => $p->uninstall(),
        ],
        'tour' => [
            'require' => ['Tour/config.php', 'Tour/src/tour_plugin.class.php'],
            'create' => static fn (): object => Tour::create(),
            'tables' => ['plugin_tour_log'],
            'seed' => ['plugin_tour_log' => ['page_class' => 'p', 'user_id' => 1, 'visualization_datetime' => '2030-01-02 00:00:00']],
            'install' => $plain,
            'uninstall' => static fn (object $p, Connection $c) => $p->uninstall(),
        ],
        'migration_moodle' => [
            'require' => ['MigrationMoodle/src/MigrationMoodlePlugin.php'],
            'create' => static fn (): object => MigrationMoodlePlugin::create(),
            'tables' => ['plugin_migrationmoodle_item', 'plugin_migrationmoodle_task'],
            'seed' => [
                'plugin_migrationmoodle_task' => ['name' => 't'],
                'plugin_migrationmoodle_item' => ['task_id' => 1, 'hash' => 'h', 'extracted_id' => 1, 'loaded_id' => 1],
            ],
            'install' => static fn (object $p, Connection $c) => $p->ensureInternalTables(),
            'uninstall' => static fn (object $p, Connection $c) => method_exists($p, 'dropInternalTables') ? $p->dropInternalTables() : dropTables($c, ['plugin_migrationmoodle_item', 'plugin_migrationmoodle_task']),
        ],
        'migration_moodle_missing_fk' => [
            'require' => ['MigrationMoodle/src/MigrationMoodlePlugin.php'],
            'create' => static fn (): object => MigrationMoodlePlugin::create(),
            'tables' => ['plugin_migrationmoodle_item', 'plugin_migrationmoodle_task'],
            'prepare' => static function (object $p, Connection $c): void {
                // Tables of an install made before the foreign key existed.
                $c->executeStatement('CREATE TABLE plugin_migrationmoodle_task (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8 COLLATE utf8_unicode_ci ENGINE = InnoDB');
                $c->executeStatement('CREATE TABLE plugin_migrationmoodle_item (id INT AUTO_INCREMENT NOT NULL, task_id INT NOT NULL, hash VARCHAR(255) NOT NULL, extracted_id INT NOT NULL, loaded_id INT NOT NULL, INDEX IDX_HASH (hash), INDEX IDX_EXTRACTED_LOADED (extracted_id, loaded_id), INDEX IDX_LOADED (loaded_id), INDEX IDX_TASK (task_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8 COLLATE utf8_unicode_ci ENGINE = InnoDB');
            },
            'seed' => [
                'plugin_migrationmoodle_task' => ['name' => 't'],
                'plugin_migrationmoodle_item' => ['task_id' => 1, 'hash' => 'h', 'extracted_id' => 1, 'loaded_id' => 1],
            ],
            'install' => static fn (object $p, Connection $c) => method_exists($p, 'installInternalTables') ? $p->installInternalTables() : $p->ensureInternalTables(),
            'uninstall' => static fn (object $p, Connection $c) => dropTables($c, ['plugin_migrationmoodle_item', 'plugin_migrationmoodle_task']),
        ],
        'embed_registry' => [
            'require' => ['EmbedRegistry/EmbedRegistryPlugin.php'],
            'create' => static fn (): object => EmbedRegistryPlugin::create(),
            'tables' => ['plugin_embed_registry_shortcut'],
            'prepare' => static function (object $p, Connection $c): void {
                // ensureSchema() hands the creation of the embed table to the ORM schema tool: stand one in, only the shortcut table is of interest.
                $c->executeStatement('DROP TABLE IF EXISTS plugin_embed_registry_embed');
                $c->executeStatement('CREATE TABLE plugin_embed_registry_embed (id INT NOT NULL)');
            },
            'cleanup' => static function (Connection $c): void {
                $c->executeStatement('DROP TABLE IF EXISTS plugin_embed_registry_embed');
            },
            'seed' => ['plugin_embed_registry_shortcut' => ['course_id' => 1, 'shortcut_id' => 1]],
            'install' => static fn (object $p, Connection $c) => $p->ensureSchema(),
            'uninstall' => static fn (object $p, Connection $c) => $p->uninstall(),
        ],
        'cstudio' => [
            'require' => ['CStudio/teachdoc_hub.php'],
            'create' => static fn (): object => teachdoc_hub::create(),
            'tables' => ['plugin_oel_tools_teachdoc', 'plugin_oel_tools_token'],
            'seed' => [
                'plugin_oel_tools_teachdoc' => ['title' => 't', 'colors' => 'c', 'quizztheme' => 'q', 'local_folder' => 'f', 'date_create' => 'd', 'base_html' => '', 'base_css' => '', 'gpscomps' => '', 'gpsstyle' => '', 'options' => ''],
                'plugin_oel_tools_token' => ['id_user' => 1, 'token' => 't'],
            ],
            'install' => $plain,
            // The plugin keeps its tables on uninstall (the DROP is commented out in the plugin).
            'uninstall' => static fn (object $p, Connection $c) => $p->uninstall(),
        ],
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
        foreach (installerPlugins() as $installer) {
            dropTables($connection, $installer['tables']);
        }
        dropTables($connection, ['plugin_oel_tools_logs']);
        $dropped = array_merge(PLUGIN_TABLES, ['plugin_oel_tools_logs']);
        foreach (installerPlugins() as $installer) {
            $dropped = array_merge($dropped, $installer['tables']);
        }
        restoreMappedTables($container, $dropped);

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

    case 'custom_certificate_uninstall':
        dropTables($connection, ['plugin_customcertificate']);
        plugin('CustomCertificate/src/CustomCertificatePlugin.php');

        require api_get_path(SYS_PLUGIN_PATH).'CustomCertificate/database.php';
        $result['before'] = $connection->createSchemaManager()->tablesExist(['plugin_customcertificate']);
        CustomCertificatePlugin::create()->uninstall();
        $result['after'] = $connection->createSchemaManager()->tablesExist(['plugin_customcertificate']);
        CustomCertificatePlugin::create()->uninstall();
        $result['afterTwice'] = $connection->createSchemaManager()->tablesExist(['plugin_customcertificate']);

        break;

    case 'custom_certificate_install_twice':
        dropTables($connection, ['plugin_customcertificate']);
        plugin('CustomCertificate/src/CustomCertificatePlugin.php');

        require api_get_path(SYS_PLUGIN_PATH).'CustomCertificate/database.php';
        $result['secondInstallError'] = null;

        try {
            require api_get_path(SYS_PLUGIN_PATH).'CustomCertificate/database.php';
        } catch (Throwable $e) {
            $result['secondInstallError'] = $e->getMessage();
        }
        $result['tableExists'] = $connection->createSchemaManager()->tablesExist(['plugin_customcertificate']);

        break;

    case 'custom_certificate_update':
    case 'custom_certificate_update_without_legacy_table':
        dropTables($connection, ['plugin_customcertificate', 'gradebook_certificate_alternative']);
        plugin('CustomCertificate/src/CustomCertificatePlugin.php');

        require api_get_path(SYS_PLUGIN_PATH).'CustomCertificate/database.php';
        if ('custom_certificate_update' === $scenario) {
            $text = ['content_course', 'contents', 'place', 'day', 'month', 'year', 'logo_left', 'logo_center', 'logo_right', 'seal', 'signature1', 'signature2', 'signature3', 'signature4', 'signature_text1', 'signature_text2', 'signature_text3', 'signature_text4', 'background'];
            $legacy = new Table('gradebook_certificate_alternative');
            $legacy->addColumn('id', 'integer', ['autoincrement' => true]);
            foreach (['c_id', 'session_id', 'contents_type', 'date_change', 'type_date_expediction', 'margin', 'certificate_default'] as $column) {
                $legacy->addColumn($column, 'integer', ['default' => 0]);
            }
            $legacy->addColumn('date_start', 'datetime', ['notnull' => false]);
            $legacy->addColumn('date_end', 'datetime', ['notnull' => false]);
            foreach ($text as $column) {
                $legacy->addColumn($column, 'text', ['notnull' => false]);
            }
            $legacy->setPrimaryKey(['id']);
            $connection->createSchemaManager()->createTable($legacy);
            $connection->insert('gradebook_certificate_alternative', [
                'c_id' => 5, 'session_id' => 6, 'contents_type' => 2, 'date_change' => 1, 'type_date_expediction' => 3, 'margin' => 11,
                'certificate_default' => 0, 'date_start' => '2030-01-02 00:00:00', 'date_end' => '2030-02-03 00:00:00',
                'content_course' => 'course text', 'contents' => 'body', 'place' => 'Paris', 'day' => '4', 'month' => '5', 'year' => '2031',
                'logo_left' => '', 'logo_center' => '', 'logo_right' => '', 'seal' => '', 'signature1' => '', 'signature2' => '', 'signature3' => '', 'signature4' => '',
                'signature_text1' => 'sig', 'signature_text2' => '', 'signature_text3' => '', 'signature_text4' => '', 'background' => '',
            ]);
            $connection->insert('gradebook_certificate_alternative', [
                'c_id' => 7, 'session_id' => 0, 'contents_type' => 0, 'date_change' => 0, 'type_date_expediction' => 0, 'margin' => 22,
                'certificate_default' => 1, 'date_start' => '2030-03-04 00:00:00', 'date_end' => '2030-04-05 00:00:00',
                'content_course' => 'default text', 'contents' => '', 'place' => 'Lima', 'day' => null, 'month' => null, 'year' => null,
                'logo_left' => '', 'logo_center' => '', 'logo_right' => '', 'seal' => '', 'signature1' => '', 'signature2' => '', 'signature3' => '', 'signature4' => '',
                'signature_text1' => '', 'signature_text2' => '', 'signature_text3' => '', 'signature_text4' => '', 'background' => '',
            ]);
        }
        ob_start();
        CustomCertificatePlugin::create()->update();
        $result['output'] = trim(strip_tags((string) ob_get_clean()));
        $result['legacyTableLeft'] = $connection->createSchemaManager()->tablesExist(['gradebook_certificate_alternative']);
        $result['rows'] = $connection->fetchAllAssociative(
            'SELECT c_id, session_id, content_course, contents_type, contents, date_change, date_start, date_end, place, type_date_expediction, day, month, year, signature_text1, margin_left, margin_right, certificate_default FROM plugin_customcertificate ORDER BY id'
        );

        break;

    case 'legacy_item_property_drop':
        dropTables($connection, ['c_item_property']);

        break;

    case 'legacy_item_property_create':
        dropTables($connection, ['c_item_property']);
        $legacy = new Table('c_item_property');
        $legacy->addColumn('iid', 'integer', ['autoincrement' => true]);
        $legacy->addColumn('tool', 'string', ['length' => 100]);
        $legacy->addColumn('ref', 'integer');
        $legacy->addColumn('visibility', 'smallint');
        $legacy->addColumn('session_id', 'integer', ['notnull' => false]);
        $legacy->setPrimaryKey(['iid']);
        $connection->createSchemaManager()->createTable($legacy);

        break;

    case 'positioning_old_ddl':
        // The table as the installer of the plugin created it before it used the schema API.
        dropTables($connection, ['plugin_positioning_exercise']);
        $connection->executeStatement(
            'CREATE TABLE plugin_positioning_exercise (id INT unsigned NOT NULL auto_increment PRIMARY KEY, exercise_id INT unsigned NOT NULL, c_id INT unsigned NOT NULL, session_id INT unsigned DEFAULT NULL, is_initial TINYINT(1) NOT NULL, is_final TINYINT(1) NOT NULL)'
        );
        $result['table'] = snapshot($connection, 'plugin_positioning_exercise');

        break;

    case 'positioning_create':
        dropTables($connection, ['plugin_positioning_exercise']);
        plugin('Positioning/src/Positioning.php');
        Positioning::create()->createTable();
        $result['table'] = snapshot($connection, 'plugin_positioning_exercise');
        $connection->executeStatement('INSERT INTO plugin_positioning_exercise (exercise_id, c_id, session_id, is_initial, is_final) VALUES (1, 2, NULL, 1, 0)');
        Positioning::create()->createTable();
        $result['rows'] = $connection->fetchAllAssociative('SELECT exercise_id, c_id, session_id, is_initial, is_final FROM plugin_positioning_exercise');

        break;

    case 'positioning_create_over_old_ddl':
        dropTables($connection, ['plugin_positioning_exercise']);
        plugin('Positioning/src/Positioning.php');
        $connection->executeStatement(
            'CREATE TABLE plugin_positioning_exercise (id INT unsigned NOT NULL auto_increment PRIMARY KEY, exercise_id INT unsigned NOT NULL, c_id INT unsigned NOT NULL, session_id INT unsigned DEFAULT NULL, is_initial TINYINT(1) NOT NULL, is_final TINYINT(1) NOT NULL)'
        );
        $connection->executeStatement('INSERT INTO plugin_positioning_exercise (exercise_id, c_id, session_id, is_initial, is_final) VALUES (1, 2, NULL, 1, 0)');
        $before = snapshot($connection, 'plugin_positioning_exercise');
        Positioning::create()->createTable();
        $result['unchanged'] = $before === snapshot($connection, 'plugin_positioning_exercise');
        $result['rows'] = (int) $connection->fetchOne('SELECT COUNT(*) FROM plugin_positioning_exercise');

        break;

    case 'positioning_uninstall':
        dropTables($connection, ['plugin_positioning_exercise']);
        plugin('Positioning/src/Positioning.php');
        Positioning::create()->createTable();
        $result['before'] = $connection->createSchemaManager()->tablesExist(['plugin_positioning_exercise']);
        Positioning::create()->uninstall();
        $result['after'] = $connection->createSchemaManager()->tablesExist(['plugin_positioning_exercise']);
        Positioning::create()->uninstall();
        $result['afterTwice'] = $connection->createSchemaManager()->tablesExist(['plugin_positioning_exercise']);

        break;

    case 'user_remote_service_install':
        dropTables($connection, ['plugin_user_remote_service']);
        plugin('UserRemoteService/src/user_remote_service_plugin.class.php');
        UserRemoteServicePlugin::create()->install();
        $result['table'] = snapshot($connection, 'plugin_user_remote_service');
        $connection->executeStatement("INSERT INTO plugin_user_remote_service (title, url, roles) VALUES ('t', 'u', NULL)");
        UserRemoteServicePlugin::create()->install();
        $result['rows'] = (int) $connection->fetchOne('SELECT COUNT(*) FROM plugin_user_remote_service');
        $result['tableAfterSecondInstall'] = snapshot($connection, 'plugin_user_remote_service');

        break;

    case 'user_remote_service_uninstall':
        dropTables($connection, ['plugin_user_remote_service']);
        plugin('UserRemoteService/src/user_remote_service_plugin.class.php');
        UserRemoteServicePlugin::create()->install();
        $result['before'] = $connection->createSchemaManager()->tablesExist(['plugin_user_remote_service']);
        UserRemoteServicePlugin::create()->uninstall();
        $result['after'] = $connection->createSchemaManager()->tablesExist(['plugin_user_remote_service']);
        UserRemoteServicePlugin::create()->uninstall();
        $result['afterTwice'] = $connection->createSchemaManager()->tablesExist(['plugin_user_remote_service']);

        break;

    case 'exercise_signature_storage':
        // The signature is stored in extra_field_values.field_value, which must hold a whole data URL: bring it back to
        // the type the plugin wants from a shorter one, then put the schema back exactly as it was.
        plugin('ExerciseSignature/lib/ExerciseSignature.php');
        $rawType = static function () use ($connection): array {
            $column = $connection->fetchAssociative(
                "SELECT column_type AS type, is_nullable AS nullable, column_default AS dflt, column_comment AS comment FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'extra_field_values' AND column_name = 'field_value'"
            );
            $column['dflt'] = portableDefault($column['dflt']);

            return $column;
        };
        $result['original'] = $rawType();
        $ensure = new ReflectionMethod(ExerciseSignaturePlugin::class, 'ensureSignatureStorageCanHoldDataUrl');
        $ensure->setAccessible(true);

        try {
            $connection->executeStatement('ALTER TABLE extra_field_values MODIFY field_value TEXT NOT NULL');
            $result['short'] = $rawType();
            $ensure->invoke(new ExerciseSignaturePlugin());
            $result['afterShort'] = $rawType();
            $ensure->invoke(new ExerciseSignaturePlugin());
            $result['afterTwice'] = $rawType();
        } finally {
            $connection->executeStatement('ALTER TABLE extra_field_values MODIFY field_value LONGTEXT NULL');
        }
        $result['restored'] = $rawType();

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

    case 'buycourses_install':
    case 'buycourses_install_twice':
        // A fresh install (database.php, then update()): every plugin table, then the same again.
        buyCoursesDropAll($connection);
        plugin('BuyCourses/src/buy_course_plugin.class.php');
        (new BuyCoursesPlugin())->install();
        $result['tables'] = buyCoursesSnapshotAll($connection);
        $result['rows'] = buyCoursesRowCounts($connection);
        if ('buycourses_install_twice' === $scenario) {
            (new BuyCoursesPlugin())->install();
            $result['tablesAfterSecondInstall'] = buyCoursesSnapshotAll($connection);
            $result['rowsAfterSecondInstall'] = buyCoursesRowCounts($connection);
        }

        break;

    case 'buycourses_update_recreates_tables':
        // update() creates the tables that database.php does not create (invoices, Redsys, subscriptions, benefits,
        // reminders...): drop them from a fresh install and let update() recreate them.
        buyCoursesDropAll($connection);
        plugin('BuyCourses/src/buy_course_plugin.class.php');
        (new BuyCoursesPlugin())->install();
        buyCoursesDropTables($connection, [
            'plugin_buycourses_invoices', 'plugin_buycourses_coupon_rel_item',
            'plugin_buycourses_coupon_rel_service', 'plugin_buycourses_subscription', 'plugin_buycourses_subscription_period',
            'plugin_buycourses_coupon_rel_sale', 'plugin_buycourses_coupon_rel_subscription_sale', 'plugin_buycourses_stripe_account',
            'plugin_buycourses_btcpay_account', 'plugin_buycourses_cecabank_account', 'plugin_buycourses_audit',
            'plugin_buycourses_service_rel_extra_field', 'plugin_buycourses_frozen_enrollment', 'plugin_buycourses_subscription_course',
            'plugin_buycourses_reminder', 'plugin_buycourses_reminder_rel_item', 'plugin_buycourses_reminder_sent',
        ]);
        $result['droppedFirst'] = array_values(array_filter(buyCoursesTableNames($connection), static fn (string $t): bool => 'plugin_buycourses_audit' === $t));
        (new BuyCoursesPlugin())->update();
        $result['tables'] = buyCoursesSnapshotAll($connection);
        $result['rows'] = buyCoursesRowCounts($connection);

        break;

    case 'buycourses_update_recreates_redsys':
        // update() seeds the Redsys account when it has had to create the table: with the server in strict mode, the
        // NOT NULL columns without default must be given a value.
        buyCoursesDropAll($connection);
        plugin('BuyCourses/src/buy_course_plugin.class.php');
        (new BuyCoursesPlugin())->install();
        buyCoursesDropTables($connection, ['plugin_buycourses_tpvredsys_account']);
        $result['sqlMode'] = (string) $connection->fetchOne('SELECT @@SESSION.sql_mode');

        try {
            (new BuyCoursesPlugin())->update();
            $result['error'] = null;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }
        $result['rows'] = $connection->createSchemaManager()->tablesExist(['plugin_buycourses_tpvredsys_account'])
            ? $connection->fetchAllAssociative('SELECT merchantcode, terminal, currency, kc, url_redsys, url_redsys_sandbox, sandbox FROM plugin_buycourses_tpvredsys_account')
            : null;

        break;

    case 'buycourses_upgrade_utf8mb3':
        // An install made before the plugin tables were created in utf8mb4: every table is utf8 (utf8mb3), data included.
        buyCoursesDropAll($connection);
        plugin('BuyCourses/src/buy_course_plugin.class.php');
        (new BuyCoursesPlugin())->install();
        (new BuyCoursesPlugin())->ensureRecurringIpnLogTable();
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (buyCoursesTableNames($connection) as $name) {
            $connection->executeStatement('ALTER TABLE '.$name.' CONVERT TO CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        $connection->insert('plugin_buycourses_coupon', ['code' => 'ÉTÉ-ñ', 'discount_type' => 1, 'discount_amount' => '7.50', 'valid_start' => '2030-01-02 03:04:05', 'valid_end' => '2030-02-02 03:04:05', 'delivered' => 0, 'active' => 1]);
        $connection->insert('plugin_buycourses_reminder', ['days_after' => 3, 'subject' => 'Rappel été', 'body' => 'Corps ñ', 'created_at' => '2030-01-02 03:04:05', 'updated_at' => '2030-01-02 03:04:05']);
        $result['before'] = buyCoursesSnapshotAll($connection);
        $result['charsetsBefore'] = buyCoursesColumnCharsets($connection);

        (new BuyCoursesPlugin())->update();
        $result['tables'] = buyCoursesSnapshotAll($connection);
        $result['charsetsAfter'] = buyCoursesColumnCharsets($connection);
        $result['rows'] = $connection->fetchAllAssociative('SELECT code FROM plugin_buycourses_coupon');
        $result['reminders'] = $connection->fetchAllAssociative('SELECT subject, body FROM plugin_buycourses_reminder');
        // 4-byte characters are accepted now (and, in a column added later, would inherit the table default).
        $connection->insert('plugin_buycourses_coupon', ['code' => 'PROMO-😀', 'discount_type' => 1, 'discount_amount' => '1.00', 'valid_start' => '2030-01-02 03:04:05', 'valid_end' => '2030-02-02 03:04:05', 'delivered' => 0, 'active' => 1]);
        $result['emoji'] = $connection->fetchOne("SELECT code FROM plugin_buycourses_coupon WHERE code LIKE 'PROMO%'");
        $result['maxIndexBytes'] = buyCoursesMaxIndexBytes($connection);

        // A second run has nothing left to convert: the server sees no ALTER TABLE at all (counted by the connection).
        // SHOW STATUS works on MariaDB and MySQL 8, which has no information_schema.SESSION_STATUS.
        $alterCount = static fn (): int => (int) ($connection->fetchNumeric("SHOW SESSION STATUS LIKE 'Com_alter_table'")[1] ?? 0);
        $alterBefore = $alterCount();
        $result['tablesBeforeSecondRun'] = $result['tables'];
        (new BuyCoursesPlugin())->update();
        $result['alterStatementsInSecondRun'] = $alterCount() - $alterBefore;
        $result['tablesAfterSecondRun'] = buyCoursesSnapshotAll($connection);

        break;

    case 'buycourses_upgrade_missing_columns':
    case 'buycourses_upgrade_legacy_types':
    case 'buycourses_upgrade_noop':
        // An install of an older version: the columns, indexes and types that update() brought later are taken away
        // (or put back to their old definition) from a fresh install, then update() must restore the current schema.
        buyCoursesDropAll($connection);
        plugin('BuyCourses/src/buy_course_plugin.class.php');
        (new BuyCoursesPlugin())->install();
        $result['fresh'] = buyCoursesSnapshotAll($connection);
        if ('buycourses_upgrade_missing_columns' === $scenario) {
            $dropColumns = [
                'plugin_buycourses_global_config' => ['sale_email', 'global_tax_perc', 'tax_applies_to', 'tax_name', 'seller_name', 'seller_id', 'seller_address', 'seller_email', 'next_number_invoice', 'invoice_series', 'info_email_extra', 'seller_country', 'seller_postcode', 'seller_vat_number', 'seller_vat_registered', 'seller_annual_eu_tbe_turnover', 'vat_geoip_provider', 'vat_maxmind_account_id', 'vat_maxmind_license_key', 'purchase_reminders_enabled_at', 'purchase_reminders_last_run_at'],
                'plugin_buycourses_item' => ['tax_perc'],
                'plugin_buycourses_services' => ['tax_perc', 'renewable', 'total_charges', 'allow_trial', 'trial_period', 'trial_frequency', 'trial_total_charges', 'max_subscribers', 'subscription_behavior_json', 'stripe_price_id', 'display_on_course_creation_page', 'ai_course_features_json', 'upsale_from_id', 'active'],
                'plugin_buycourses_sale' => ['price_without_tax', 'tax_perc', 'tax_amount', 'invoice', 'price_without_discount', 'discount_amount', 'buyer_country', 'buyer_postcode', 'buyer_ip', 'buyer_ip_country', 'buyer_vat_number', 'buyer_vat_valid', 'buyer_business_name', 'buyer_business_address', 'vat_treatment', 'vat_rate', 'vat_evidence_json'],
                'plugin_buycourses_service_sale' => ['price_without_tax', 'tax_perc', 'tax_amount', 'invoice', 'price_without_discount', 'discount_amount', 'trial', 'recurring_payment', 'recurring_profile_id', 'next_charge_date', 'cancelled_at', 'recurring_gateway', 'gateway_customer_id', 'gateway_checkout_session_id', 'gateway_subscription_id', 'gateway_last_event_id', 'gateway_transaction_id', 'upgrade_from_sale_id', 'upgrade_credit_amount', 'recurring_amount', 'upgraded_to_sale_id', 'upgrade_completed_at', 'buyer_country', 'buyer_postcode', 'buyer_ip', 'buyer_ip_country', 'buyer_vat_number', 'buyer_vat_valid', 'buyer_business_name', 'buyer_business_address', 'vat_treatment', 'vat_rate', 'vat_evidence_json'],
                'plugin_buycourses_subscription_rel_sale' => ['buyer_country', 'buyer_postcode', 'buyer_ip', 'buyer_ip_country', 'buyer_vat_number', 'buyer_vat_valid', 'buyer_business_name', 'buyer_business_address', 'vat_treatment', 'vat_rate', 'vat_evidence_json'],
                'plugin_buycourses_coupon' => ['times_applied', 'restricted_user_id', 'restricted_sale_kind', 'restricted_sale_id'],
                'plugin_buycourses_coupon_rel_service_sale' => ['applied_count'],
                'plugin_buycourses_service_rel_extra_field' => ['granted_value'],
            ];
            $existing = static fn (string $t, string $c): bool => (bool) $connection->fetchOne('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, $c]);
            if ($connection->fetchOne("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'plugin_buycourses_coupon' AND index_name = 'idx_buycourses_coupon_restricted_sale'")) {
                $connection->executeStatement('ALTER TABLE plugin_buycourses_coupon DROP INDEX idx_buycourses_coupon_restricted_sale');
            }
            $result['dropped'] = [];
            foreach ($dropColumns as $table => $columns) {
                foreach ($columns as $column) {
                    if ($existing($table, $column)) {
                        $connection->executeStatement("ALTER TABLE $table DROP COLUMN $column");
                        $result['dropped'][] = $table.'.'.$column;
                    }
                }
            }
        } elseif ('buycourses_upgrade_legacy_types' === $scenario) {
            foreach ([
                'ALTER TABLE plugin_buycourses_item MODIFY tax_perc INT UNSIGNED NOT NULL',
                'ALTER TABLE plugin_buycourses_services MODIFY tax_perc INT UNSIGNED NOT NULL',
                'ALTER TABLE plugin_buycourses_subscription MODIFY tax_perc INT UNSIGNED NOT NULL',
                'ALTER TABLE plugin_buycourses_subscription MODIFY price DECIMAL(10,0) NOT NULL',
                'ALTER TABLE plugin_buycourses_subscription_rel_sale MODIFY price DECIMAL(10,0) NOT NULL',
                'ALTER TABLE plugin_buycourses_subscription_rel_sale MODIFY price_without_tax DECIMAL(10,0) NULL',
                'ALTER TABLE plugin_buycourses_subscription_rel_sale MODIFY tax_amount DECIMAL(10,0) NULL',
                'ALTER TABLE plugin_buycourses_subscription_rel_sale MODIFY price_without_discount DECIMAL(10,0) NOT NULL',
                'ALTER TABLE plugin_buycourses_subscription_rel_sale MODIFY discount_amount DECIMAL(10,0) NOT NULL',
                'ALTER TABLE plugin_buycourses_coupon MODIFY discount_amount INT NOT NULL',
                'ALTER TABLE plugin_buycourses_currency MODIFY iso_code VARCHAR(4) NULL',
                'ALTER TABLE plugin_buycourses_coupon MODIFY delivered VARCHAR(255) NOT NULL',
            ] as $statement) {
                $connection->executeStatement($statement);
            }
            // The coupons of an old install: a counter, and a value that is not a number.
            foreach (['3', 'x'] as $i => $delivered) {
                $connection->insert('plugin_buycourses_coupon', ['code' => 'OLD'.$i, 'discount_type' => 1, 'discount_amount' => '1.00', 'valid_start' => '2030-01-02 03:04:05', 'valid_end' => '2030-02-02 03:04:05', 'delivered' => $delivered, 'active' => 1]);
            }
        }
        $result['before'] = buyCoursesSnapshotAll($connection);
        (new BuyCoursesPlugin())->update();
        $result['tables'] = buyCoursesSnapshotAll($connection);
        $result['rows'] = buyCoursesRowCounts($connection);
        $result['delivered'] = $connection->fetchAllKeyValue("SELECT code, delivered FROM plugin_buycourses_coupon WHERE code LIKE 'OLD%'");

        break;

    case 'buycourses_install_over_old_global_config':
        // An install that predates info_email_extra: database.php adds it (nullable), before update() looks for it.
        buyCoursesDropAll($connection);
        plugin('BuyCourses/src/buy_course_plugin.class.php');
        (new BuyCoursesPlugin())->install();
        $connection->executeStatement('ALTER TABLE plugin_buycourses_global_config DROP COLUMN info_email_extra');

        // install() requires the script once per process: run it again by hand, then update() as install() does.
        $bc = new BuyCoursesPlugin();
        (function (): void {
            require api_get_path(SYS_PLUGIN_PATH).'BuyCourses/database.php';
        })->call($bc);
        $bc->update();
        $result['table'] = snapshot($connection, 'plugin_buycourses_global_config');

        break;

    case 'buycourses_recurring_ipn_log':
        // The log table of paypal_recurring_ipn.php: the statement it used to run, then the plugin method that replaces it.
        buyCoursesDropTables($connection, ['plugin_buycourses_recurring_ipn_log']);
        plugin('BuyCourses/src/buy_course_plugin.class.php');
        $connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS plugin_buycourses_recurring_ipn_log (id INT AUTO_INCREMENT PRIMARY KEY, event_key VARCHAR(128) NOT NULL, profile_id VARCHAR(255) NOT NULL, txn_id VARCHAR(255) DEFAULT NULL, txn_type VARCHAR(128) DEFAULT NULL, payment_status VARCHAR(64) DEFAULT NULL, raw_payload LONGTEXT NOT NULL, processed_at DATETIME NOT NULL, UNIQUE KEY uniq_event_key (event_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $result['old'] = snapshot($connection, 'plugin_buycourses_recurring_ipn_log');
        buyCoursesDropTables($connection, ['plugin_buycourses_recurring_ipn_log']);
        (new BuyCoursesPlugin())->ensureRecurringIpnLogTable();
        $result['new'] = snapshot($connection, 'plugin_buycourses_recurring_ipn_log');
        $connection->insert('plugin_buycourses_recurring_ipn_log', ['event_key' => 'k', 'profile_id' => 'p', 'raw_payload' => '{}', 'processed_at' => '2030-01-02 03:04:05']);
        (new BuyCoursesPlugin())->ensureRecurringIpnLogTable();
        $result['rows'] = (int) $connection->fetchOne('SELECT COUNT(*) FROM plugin_buycourses_recurring_ipn_log');
        buyCoursesDropTables($connection, ['plugin_buycourses_recurring_ipn_log']);

        break;

    case 'buycourses_uninstall':
        buyCoursesDropAll($connection);
        plugin('BuyCourses/src/buy_course_plugin.class.php');
        (new BuyCoursesPlugin())->install();
        // The IPN endpoint creates this table on its first call: install() does not.
        (new BuyCoursesPlugin())->ensureRecurringIpnLogTable();
        $result['before'] = buyCoursesTableNames($connection);
        (new BuyCoursesPlugin())->uninstall();
        $result['after'] = buyCoursesTableNames($connection);
        (new BuyCoursesPlugin())->uninstall();
        $result['afterTwice'] = buyCoursesTableNames($connection);

        break;

    case 'buycourses_has_plugin_table':
        buyCoursesDropAll($connection);
        plugin('BuyCourses/src/buy_course_plugin.class.php');
        $has = new ReflectionMethod(BuyCoursesPlugin::class, 'hasPluginTable');
        $has->setAccessible(true);
        $cache = new ReflectionProperty(BuyCoursesPlugin::class, 'tableExists');
        $plugin = new BuyCoursesPlugin();
        $result['missing'] = $has->invoke($plugin, 'plugin_buycourses_audit');
        // The answer is remembered for the process: a table created afterwards is only seen once the cache is reset.
        $connection->executeStatement('CREATE TABLE plugin_buycourses_audit (id INT NOT NULL)');
        $result['createdButCached'] = $has->invoke($plugin, 'plugin_buycourses_audit');
        $cache->setValue(null, []);
        $result['createdAfterReset'] = $has->invoke($plugin, 'plugin_buycourses_audit');
        // "_" is a LIKE wildcard in the old SHOW TABLES LIKE: a name that only matches as a pattern must not count.
        $connection->executeStatement('CREATE TABLE plugin_buycourses_audi_ (id INT NOT NULL)');
        $cache->setValue(null, []);
        $connection->executeStatement('DROP TABLE plugin_buycourses_audit');
        $result['wildcardNeighbour'] = $has->invoke($plugin, 'plugin_buycourses_audit');
        $connection->executeStatement('DROP TABLE plugin_buycourses_audi_');
        // A table the plugin creates itself is seen at once, even when the probe had answered "no" before.
        $plugin->install();
        buyCoursesDropTables($connection, ['plugin_buycourses_reminder', 'plugin_buycourses_reminder_rel_item', 'plugin_buycourses_reminder_sent']);
        $cache->setValue(null, []);
        $result['reminderBefore'] = $has->invoke($plugin, 'plugin_buycourses_reminder');
        $plugin->ensurePurchaseReminderInfrastructure();
        $result['reminderAfterCreation'] = $has->invoke($plugin, 'plugin_buycourses_reminder');

        break;

    case 'buycourses_btcpay_table':
        buyCoursesDropAll($connection);
        plugin('BuyCourses/src/buy_course_plugin.class.php');
        $ensure = new ReflectionMethod(BuyCoursesPlugin::class, 'ensureBtcPayAccountTable');
        $ensure->setAccessible(true);
        $ensure->invoke(new BuyCoursesPlugin());
        $result['table'] = snapshot($connection, 'plugin_buycourses_btcpay_account');
        $result['rows'] = $connection->fetchAllAssociative('SELECT * FROM plugin_buycourses_btcpay_account');
        $connection->executeStatement("UPDATE plugin_buycourses_btcpay_account SET server_url = 'kept'");
        $ensure->invoke(new BuyCoursesPlugin());
        $result['rowsAfterSecondCall'] = $connection->fetchAllAssociative('SELECT * FROM plugin_buycourses_btcpay_account');

        break;

    case 'installer_install':
    case 'installer_uninstall':
    case 'installer_install_twice':
        // $argv[2] names a plugin installer of installerPlugins(): fresh install, install over its own tables, uninstall.
        $installer = installerPlugins()[$argv[2] ?? ''] ?? null;
        if (null === $installer) {
            fwrite(\STDERR, "Unknown installer {$argv[2]}\n");

            exit(1);
        }
        foreach ($installer['require'] as $file) {
            plugin($file);
        }
        $instance = $installer['create']();
        dropTables($connection, $installer['tables']);
        if (isset($installer['prepare'])) {
            $installer['prepare']($instance, $connection);
        }
        if ('installer_uninstall' === $scenario) {
            $installer['install']($instance, $connection);
            $result['before'] = array_values(array_filter($installer['tables'], static fn (string $t): bool => $connection->createSchemaManager()->tablesExist([$t])));
            $installer['uninstall']($instance, $connection);
            $result['after'] = array_values(array_filter($installer['tables'], static fn (string $t): bool => $connection->createSchemaManager()->tablesExist([$t])));
            $installer['uninstall']($instance, $connection);
            $result['afterTwice'] = array_values(array_filter($installer['tables'], static fn (string $t): bool => $connection->createSchemaManager()->tablesExist([$t])));
            dropTables($connection, $installer['tables']);
            if (isset($installer['cleanup'])) {
                $installer['cleanup']($connection);
            }

            break;
        }
        $installer['install']($instance, $connection);
        $result['tables'] = [];
        foreach ($installer['tables'] as $t) {
            $result['tables'][$t] = snapshot($connection, $t);
        }
        if ('installer_install_twice' === $scenario) {
            foreach ($installer['seed'] as $table => $row) {
                $connection->insert($table, $row);
            }
            $installer['install']($instance, $connection);
            $result['rows'] = [];
            foreach ($installer['seed'] as $table => $row) {
                $result['rows'][$table] = (int) $connection->fetchOne('SELECT COUNT(*) FROM '.$table);
            }
            $result['tablesAfterSecondInstall'] = [];
            foreach ($installer['tables'] as $t) {
                $result['tablesAfterSecondInstall'][$t] = snapshot($connection, $t);
            }
        }
        $installer['uninstall']($instance, $connection);
        dropTables($connection, $installer['tables']);
        if (isset($installer['cleanup'])) {
            $installer['cleanup']($connection);
        }

        break;

    case 'campus_connect_install':
    case 'campus_connect_install_twice':
    case 'campus_connect_uninstall':
        // The two stores of CampusConnect, which create their tables when the plugin is installed (there is no uninstaller:
        // the tables are dropped here). The column character sets are part of the schema (the ascii_bin identifiers).
        plugin('CampusConnect/src/CampusConnectPlugin.php');
        $ccTables = ['plugin_campusconnect_remote_enrolment', 'plugin_campusconnect_assignment'];
        dropTables($connection, $ccTables);
        $ccSnapshot = static function () use ($connection, $ccTables): array {
            $out = [];
            foreach (array_reverse($ccTables) as $t) {
                $out[$t] = snapshot($connection, $t);
                if ($out[$t]['exists']) {
                    // What the server really holds (the schema manager adds an index per foreign key that it does not find).
                    $out[$t]['realIndexes'] = array_map(
                        static fn (array $i): string => implode('|', array_map('strval', array_values($i))),
                        $connection->fetchAllAssociative(
                            'SELECT index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS cols, non_unique FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? GROUP BY index_name, non_unique ORDER BY index_name',
                            [$t]
                        )
                    );
                    $out[$t]['charsets'] = array_map(
                        static fn (array $c): string => implode('|', array_map('strval', array_values($c))),
                        $connection->fetchAllAssociative(
                            'SELECT column_name, character_set_name, collation_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND character_set_name IS NOT NULL ORDER BY ordinal_position',
                            [$t]
                        )
                    );
                }
            }

            return $out;
        };
        CampusConnectPlugin::create()->install();
        $result['tables'] = $ccSnapshot();
        if ('campus_connect_install_twice' === $scenario) {
            $portal = (int) $connection->fetchOne('SELECT MIN(id) FROM access_url');
            $student = (int) $connection->fetchOne('SELECT MIN(id) FROM user');
            $connection->insert('plugin_campusconnect_assignment', ['access_url_id' => $portal, 'student_id' => $student, 'assigned_by' => null, 'ecs_scope' => str_repeat('a', 64), 'resource_id' => '1', 'owner_pid' => 5, 'course_key_hash' => str_repeat('b', 64), 'course_name' => 'c', 'institution_name' => 'i', 'assigned_at' => '2030-01-02 03:04:05']);
            $connection->insert('plugin_campusconnect_remote_enrolment', ['assignment_id' => 1, 'access_url_id' => $portal, 'student_id' => $student, 'ecs_scope' => str_repeat('a', 64), 'owner_pid' => 5, 'catalogue_id' => '1', 'cms_id' => '1', 'lecture_id' => 'l', 'sender_mid' => 1, 'receiver_mid' => 2, 'community_id' => 3, 'person_id' => 'p', 'membership_id' => null, 'state' => 's', 'updated_at' => '2030-01-02 03:04:05']);
            CampusConnectPlugin::create()->install();
            $result['rows'] = [(int) $connection->fetchOne('SELECT COUNT(*) FROM plugin_campusconnect_assignment'), (int) $connection->fetchOne('SELECT COUNT(*) FROM plugin_campusconnect_remote_enrolment')];
            $result['tablesAfterSecondInstall'] = $ccSnapshot();

            // The unique key and the foreign keys work: a duplicate is refused, and removing the student removes the assignment.
            try {
                $connection->insert('plugin_campusconnect_assignment', ['access_url_id' => $portal, 'student_id' => $student, 'assigned_by' => null, 'ecs_scope' => str_repeat('a', 64), 'resource_id' => '1', 'owner_pid' => 5, 'course_key_hash' => str_repeat('b', 64), 'course_name' => 'c', 'institution_name' => 'i', 'assigned_at' => '2030-01-02 03:04:05']);
                $result['duplicate'] = 'accepted';
            } catch (UniqueConstraintViolationException) {
                $result['duplicate'] = 'refused';
            }
        }
        if ('campus_connect_uninstall' === $scenario) {
            $result['before'] = array_values(array_filter($ccTables, static fn (string $t): bool => $connection->createSchemaManager()->tablesExist([$t])));
        }
        dropTables($connection, $ccTables);
        $result['after'] = array_values(array_filter($ccTables, static fn (string $t): bool => $connection->createSchemaManager()->tablesExist([$t])));

        break;

    case 'learning_calendar_table_probe':
        // my_events.php answers an empty list when one of its tables is missing: the probe function of the script, taken
        // as it is written in the file (the script itself renders a response and exits).
        $source = (string) file_get_contents(api_get_path(SYS_PLUGIN_PATH).'LearningCalendar/my_events.php');
        preg_match('/function learning_calendar_table_exists\(.*?\n}\n/s', $source, $function);
        eval($function[0]);
        dropTables($connection, ['learning_calendar', 'learning_calendar_events']);
        $connection->executeStatement('CREATE TABLE learning_calendar (id INT NOT NULL)');
        $result['existing'] = learning_calendar_table_exists('learning_calendar');
        $result['missing'] = learning_calendar_table_exists('learning_calendar_events');
        dropTables($connection, ['learning_calendar']);

        break;

    case 'migration_moodle_scripts':
        // createPluginTables() of install.php and removePluginTables() of uninstall.php, taken as written in the scripts (the
        // scripts themselves start with the extra field of the plugin, which is none of the schema work).
        plugin('MigrationMoodle/src/MigrationMoodlePlugin.php');
        dropTables($connection, ['plugin_migrationmoodle_item', 'plugin_migrationmoodle_task']);
        foreach (['install.php' => 'createPluginTables', 'uninstall.php' => 'removePluginTables'] as $script => $function) {
            $source = (string) file_get_contents(api_get_path(SYS_PLUGIN_PATH).'MigrationMoodle/'.$script);
            preg_match('/function '.$function.'\(\): void\n\{.*?\n\}\n/s', $source, $match);
            eval($match[0]);
        }
        $names = static fn (): array => array_values(array_filter(['plugin_migrationmoodle_item', 'plugin_migrationmoodle_task'], static fn (string $t): bool => $connection->createSchemaManager()->tablesExist([$t])));
        createPluginTables();
        $result['afterInstall'] = $names();
        $result['foreignKeys'] = snapshot($connection, 'plugin_migrationmoodle_item')['foreignKeys'];
        removePluginTables();
        $result['afterUninstall'] = $names();

        break;

    case 'migration_moodle_full_scripts':
        // install.php and uninstall.php run as the plugin installer runs them (included, outside any function), with the
        // extra field "moodle_password" they create and remove first.
        plugin('MigrationMoodle/src/MigrationMoodlePlugin.php');
        $fieldIds = static fn (): array => array_map('intval', $connection->fetchFirstColumn("SELECT id FROM extra_field WHERE variable = 'moodle_password' AND item_type = 1"));
        $result['existedBefore'] = [] !== $fieldIds();
        $removeField = static function () use ($connection, $fieldIds): void {
            foreach ($fieldIds() as $id) {
                $connection->executeStatement('DELETE FROM extra_field_values WHERE field_id = ?', [$id]);
                $connection->executeStatement('DELETE FROM extra_field WHERE id = ?', [$id]);
            }
        };
        $removeField();
        dropTables($connection, ['plugin_migrationmoodle_item', 'plugin_migrationmoodle_task']);
        $tableNames = static fn (): array => array_values(array_filter(['plugin_migrationmoodle_item', 'plugin_migrationmoodle_task'], static fn (string $t): bool => $connection->createSchemaManager()->tablesExist([$t])));

        ob_start();

        require api_get_path(SYS_PLUGIN_PATH).'MigrationMoodle/install.php';
        $result['installOutput'] = trim(strip_tags(ob_get_clean()));
        $result['fieldsAfterInstall'] = $connection->fetchAllAssociative("SELECT item_type, value_type, variable, display_text FROM extra_field WHERE variable = 'moodle_password'");
        $result['tablesAfterInstall'] = $tableNames();

        // A second run finds the field and leaves it alone (the functions are declared by the first include).
        createMoodlePasswordExtraField();
        $result['fieldCountAfterSecondRun'] = (int) $connection->fetchOne("SELECT COUNT(*) FROM extra_field WHERE variable = 'moodle_password'");

        // A value of the field must go with it on uninstall.
        $fieldId = $fieldIds()[0] ?? 0;
        if ($fieldId > 0) {
            $connection->insert('extra_field_values', ['field_id' => $fieldId, 'item_id' => 1, 'field_value' => 'x', 'created_at' => '2030-01-02 03:04:05', 'updated_at' => '2030-01-02 03:04:05']);
        }

        // The login subscriber looks the field up the same way.
        require_once api_get_path(SYS_PLUGIN_PATH).'MigrationMoodle/src/EventSubscriber/MigrationMoodleEventSubscriber.php';
        $getField = new ReflectionMethod(MigrationMoodleEventSubscriber::class, 'getExtraField');
        $getField->setAccessible(true);
        $result['subscriberFieldId'] = $getField->invoke(new MigrationMoodleEventSubscriber())?->getId();
        $result['fieldId'] = $fieldId;
        ob_start();

        require api_get_path(SYS_PLUGIN_PATH).'MigrationMoodle/uninstall.php';
        $result['uninstallOutput'] = trim(strip_tags(ob_get_clean()));
        $result['fieldsAfterUninstall'] = (int) $connection->fetchOne("SELECT COUNT(*) FROM extra_field WHERE variable = 'moodle_password'");
        $result['valuesAfterUninstall'] = $fieldId > 0 ? (int) $connection->fetchOne('SELECT COUNT(*) FROM extra_field_values WHERE field_id = ?', [$fieldId]) : -1;
        $result['tablesAfterUninstall'] = $tableNames();

        if ($result['existedBefore']) {
            createMoodlePasswordExtraField();
        }

        break;

    case 'cstudio_control_old':
    case 'cstudio_control_new':
        // What controlinstall.php does to an install that predates some columns, and creates for a missing logs table.
        // The tables made here get the collation of the platform tables, not the default one of the server.
        dropTables($connection, ['plugin_oel_tools_teachdoc', 'plugin_oel_tools_token', 'plugin_oel_tools_logs']);
        plugin('CStudio/teachdoc_hub.php');
        $connection->executeStatement('CREATE TABLE plugin_oel_tools_teachdoc (id INT NOT NULL AUTO_INCREMENT, id_user INT, title LONGTEXT NOT NULL, colors VARCHAR(25) NOT NULL, PRIMARY KEY (id)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $connection->executeStatement('CREATE TABLE plugin_oel_tools_logs (id INT NOT NULL AUTO_INCREMENT, id_user INT, PRIMARY KEY (id)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $connection->executeStatement("INSERT INTO plugin_oel_tools_teachdoc (id_user, title, colors) VALUES (3, 't', 'c')");
        if ('cstudio_control_old' === $scenario) {
            foreach ([
                'CREATE TABLE IF NOT EXISTS plugin_oel_tools_token(
    id INT NOT NULL AUTO_INCREMENT,
    id_user INT,
    token VARCHAR(50),
    PRIMARY KEY (id));',
                'ALTER TABLE `plugin_oel_tools_teachdoc` ADD `options` LONGTEXT NOT NULL;',
                'ALTER TABLE `plugin_oel_tools_teachdoc` ADD `quizztheme` VARCHAR(25) NOT NULL;',
                "ALTER TABLE plugin_oel_tools_teachdoc ADD leveldoc TINYINT NOT NULL DEFAULT '0';",
                "ALTER TABLE plugin_oel_tools_logs ADD result TINYINT NOT NULL DEFAULT '0';",
            ] as $statement) {
                $connection->executeStatement($statement);
            }
            // The logs table of a platform that has none yet.
            $connection->executeStatement('DROP TABLE plugin_oel_tools_logs');
            $connection->executeStatement("CREATE TABLE IF NOT EXISTS plugin_oel_tools_logs(
        id INT NOT NULL AUTO_INCREMENT,
        id_user INT,
        id_page INT NOT NULL DEFAULT '0',
        id_project INT NOT NULL DEFAULT '0',
        type_log TINYINT NOT NULL DEFAULT '0',
        title LONGTEXT,
        logs LONGTEXT,
        result TINYINT NOT NULL DEFAULT '0',
        date_create INT,
        send_xapi TINYINT,
        PRIMARY KEY (id));");
            $result['added'] = ['options', 'quizztheme', 'leveldoc'];
        } else {
            $hub = teachdoc_hub::create();
            $hub->ensureTokenTable();
            $result['added'] = $hub->ensureTeachdocColumns();
            $result['again'] = $hub->ensureTeachdocColumns();
            // The logs table of an install that has one without "result", then one that has none at all.
            $result['logsWithoutResult'] = $hub->ensureLogsTable();
            $connection->executeStatement('DROP TABLE plugin_oel_tools_logs');
            $result['logsMissing'] = $hub->ensureLogsTable();
            $result['logsAgain'] = $hub->ensureLogsTable();
        }
        foreach (['plugin_oel_tools_teachdoc', 'plugin_oel_tools_token', 'plugin_oel_tools_logs'] as $t) {
            $result['tables'][$t] = snapshot($connection, $t);
        }
        $result['rows'] = (int) $connection->fetchOne('SELECT COUNT(*) FROM plugin_oel_tools_teachdoc');
        dropTables($connection, ['plugin_oel_tools_teachdoc', 'plugin_oel_tools_token', 'plugin_oel_tools_logs']);

        break;

    case 'cstudio_logs_old_column':
        // The old way to add "result" to an existing logs table (see cstudio_control_old).
        dropTables($connection, ['plugin_oel_tools_logs']);
        $connection->executeStatement('CREATE TABLE plugin_oel_tools_logs (id INT NOT NULL AUTO_INCREMENT, id_user INT, id_page INT NOT NULL DEFAULT 0, id_project INT NOT NULL DEFAULT 0, type_log TINYINT NOT NULL DEFAULT 0, title LONGTEXT, logs LONGTEXT, date_create INT, send_xapi TINYINT, PRIMARY KEY (id)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $connection->executeStatement("ALTER TABLE plugin_oel_tools_logs ADD result TINYINT NOT NULL DEFAULT '0';");
        $result['table'] = snapshot($connection, 'plugin_oel_tools_logs');
        dropTables($connection, ['plugin_oel_tools_logs']);

        break;

    case 'cstudio_logs_new_column':
        dropTables($connection, ['plugin_oel_tools_logs']);
        plugin('CStudio/teachdoc_hub.php');
        $connection->executeStatement('CREATE TABLE plugin_oel_tools_logs (id INT NOT NULL AUTO_INCREMENT, id_user INT, id_page INT NOT NULL DEFAULT 0, id_project INT NOT NULL DEFAULT 0, type_log TINYINT NOT NULL DEFAULT 0, title LONGTEXT, logs LONGTEXT, date_create INT, send_xapi TINYINT, PRIMARY KEY (id)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $result['created'] = teachdoc_hub::create()->ensureLogsTable();
        $result['table'] = snapshot($connection, 'plugin_oel_tools_logs');
        dropTables($connection, ['plugin_oel_tools_logs']);

        break;

    case 'embed_registry_access_event':
        plugin('EmbedRegistry/EmbedRegistryPlugin.php');
        $before = (int) $connection->fetchOne('SELECT COUNT(*) FROM track_e_access');
        $maxId = (int) $connection->fetchOne('SELECT COALESCE(MAX(access_id), 0) FROM track_e_access');
        // The context of a view of an embed: a user in a course and a session.
        $session->set('_user', ['id' => 1]);
        $session->set('_real_cid', 5);
        $session->set('sid', 7);
        $logFile = tempnam(sys_get_temp_dir(), 'embed');
        ini_set('error_log', $logFile);
        EmbedRegistryPlugin::create()->saveEventAccessTool();
        $result['log'] = trim(preg_replace('/^\[[^\]]*\] /m', '', (string) file_get_contents($logFile)));
        unlink($logFile);
        $result['added'] = (int) $connection->fetchOne('SELECT COUNT(*) FROM track_e_access') - $before;
        $result['rows'] = $connection->fetchAllAssociative('SELECT access_user_id, c_id, access_tool, session_id, user_ip FROM track_e_access WHERE access_id > ?', [$maxId]);
        $connection->executeStatement('DELETE FROM track_e_access WHERE access_id > ?', [$maxId]);
        $result['columns'] = $connection->fetchFirstColumn('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position', ['track_e_access']);

        break;

    case 'grading_electronic_columns':
        plugin('GradingElectronic/src/GradingElectronicPlugin.php');
        $method = new ReflectionMethod(GradingElectronicPlugin::class, 'getTableColumns');
        $method->setAccessible(true);
        $plugin = GradingElectronicPlugin::create();
        foreach (['extra_field_values', 'user'] as $t) {
            $expected = $connection->fetchFirstColumn('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position', [$t]);
            $result[$t] = ['expected' => $expected, 'actual' => array_keys($method->invoke($plugin, $t)), 'allTrue' => array_unique(array_values($method->invoke($plugin, $t))) === [true]];
        }

        // A table that does not exist has no columns (the query used to fail quietly: Database::query() answers null).
        try {
            $result['missing'] = $method->invoke($plugin, 'no_such_table_wave17');
        } catch (Throwable $e) {
            $result['missing'] = 'exception';
        }

        break;

    default:
        fwrite(\STDERR, "Unknown scenario $scenario\n");

        exit(1);
}

echo "\n##JSON##".json_encode($result, \JSON_UNESCAPED_SLASHES)."\n";
