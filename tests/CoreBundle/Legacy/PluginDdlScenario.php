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
    if ($column->getLength()) {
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

    // MySQL/MariaDB only: what the server stores, to compare before/after a refactoring of an installer.
    $raw = $connection->fetchAllAssociative(
        'SELECT column_name AS name, column_type AS type, is_nullable AS nullable, column_default AS dflt, extra, column_comment AS comment FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position',
        [$tableName]
    );

    return [
        'exists' => true,
        'raw' => array_map(static fn (array $c): string => implode('|', array_map('strval', array_values($c))), $raw),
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
        $rawType = static fn (): array => $connection->fetchAssociative(
            "SELECT column_type AS type, is_nullable AS nullable, column_default AS dflt, column_comment AS comment FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'extra_field_values' AND column_name = 'field_value'"
        );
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
            ] as $statement) {
                $connection->executeStatement($statement);
            }
        }
        $result['before'] = buyCoursesSnapshotAll($connection);
        (new BuyCoursesPlugin())->update();
        $result['tables'] = buyCoursesSnapshotAll($connection);
        $result['rows'] = buyCoursesRowCounts($connection);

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

    default:
        fwrite(\STDERR, "Unknown scenario $scenario\n");

        exit(1);
}

echo "\n##JSON##".json_encode($result, \JSON_UNESCAPED_SLASHES)."\n";
