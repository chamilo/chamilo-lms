<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine\Orm;

use Chamilo\CoreBundle\Doctrine\Orm\PlatformAwareQuoteStrategy;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\DefaultQuoteStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * On Oracle an unquoted identifier is folded to upper case, so a name the mapping quotes has to be quoted in upper
 * case to be the same column as the one the raw SQL of the legacy code writes bare. Every other platform must get
 * exactly what the ORM's own strategy gives.
 */
final class PlatformAwareQuoteStrategyTest extends TestCase
{
    public function testOracleQuotesInUpperCase(): void
    {
        $strategy = new PlatformAwareQuoteStrategy();
        $platform = new OraclePlatform();
        $metadata = $this->metadata();

        self::assertSame('"LEVEL"', $strategy->getColumnName('level', $metadata, $platform));
        self::assertSame('"USER"', $strategy->getTableName($metadata, $platform));
        self::assertSame('title', $strategy->getColumnName('title', $metadata, $platform), 'An unquoted name stays as it is.');
    }

    #[DataProvider('otherPlatformProvider')]
    public function testOtherPlatformsGetTheDefaultStrategyResult(AbstractPlatform $platform): void
    {
        $strategy = new PlatformAwareQuoteStrategy();
        $default = new DefaultQuoteStrategy();
        $metadata = $this->metadata();

        self::assertSame($default->getColumnName('level', $metadata, $platform), $strategy->getColumnName('level', $metadata, $platform));
        self::assertSame($default->getTableName($metadata, $platform), $strategy->getTableName($metadata, $platform));
        self::assertSame($default->getIdentifierColumnNames($metadata, $platform), $strategy->getIdentifierColumnNames($metadata, $platform));
    }

    /**
     * @return iterable<string, array{AbstractPlatform}>
     */
    public static function otherPlatformProvider(): iterable
    {
        yield 'MySQL' => [new MySQLPlatform()];

        yield 'PostgreSQL' => [new PostgreSQLPlatform()];
    }

    private function metadata(): ClassMetadata
    {
        $metadata = new ClassMetadata(stdClass::class);
        $metadata->setPrimaryTable(['name' => 'user', 'quoted' => true]);
        $metadata->mapField(['fieldName' => 'id', 'columnName' => 'id', 'type' => 'integer', 'id' => true]);
        $metadata->mapField(['fieldName' => 'level', 'columnName' => 'level', 'type' => 'integer', 'quoted' => true]);
        $metadata->mapField(['fieldName' => 'title', 'columnName' => 'title', 'type' => 'string']);

        return $metadata;
    }
}
