<?php

declare(strict_types=1);
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

class teachdoc_hub extends Plugin
{
    // A length above 16 MB makes a text column a LONGTEXT.
    private const LONGTEXT = 4294967295;

    protected function __construct()
    {
        parent::__construct(
            '2.0.0',
            'Damien Renou',
        );
    }

    public static function create(): self
    {
        static $result = null;

        return $result ?: $result = new self();
    }

    public function install(): void
    {
        $schemaManager = $this->getSchemaManager();

        if (!$schemaManager->tablesExist(['plugin_oel_tools_teachdoc'])) {
            $table = new Table('plugin_oel_tools_teachdoc');
            $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
            $table->addColumn('id_user', Types::INTEGER, ['notnull' => false]);
            $table->addColumn('title', Types::TEXT, ['length' => self::LONGTEXT]);
            $table->addColumn('id_parent', Types::INTEGER, ['notnull' => false]);
            $table->addColumn('order_lst', Types::INTEGER, ['notnull' => false]);
            $table->addColumn('type_node', Types::INTEGER, ['notnull' => false]);
            $table->addColumn('type_base', Types::INTEGER, ['notnull' => false]);
            $table->addColumn('colors', Types::STRING, ['length' => 25]);
            $table->addColumn('quizztheme', Types::STRING, ['length' => 25]);
            $table->addColumn('id_url', Types::INTEGER, ['notnull' => false]);
            $table->addColumn('lp_id', Types::INTEGER, ['notnull' => false]);
            $table->addColumn('behavior', $this->smallNumberType(), ['default' => 0]);
            $table->addColumn('leveldoc', $this->smallNumberType(), ['default' => 0]);
            $table->addColumn('local_folder', Types::STRING, ['length' => 255]);
            $table->addColumn('date_create', Types::STRING, ['length' => 12]);
            $table->addColumn('base_html', Types::TEXT, ['length' => self::LONGTEXT]);
            $table->addColumn('base_css', Types::TEXT, ['length' => self::LONGTEXT]);
            $table->addColumn('gpscomps', Types::TEXT, ['length' => self::LONGTEXT]);
            $table->addColumn('gpsstyle', Types::TEXT, ['length' => self::LONGTEXT]);
            $table->addColumn('recent_save', Types::BOOLEAN, ['default' => false]);
            $table->addColumn('options', Types::TEXT, ['length' => self::LONGTEXT]);
            $table->setPrimaryKey(['id']);
            $this->setTableOptions($table);
            PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $table);
        }

        $this->ensureTokenTable();
    }

    /**
     * The type of the columns that hold small numbers (0 to 3) and were created as booleans. SQL Server keeps only 0 or 1
     * in a boolean (BIT); the other database systems keep their original column.
     */
    private function smallNumberType(): string
    {
        $platform = Database::getManager()->getConnection()->getDatabasePlatform();

        return $platform instanceof SQLServerPlatform ? Types::SMALLINT : Types::BOOLEAN;
    }

    /**
     * Create the table of the access tokens when it is missing.
     */
    public function ensureTokenTable(): void
    {
        $schemaManager = $this->getSchemaManager();
        if ($schemaManager->tablesExist(['plugin_oel_tools_token'])) {
            return;
        }

        $table = new Table('plugin_oel_tools_token');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('id_user', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('token', Types::STRING, ['length' => 50, 'notnull' => false]);
        $table->setPrimaryKey(['id']);
        $this->setTableOptions($table);
        PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $table);
    }

    /**
     * Add the columns that older installs of the teaching documents table lack.
     *
     * @return string[] The names of the columns that were added
     */
    public function ensureTeachdocColumns(): array
    {
        $schemaManager = $this->getSchemaManager();
        if (!$schemaManager->tablesExist(['plugin_oel_tools_teachdoc'])) {
            return [];
        }

        $current = $schemaManager->introspectTable('plugin_oel_tools_teachdoc');
        $desired = clone $current;
        $added = [];
        $columns = [
            'options' => [Types::TEXT, ['length' => self::LONGTEXT]],
            'quizztheme' => [Types::STRING, ['length' => 25]],
            'leveldoc' => [$this->smallNumberType(), ['default' => 0]],
        ];
        foreach ($columns as $name => [$type, $options]) {
            if (!$current->hasColumn($name)) {
                $desired->addColumn($name, $type, $options);
                $added[] = $name;
            }
        }

        if ([] !== $added) {
            PluginSchemaHelper::alterTable(Database::getManager()->getConnection(), $schemaManager->createComparator()->compareTables($current, $desired));
        }

        return $added;
    }

    /**
     * Create the table of the logs when it is missing, or add its "result" column when an older install lacks it.
     *
     * @return array{created: bool, resultAdded: bool}
     */
    public function ensureLogsTable(): array
    {
        $schemaManager = $this->getSchemaManager();

        if (!$schemaManager->tablesExist(['plugin_oel_tools_logs'])) {
            $table = new Table('plugin_oel_tools_logs');
            $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
            $table->addColumn('id_user', Types::INTEGER, ['notnull' => false]);
            $table->addColumn('id_page', Types::INTEGER, ['default' => 0]);
            $table->addColumn('id_project', Types::INTEGER, ['default' => 0]);
            $table->addColumn('type_log', $this->smallNumberType(), ['default' => 0]);
            $table->addColumn('title', Types::TEXT, ['length' => self::LONGTEXT, 'notnull' => false]);
            $table->addColumn('logs', Types::TEXT, ['length' => self::LONGTEXT, 'notnull' => false]);
            $table->addColumn('result', Types::BOOLEAN, ['default' => false]);
            $table->addColumn('date_create', Types::INTEGER, ['notnull' => false]);
            $table->addColumn('send_xapi', Types::BOOLEAN, ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $this->setTableOptions($table);
            PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $table);

            return ['created' => true, 'resultAdded' => false];
        }

        $current = $schemaManager->introspectTable('plugin_oel_tools_logs');
        if ($current->hasColumn('result')) {
            return ['created' => false, 'resultAdded' => false];
        }

        $desired = clone $current;
        $desired->addColumn('result', Types::BOOLEAN, ['default' => false]);
        PluginSchemaHelper::alterTable(Database::getManager()->getConnection(), $schemaManager->createComparator()->compareTables($current, $desired));

        return ['created' => false, 'resultAdded' => true];
    }

    public function uninstall(): void
    {
        // The projects tables are kept on uninstall.
    }

    public function get_name(): string
    {
        return 'CStudio';
    }

    private function getSchemaManager(): AbstractSchemaManager
    {
        return Database::getManager()->getConnection()->createSchemaManager();
    }

    private function setTableOptions(Table $table): void
    {
        $table->addOption('engine', 'InnoDB');
        $table->addOption('charset', 'utf8mb4');
        $table->addOption('collate', 'utf8mb4_unicode_ci');
    }
}
