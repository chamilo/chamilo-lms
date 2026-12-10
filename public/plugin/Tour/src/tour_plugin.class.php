<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * The Tour class allows a guided tour of the interface.
 *
 * @author Angel Fernando Quiroz Campos <angel.quiroz@beeznest.com>
 */
class Tour extends Plugin
{
    protected function __construct()
    {
        $parameters = [
            'theme' => 'text',
        ];

        parent::__construct('1.0', 'Angel Fernando Quiroz Campos', $parameters);
    }

    /**
     * @return Tour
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

    /**
     * Return true only when the plugin is enabled for the current access URL.
     */
    public function isTourAvailable(): bool
    {
        return $this->isEnabledForCurrentAccessUrl();
    }

    /**
     * Check whether the tour should still be displayed to the user.
     */
    public function checkTourForUser(string $pageName, int $userId): bool
    {
        if ('' === trim($pageName) || $userId <= 0) {
            return false;
        }

        $pluginTourLogTable = Database::get_main_table(TABLE_TOUR_LOG);

        $result = Database::select(
            'COUNT(id) AS qty',
            $pluginTourLogTable,
            [
                'where' => [
                    'page_class = ? AND user_id = ?' => [$pageName, $userId],
                ],
            ],
            'first'
        );

        if (false !== $result && !empty($result['qty'])) {
            return 0 === (int) $result['qty'];
        }

        return true;
    }

    /**
     * Save a completed tour only once per user/page.
     */
    public function saveCompletedTour(string $pageName, int $userId): bool
    {
        if ('' === trim($pageName) || $userId <= 0) {
            return false;
        }

        if (!$this->checkTourForUser($pageName, $userId)) {
            return true;
        }

        $pluginTourLogTable = Database::get_main_table(TABLE_TOUR_LOG);

        $result = Database::insert(
            $pluginTourLogTable,
            [
                'page_class' => $pageName,
                'user_id' => $userId,
                'visualization_datetime' => api_get_utc_datetime(),
            ]
        );

        return false !== $result;
    }

    /**
     * Resolve a page name or page class to a configured canonical page class.
     */
    public function resolveConfiguredPageClass(string $pageName = '', string $pageClass = ''): ?string
    {
        $pageName = $this->normalizePageIdentifier($pageName);
        $pageClass = $this->normalizePageIdentifier($pageClass);

        if ('' !== $pageName) {
            $tourDefinition = $this->getTourByName($pageName);
            $resolvedPageClass = is_array($tourDefinition) ? (string) ($tourDefinition['pageClass'] ?? '') : '';
            $resolvedPageClass = trim($resolvedPageClass);

            if ('' !== $resolvedPageClass) {
                return $resolvedPageClass;
            }
        }

        if ('' !== $pageClass) {
            $tourDefinition = $this->getTourByPageClass($pageClass);
            $resolvedPageClass = is_array($tourDefinition) ? (string) ($tourDefinition['pageClass'] ?? '') : '';
            $resolvedPageClass = trim($resolvedPageClass);

            if ('' !== $resolvedPageClass) {
                return $resolvedPageClass;
            }
        }

        return null;
    }

    /**
     * Get all configured tours.
     */
    public function getTourConfig(): array
    {
        $pluginPath = api_get_path(SYS_PLUGIN_PATH).'Tour/';
        $configFile = $pluginPath.'config/tour.json';

        if (!is_file($configFile) || !is_readable($configFile)) {
            return [];
        }

        $jsonContent = file_get_contents($configFile);
        if (false === $jsonContent || '' === trim($jsonContent)) {
            return [];
        }

        $data = json_decode($jsonContent, true);

        return is_array($data) ? $data : [];
    }

    /**
     * Return one configured tour by its logical page name.
     */
    public function getTourByName(string $pageName): ?array
    {
        $config = $this->getTourConfig();

        foreach ($config as $pageContent) {
            if (!is_array($pageContent)) {
                continue;
            }

            if (($pageContent['name'] ?? '') === $pageName) {
                return $pageContent;
            }
        }

        return null;
    }

    /**
     * Return one configured tour by its page selector.
     * Kept for backward compatibility.
     */
    public function getTourByPageClass(string $pageClass): ?array
    {
        $config = $this->getTourConfig();

        foreach ($config as $pageContent) {
            if (!is_array($pageContent)) {
                continue;
            }

            if (($pageContent['pageClass'] ?? '') === $pageClass) {
                return $pageContent;
            }
        }

        return null;
    }

    private function installDatabase(): void
    {
        $pluginTourLogTable = Database::get_main_table(TABLE_TOUR_LOG);
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        if ($schemaManager->tablesExist([$pluginTourLogTable])) {
            return;
        }

        $table = new Table($pluginTourLogTable);
        $table->addColumn('id', Types::INTEGER, ['unsigned' => true, 'autoincrement' => true]);
        $table->addColumn('page_class', Types::STRING, ['length' => 255]);
        $table->addColumn('user_id', Types::INTEGER, ['unsigned' => true]);
        $table->addColumn('visualization_datetime', Types::DATETIME_MUTABLE);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['page_class', 'user_id'], 'idx_tour_log_page_user');
        $table->addOption('engine', 'InnoDB');
        // The collation is the server's default for the character set, as it was before.
        $table->addOption('charset', 'utf8mb4');
        PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $table);
    }

    private function uninstallDatabase(): void
    {
        $pluginTourLogTable = Database::get_main_table(TABLE_TOUR_LOG);
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        if ($schemaManager->tablesExist([$pluginTourLogTable])) {
            $schemaManager->dropTable($pluginTourLogTable);
        }
    }

    private function normalizePageIdentifier(string $value): string
    {
        $value = trim($value);

        if ('' === $value) {
            return '';
        }

        return mb_substr($value, 0, 255);
    }
}
