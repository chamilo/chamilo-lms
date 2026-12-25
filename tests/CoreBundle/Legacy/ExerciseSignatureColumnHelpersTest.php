<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Database;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\Type;
use ExerciseSignaturePlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * Pins how the ExerciseSignature plugin inserts a row into extra_field_values without knowing its exact columns: the
 * columns are read from the schema, and a mandatory column it has no value for gets a neutral one by its type.
 * The private helpers are called by reflection; the expectations are the ones of the SHOW COLUMNS based version.
 */
final class ExerciseSignatureColumnHelpersTest extends PluginCharacterizationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once api_get_path(SYS_PLUGIN_PATH).'ExerciseSignature/lib/ExerciseSignature.php';
    }

    /**
     * @param array<string, mixed> $options
     * @param mixed                $default
     */
    #[DataProvider('columns')]
    public function testAColumnIsClassifiedByItsDefinition(string $type, array $options, $default, bool $allowsMissing, bool $autoIncrement): void
    {
        $column = new Column('c', Type::getType($type), $options);

        $value = $this->call('getDefaultValueForRequiredColumn', $column);
        if ('DATETIME' === $default) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}/', (string) $value);
        } else {
            $this->assertSame($default, $value);
        }
        $this->assertSame($allowsMissing, $this->call('columnAllowsMissingValue', $column));
        $this->assertSame($autoIncrement, $this->call('isAutoIncrementColumn', $column));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, mixed, bool, bool}>
     */
    public static function columns(): iterable
    {
        yield 'int' => ['integer', ['notnull' => true], 0, false, false];

        yield 'unsigned bigint' => ['bigint', ['notnull' => true, 'unsigned' => true], 0, false, false];

        yield 'tinyint(1)' => ['boolean', ['notnull' => true], 0, false, false];

        yield 'decimal' => ['decimal', ['notnull' => true, 'precision' => 10, 'scale' => 2], 0, false, false];

        yield 'float' => ['float', ['notnull' => true], 0, false, false];

        yield 'datetime' => ['datetime', ['notnull' => true], 'DATETIME', false, false];

        yield 'date' => ['date', ['notnull' => true], 'DATETIME', false, false];

        yield 'time' => ['time', ['notnull' => true], 'DATETIME', false, false];

        yield 'varchar' => ['string', ['notnull' => true, 'length' => 255], '', false, false];

        yield 'longtext' => ['text', ['notnull' => true], '', false, false];

        yield 'binary' => ['binary', ['notnull' => true, 'length' => 16], '', false, false];

        yield 'nullable' => ['integer', ['notnull' => false], 0, true, false];

        yield 'with a default' => ['integer', ['notnull' => true, 'default' => 5], 0, true, false];

        yield 'empty string default' => ['string', ['notnull' => true, 'default' => '', 'length' => 10], '', true, false];

        yield 'auto increment' => ['integer', ['notnull' => true, 'autoincrement' => true], 0, false, true];
    }

    public function testTheColumnsOfTheValuesTableAreReadFromTheSchema(): void
    {
        $columns = $this->call('getExtraFieldValueColumns');

        $this->assertSame(['id', 'field_id', 'asset_id', 'field_value', 'item_id', 'comment', 'created_at', 'updated_at'], array_keys($columns));
        // DBAL does not read an Oracle identity column (a sequence and a trigger) as an auto increment one: a known
        // limit of this plugin on Oracle, where it would try to give the id itself.
        if (!Database::getManager()->getConnection()->getDatabasePlatform() instanceof OraclePlatform) {
            $this->assertTrue($this->call('isAutoIncrementColumn', $columns['id']));
        }
        $this->assertFalse($this->call('columnAllowsMissingValue', $columns['item_id']), 'mandatory, no default');
        $this->assertTrue($this->call('columnAllowsMissingValue', $columns['field_value']));
        $this->assertFalse($this->call('columnAllowsMissingValue', $columns['created_at']));
    }

    /**
     * @return mixed
     */
    private function call(string $method, mixed ...$arguments)
    {
        $reflection = new ReflectionMethod(ExerciseSignaturePlugin::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke(null, ...$arguments);
    }
}
