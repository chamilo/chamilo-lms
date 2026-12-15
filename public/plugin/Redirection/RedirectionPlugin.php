<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * Redirection plugin.
 *
 * Redirects specific users to an administrator-defined URL after login.
 */
class RedirectionPlugin extends Plugin
{
    protected function __construct()
    {
        parent::__construct(
            '1.4',
            'Enrique Alcaraz, Julio Montoya',
            []
        );

        $this->isAdminPlugin = true;
    }

    public static function create(): self
    {
        static $instance = null;

        return $instance ??= new self();
    }

    /**
     * Inserts or replaces the redirection for one user.
     */
    public static function insert(int $userId, string $url)
    {
        $userId = (int) $userId;
        $url = trim($url);

        if (empty($userId) || empty($url)) {
            return false;
        }

        if (!self::isAllowedRedirectUrl($url)) {
            return false;
        }

        $userInfo = api_get_user_info($userId);
        if (empty($userInfo)) {
            return false;
        }

        $table = Database::get_main_table('plugin_redirection');

        Database::delete(
            $table,
            ['user_id = ?' => [$userId]]
        );

        return Database::insert(
            $table,
            [
                'user_id' => $userId,
                'url' => $url,
            ]
        );
    }

    /**
     * Gets the current redirection for a given user.
     *
     * @return array|false
     */
    public static function getUrlFromUser(int $userId)
    {
        $userId = (int) $userId;

        if (empty($userId)) {
            return false;
        }

        $userInfo = api_get_user_info($userId);
        if (empty($userInfo)) {
            return false;
        }

        $table = Database::get_main_table('plugin_redirection');

        $result = Database::select(
            '*',
            $table,
            [
                'where' => [
                    'user_id = ?' => [$userId],
                ],
                'limit' => 1,
            ]
        );

        if (empty($result)) {
            return false;
        }

        return $result[0];
    }

    public static function getRedirectUrlForUser(int $userId): ?string
    {
        $userId = (int) $userId;

        if (empty($userId)) {
            return null;
        }

        $table = Database::get_main_table('plugin_redirection');

        $result = Database::select(
            'url',
            $table,
            [
                'where' => [
                    'user_id = ?' => [$userId],
                ],
                'limit' => 1,
            ]
        );

        if (empty($result) || empty($result[0]['url'])) {
            return null;
        }

        $url = trim((string) $result[0]['url']);

        if (!self::isAllowedRedirectUrl($url)) {
            return null;
        }

        return $url;
    }

    public static function deleteUserRedirection(int $userId): void
    {
        $table = Database::get_main_table('plugin_redirection');

        Database::delete(
            $table,
            ['user_id = ?' => [(int) $userId]]
        );
    }

    public static function delete(int $id): void
    {
        $table = Database::get_main_table('plugin_redirection');

        Database::delete(
            $table,
            ['id = ?' => [(int) $id]]
        );
    }

    public static function getAll(): array
    {
        $table = Database::get_main_table('plugin_redirection');

        return Database::select(
            '*',
            $table,
            [
                'order' => 'id DESC',
            ]
        );
    }

    public function install(): void
    {
        $tableName = Database::get_main_table('plugin_redirection');
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        if ($schemaManager->tablesExist([$tableName])) {
            return;
        }

        $table = new Table($tableName);
        $table->addColumn('id', Types::INTEGER, ['unsigned' => true, 'autoincrement' => true]);
        $table->addColumn('user_id', Types::INTEGER, ['unsigned' => true, 'default' => 0]);
        $table->addColumn('url', Types::STRING, ['length' => 2048, 'default' => '']);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['user_id'], 'user_id');
        $table->addOption('engine', 'InnoDB');
        // The collation is the server's default for the character set, as it was before.
        $table->addOption('charset', 'utf8mb4');
        PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $table);
    }

    public function uninstall(): void
    {
        $tableName = Database::get_main_table('plugin_redirection');
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        if ($schemaManager->tablesExist([$tableName])) {
            $schemaManager->dropTable($tableName);
        }
    }

    public static function isAllowedRedirectUrl(string $url): bool
    {
        $url = trim($url);

        if ('' === $url) {
            return false;
        }

        if (str_contains($url, "\r") || str_contains($url, "\n")) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//');
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        return false !== filter_var($url, FILTER_VALIDATE_URL);
    }

    public static function redirectUser(int $userId): void
    {
        $record = self::getUrlFromUser($userId);

        if (empty($record) || empty($record['url'])) {
            return;
        }

        $url = (string) $record['url'];

        if (!self::isAllowedRedirectUrl($url)) {
            return;
        }

        header('Location: '.$url);
        exit;
    }
}
