<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Chamilo\CoreBundle\Doctrine\Type\CitextType;
use Chamilo\CoreBundle\Doctrine\Type\OracleStringType;
use Chamilo\CoreBundle\Doctrine\Type\OracleTextType;
use Chamilo\CoreBundle\Doctrine\Type\OracleUuidType;
use Chamilo\CoreBundle\Doctrine\Type\PostgreSqlBooleanType;
use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\MalformedDsnException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * config/packages/doctrine.yaml describes the historical MySQL/MariaDB connection (driver, PDO
 * options, table options and server version from the DATABASE_* variables). When DATABASE_URL is set
 * (SQLite and PostgreSQL, beta), the URL wins, and the settings that only make sense for MySQL
 * must not reach another driver: pdo_sqlite and pdo_pgsql reject the MySQL PDO attributes.
 *
 * With no DATABASE_URL, or a MySQL one, the parameters pass through untouched.
 */
#[AsDecorator('doctrine.dbal.connection_factory')]
final class PlatformAwareConnectionFactory
{
    private const MYSQL_DRIVERS = ['pdo_mysql', 'mysqli'];

    /**
     * The MySQL PDO attributes of doctrine.yaml (PDO::MYSQL_ATTR_INIT_COMMAND, PDO::MYSQL_ATTR_MULTI_STATEMENTS).
     */
    private const MYSQL_PDO_OPTIONS = [1002, 1013];

    private readonly DsnParser $dsnParser;

    public function __construct(
        #[AutowireDecorated]
        private readonly ConnectionFactory $inner,
    ) {
        $this->dsnParser = new DsnParser(ConnectionFactory::DEFAULT_SCHEME_MAP);
    }

    /**
     * @param array<string, mixed>  $params
     * @param array<string, string> $mappingTypes
     */
    public function createConnection(
        array $params,
        ?Configuration $config = null,
        ?EventManager $eventManager = null,
        array $mappingTypes = []
    ): Connection {
        if (self::isPostgreSql($params, $this->dsnParser)) {
            // PostgreSQL (beta): booleans are 0/1 SMALLINT, as the code (DQL and raw SQL) compares them with 1 and 0.
            Type::overrideType(Types::BOOLEAN, PostgreSqlBooleanType::class);
            // Case-insensitive identity columns (username, email, codes): see PortableSchemaListener.
            CitextType::register();
        }

        $connection = $this->inner->createConnection(self::adaptParameters($params, $this->dsnParser), $config, $eventManager, $mappingTypes);

        if (self::isOracle($params, $this->dsnParser)) {
            // Oracle (beta): a RAW(16) column cannot take the binary UUID as a character parameter; it is CHAR(36).
            // After the inner factory, which registers the types of the configuration (Symfony's "uuid") itself.
            Type::overrideType(OracleUuidType::NAME, OracleUuidType::class);
            // Oracle stores an empty string as NULL: the fields of the entities read it back as the empty string (the
            // "string" type stays as it is for the result of the functions, see OracleEntityTypesListener).
            foreach ([OracleStringType::NAME => OracleStringType::class, OracleTextType::NAME => OracleTextType::class] as $name => $class) {
                Type::hasType($name) ? Type::overrideType($name, $class) : Type::addType($name, $class);
            }
        }

        return $connection;
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function isPostgreSql(array $params, ?DsnParser $dsnParser = null): bool
    {
        return self::driverIsOneOf($params, ['pdo_pgsql', 'pgsql'], $dsnParser);
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function isOracle(array $params, ?DsnParser $dsnParser = null): bool
    {
        return self::driverIsOneOf($params, ['oci8', 'pdo_oci'], $dsnParser);
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string>         $drivers
     */
    private static function driverIsOneOf(array $params, array $drivers, ?DsnParser $dsnParser): bool
    {
        $driver = $params['driver'] ?? null;
        $url = $params['url'] ?? null;
        if (\is_string($url) && '' !== $url) {
            try {
                $driver = ($dsnParser ?? new DsnParser(ConnectionFactory::DEFAULT_SCHEME_MAP))->parse($url)['driver'] ?? $driver;
            } catch (MalformedDsnException) {
                return false;
            }
        }

        return \in_array($driver, $drivers, true);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function adaptParameters(array $params, ?DsnParser $dsnParser = null): array
    {
        $url = $params['url'] ?? null;
        if (!\is_string($url) || '' === $url) {
            return $params;
        }

        $dsnParser ??= new DsnParser(ConnectionFactory::DEFAULT_SCHEME_MAP);

        try {
            $parsed = $dsnParser->parse($url);
        } catch (MalformedDsnException) {
            // Let DBAL report the malformed URL.
            return $params;
        }

        if (\in_array($parsed['driver'] ?? 'pdo_mysql', self::MYSQL_DRIVERS, true)) {
            return $params;
        }

        foreach (self::MYSQL_PDO_OPTIONS as $option) {
            unset($params['driverOptions'][$option]);
        }
        if ([] === ($params['driverOptions'] ?? null)) {
            unset($params['driverOptions']);
        }

        // charset=utf8mb4, collation and ROW_FORMAT are MySQL table/connection settings; the URL may state its own charset.
        unset($params['defaultTableOptions']);
        if (!isset($parsed['charset'])) {
            unset($params['charset']);
        }

        // The pinned DATABASE_SERVER_VERSION is the MySQL one: only a version written in the URL applies
        // (SQLite has a single platform, whatever the version, so it never needs a connection to find it).
        if (!isset($parsed['serverVersion']) && 'pdo_sqlite' !== $parsed['driver']) {
            unset($params['serverVersion']);
        }

        return $params;
    }
}
