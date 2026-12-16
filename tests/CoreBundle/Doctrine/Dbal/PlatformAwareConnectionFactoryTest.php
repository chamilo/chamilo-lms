<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Dbal\PlatformAwareConnectionFactory;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The MySQL/MariaDB connection of doctrine.yaml must reach DBAL untouched (no URL, or a MySQL URL),
 * and a SQLite/PostgreSQL URL must not inherit the settings that only MySQL understands.
 */
final class PlatformAwareConnectionFactoryTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function yamlParameters(?string $url): array
    {
        return [
            'url' => $url,
            'dbname' => 'chamilo',
            'host' => '127.0.0.1',
            'driver' => 'pdo_mysql',
            'serverVersion' => '11.8.6-MariaDB',
            'charset' => 'utf8mb4',
            'driverOptions' => [1002 => 'SET sql_mode=...', 1013 => false],
            'defaultTableOptions' => ['charset' => 'utf8mb4', 'collate' => 'utf8mb4_unicode_ci', 'row_format' => 'DYNAMIC'],
        ];
    }

    public function testNoUrlKeepsTheMySqlParametersUntouched(): void
    {
        foreach ([null, ''] as $url) {
            $params = self::yamlParameters($url);
            self::assertSame($params, PlatformAwareConnectionFactory::adaptParameters($params));
        }
    }

    public function testMySqlUrlKeepsTheMySqlParametersUntouched(): void
    {
        $params = self::yamlParameters('mysql://u:p@db:3306/chamilo?serverVersion=10.11.2-MariaDB');

        self::assertSame($params, PlatformAwareConnectionFactory::adaptParameters($params));
    }

    public function testSqliteUrlDropsTheMySqlOnlySettingsButKeepsThePinnedVersion(): void
    {
        $adapted = PlatformAwareConnectionFactory::adaptParameters(self::yamlParameters('sqlite:////var/www/chamilo/var/data/chamilo.sqlite'));

        self::assertArrayNotHasKey('driverOptions', $adapted, 'PDO::MYSQL_ATTR_* make pdo_sqlite fail on connect.');
        self::assertArrayNotHasKey('defaultTableOptions', $adapted);
        self::assertArrayNotHasKey('charset', $adapted);
        self::assertSame('11.8.6-MariaDB', $adapted['serverVersion'], 'SQLite does not need a connection to find its platform.');
        self::assertSame('sqlite:////var/www/chamilo/var/data/chamilo.sqlite', $adapted['url']);
    }

    public function testPostgreSqlUrlDropsTheMySqlServerVersionUnlessTheUrlStatesOne(): void
    {
        $without = PlatformAwareConnectionFactory::adaptParameters(self::yamlParameters('postgresql://u:p@db:5432/chamilo'));
        self::assertArrayNotHasKey('serverVersion', $without);
        self::assertArrayNotHasKey('driverOptions', $without);

        $with = PlatformAwareConnectionFactory::adaptParameters(self::yamlParameters('postgresql://u:p@db:5432/chamilo?serverVersion=16&charset=utf8'));
        self::assertSame('11.8.6-MariaDB', $with['serverVersion'], 'The URL carries its own serverVersion: DBAL lets it win, nothing to drop.');
        self::assertSame('utf8mb4', $with['charset'], 'The URL carries its own charset: DBAL lets it win, nothing to drop.');
    }

    public function testExtraDriverOptionsOfAnotherSystemSurvive(): void
    {
        $params = self::yamlParameters('sqlite:///x.sqlite');
        $params['driverOptions'][PDO::ATTR_TIMEOUT] = 5;

        $adapted = PlatformAwareConnectionFactory::adaptParameters($params);

        self::assertSame([PDO::ATTR_TIMEOUT => 5], $adapted['driverOptions']);
    }
}
