<?php

/* For licensing terms, see /license.txt. */

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

class PENSPlugin extends Plugin
{
    private array $errorMessages = [];

    public const TABLE_PENS = 'plugin_pens';
    public const SETTING_SYSTEM_USER_ID = 'system_user_id';
    public const SETTING_SYSTEM_PASSWORD = 'system_password';

    public function __construct()
    {
        parent::__construct(
            '1.1',
            'Guillaume Viguier-Just, Yannick Warnier',
            [
                self::SETTING_SYSTEM_USER_ID => 'text',
                self::SETTING_SYSTEM_PASSWORD => 'text',
            ]
        );
    }

    public function get_name(): string
    {
        return 'Pens';
    }

    /**
     * @return PENSPlugin
     */
    public static function create()
    {
        static $result = null;

        return $result ?: $result = new self();
    }

    public function install()
    {
        $this->installDatabase();
    }

    public function uninstall()
    {
        $this->uninstallDatabase();
    }

    private function installDatabase(): void
    {
        $pensTable = Database::get_main_table(self::TABLE_PENS);
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        if ($schemaManager->tablesExist([$pensTable])) {
            return;
        }

        $table = new Table($pensTable);
        $table->addColumn('id', Types::INTEGER, ['unsigned' => true, 'autoincrement' => true]);
        foreach (['pens_version', 'package_type', 'package_type_version', 'package_format', 'package_id', 'client'] as $column) {
            $table->addColumn($column, Types::STRING, ['length' => 255]);
        }
        $table->addColumn('vendor_data', Types::TEXT, ['length' => 65535, 'notnull' => false]);
        $table->addColumn('package_name', Types::STRING, ['length' => 255]);
        $table->addColumn('created_at', Types::DATETIME_MUTABLE);
        $table->addColumn('updated_at', Types::DATETIME_MUTABLE, ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['package_id'], 'package_id');
        $table->addOption('engine', 'InnoDB');
        $table->addOption('charset', 'utf8mb4');
        $table->addOption('collate', 'utf8mb4_unicode_ci');
        PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $table);
    }

    /**
     * Stores the metadata of a received package. When a package with the same package_id is already there, its
     * metadata is updated and its creation date kept.
     *
     * @param array{pens_version: string, package_type: string, package_type_version: string, package_format: string,
     *     package_id: string, client: string, vendor_data: string, package_name: string} $package
     */
    public static function savePackage(array $package): void
    {
        $table = Database::get_main_table(self::TABLE_PENS);
        $now = api_get_utc_datetime();
        $metadata = [
            'pens_version' => (string) $package['pens_version'],
            'package_type' => (string) $package['package_type'],
            'package_type_version' => (string) $package['package_type_version'],
            'package_format' => (string) $package['package_format'],
            'client' => (string) $package['client'],
            'vendor_data' => (string) $package['vendor_data'],
            'package_name' => (string) $package['package_name'],
        ];
        $packageId = (string) $package['package_id'];

        $connection = Database::getConnection();
        // package_id is the unique key (index package_id) that decides between inserting and updating.
        $exists = false !== $connection->createQueryBuilder()
            ->select('id')
            ->from($table)
            ->where('package_id = :packageId')
            ->setParameter('packageId', $packageId)
            ->executeQuery()
            ->fetchOne();

        if (!$exists) {
            try {
                $connection->insert($table, $metadata + ['package_id' => $packageId, 'created_at' => $now]);

                return;
            } catch (UniqueConstraintViolationException) {
                // The same package was delivered twice at once and the other request inserted it first: update it.
            }
        }

        $connection->update($table, $metadata + ['updated_at' => $now], ['package_id' => $packageId]);
    }

    /**
     * Packages received so far, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listPackages(): array
    {
        return Database::getConnection()->createQueryBuilder()
            ->select(
                'id',
                'pens_version',
                'package_type',
                'package_type_version',
                'package_format',
                'package_id',
                'client',
                'vendor_data',
                'package_name',
                'created_at',
                'updated_at'
            )
            ->from(Database::get_main_table(self::TABLE_PENS))
            ->orderBy('id', 'DESC')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    private function uninstallDatabase(): void
    {
        $pensTable = Database::get_main_table(self::TABLE_PENS);
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        if ($schemaManager->tablesExist([$pensTable])) {
            $schemaManager->dropTable($pensTable);
        }
    }

    public function getErrorMessages(): array
    {
        return $this->errorMessages;
    }

    public function get_author(): string
    {
        return 'Guillaume Viguier-Just, Yannick Warnier';
    }

    public function get_version(): string
    {
        return '1.1';
    }

    public function get_info(): array
    {
        $result = parent::get_info();
        $result['title'] = $this->get_lang('plugin_title');
        $result['comment'] = $this->get_lang('plugin_comment');
        $result['is_course_plugin'] = false;
        $result['is_mail_plugin'] = false;

        return $result;
    }
}
