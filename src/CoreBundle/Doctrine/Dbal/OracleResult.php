<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Dbal;

use Doctrine\DBAL\Driver\Middleware\AbstractResultMiddleware;
use Doctrine\DBAL\Driver\OCI8\Result as OCI8Result;
use Doctrine\DBAL\Driver\Result;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Oracle (beta) only: Oracle names the columns of a result in upper case ("SELECT id, title ..." gives ID and TITLE),
 * and the code that reads a raw statement (fetchAssociative(), the legacy Database::fetch_assoc()) asks for 'title'.
 * The names are given back in lower case, as every other database does.
 *
 * The ORM is the exception: it generates the aliases of its columns itself (ID_0, SCLR_3, DCTRN_COUNT) and, for Oracle,
 * looks them up in upper case, so a name of that shape is left as it is. A name written in mixed case (a quoted alias)
 * is left alone too.
 *
 * The driver also hands every number over as a string ("12"), where MySQL gives an int, and the legacy code passes
 * the value to functions typed as int. A column that Oracle describes as a whole number (NUMBER with scale 0, which
 * is what the schema makes of int, bigint, smallint and boolean, and what COUNT() returns) is given back as an int.
 * Only the description of the column decides: a text that happens to be made of digits stays a string.
 */
#[Exclude]
final class OracleResult extends AbstractResultMiddleware
{
    private const ORM_ALIAS = '/\A(?:[A-Z0-9_$]+_\d+|DCTRN_[A-Z0-9_]+)\z/';

    /**
     * @var array<string, string> the name given by Oracle => the name handed over
     */
    private static array $names = [];

    /**
     * @var array<string, true> the columns, as Oracle names them, that hold whole numbers
     */
    private array $integerColumns;

    /**
     * @param array<string, true>|null $integerColumns the whole number columns; read from the driver when not given
     */
    public function __construct(Result $result, ?array $integerColumns = null)
    {
        parent::__construct($result);
        $this->integerColumns = $integerColumns ?? self::integerColumnsOf($result);
    }

    public function fetchAssociative()
    {
        $row = parent::fetchAssociative();

        return false === $row ? false : self::fold($this->toIntegers($row));
    }

    public function fetchAllAssociative(): array
    {
        return array_map(fn (array $row): array => self::fold($this->toIntegers($row)), parent::fetchAllAssociative());
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function fold(array $row): array
    {
        $folded = [];
        foreach ($row as $name => $value) {
            $folded[self::$names[$name] ??= self::nameOf((string) $name)] = $value;
        }

        return $folded;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toIntegers(array $row): array
    {
        foreach ($this->integerColumns as $name => $_) {
            // The aliases of the ORM too: it does not cast the result of IDENTITY() or COUNT(), it gives what the driver gave.
            if (isset($row[$name]) && \is_string($row[$name]) && 1 === preg_match('/\A-?\d{1,18}\z/', $row[$name])) {
                $row[$name] = (int) $row[$name];
            }
        }

        return $row;
    }

    /**
     * @return array<string, true>
     */
    private static function integerColumnsOf(Result $result): array
    {
        if (!\function_exists('oci_num_fields')) {
            return [];
        }

        // The result may be wrapped by other middlewares: go down to the one of the driver.
        $statement = null;
        for ($depth = 0; $depth < 8 && null === $statement; ++$depth) {
            if ($result instanceof OCI8Result) {
                $property = new ReflectionProperty(OCI8Result::class, 'statement');
                $statement = $property->getValue($result);

                break;
            }
            if (!$result instanceof AbstractResultMiddleware) {
                return [];
            }
            $inner = (new ReflectionProperty(AbstractResultMiddleware::class, 'wrappedResult'))->getValue($result);
            if (!$inner instanceof Result) {
                return [];
            }
            $result = $inner;
        }
        if (!\is_resource($statement)) {
            return [];
        }

        $columns = [];
        for ($index = 1, $count = oci_num_fields($statement); $index <= $count; ++$index) {
            $name = (string) oci_field_name($statement, $index);
            if ('NUMBER' === oci_field_type($statement, $index) && 0 === oci_field_scale($statement, $index)) {
                $columns[$name] = true;
            }
        }

        return $columns;
    }

    private static function nameOf(string $name): string
    {
        if ($name !== strtoupper($name) || 1 === preg_match(self::ORM_ALIAS, $name)) {
            return $name;
        }

        return strtolower($name);
    }
}
