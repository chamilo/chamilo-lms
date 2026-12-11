<?php

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use const T_CONSTANT_ENCAPSED_STRING;
use const T_ENCAPSED_AND_WHITESPACE;
use const T_VARIABLE;
use const T_WHITESPACE;

/**
 * The CStudio plugin talks to the database through the VirtualDatabase gateway with bound parameters only: no raw
 * Database::query(), no result-resource helpers, and no SQL string that has a PHP variable interpolated or
 * concatenated into it (the only names allowed there are the table and column list constants of the plugin itself).
 */
final class CStudioNoRawSqlTripwireTest extends TestCase
{
    private const SQL = '/\b(SELECT\s.+\sFROM|UPDATE\s+\S+\s+SET|DELETE\s+FROM|INSERT\s+INTO|WHERE\s|ORDER\s+BY|LIMIT\s)/is';
    private const ALLOWED_VARIABLES = ['$table', '$columns'];

    /**
     * @return string[]
     */
    private static function pluginFiles(): array
    {
        $root = \dirname(__DIR__, 3).'/public/plugin/CStudio';
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            // vendor/ is third-party code; the plugin's own files are all the others.
            if ('php' === $file->getExtension() && !str_contains($file->getPathname(), '/vendor/')) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @return string[] "file:line text" of every SQL string with a foreign variable in it
     */
    private static function interpolatedSql(string $source, string $file): array
    {
        $found = [];
        $tokens = token_get_all($source);
        $count = \count($tokens);
        $inQuote = false;
        $parts = [];
        $variables = [];
        $line = 0;
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if ('"' === $token) {
                if (!$inQuote) {
                    $inQuote = true;
                    $parts = [];
                    $variables = [];
                } else {
                    $inQuote = false;
                    $foreign = array_diff($variables, self::ALLOWED_VARIABLES);
                    if ([] !== $foreign && 1 === preg_match(self::SQL, implode('', $parts))) {
                        $found[] = $file.':'.$line.' '.trim(implode('', $parts)).' '.implode(',', $foreign);
                    }
                }

                continue;
            }
            if (!\is_array($token)) {
                continue;
            }
            $line = $token[2];
            if ($inQuote) {
                if (T_ENCAPSED_AND_WHITESPACE === $token[0]) {
                    $parts[] = $token[1];
                } elseif (T_VARIABLE === $token[0]) {
                    $variables[] = $token[1];
                }

                continue;
            }
            if (T_CONSTANT_ENCAPSED_STRING === $token[0] && 1 === preg_match(self::SQL, $token[1])) {
                // 'SELECT ... = '.$value
                $j = $i + 1;
                while ($j < $count && \is_array($tokens[$j]) && T_WHITESPACE === $tokens[$j][0]) {
                    ++$j;
                }
                if ($j < $count && '.' === $tokens[$j]) {
                    ++$j;
                    while ($j < $count && \is_array($tokens[$j]) && T_WHITESPACE === $tokens[$j][0]) {
                        ++$j;
                    }
                    if ($j < $count && \is_array($tokens[$j]) && T_VARIABLE === $tokens[$j][0] && !\in_array($tokens[$j][1], self::ALLOWED_VARIABLES, true)) {
                        $found[] = $file.':'.$line.' '.$token[1].' . '.$tokens[$j][1];
                    }
                }
            }
        }

        return $found;
    }

    public function testNoSqlStringHasARequestValueBuiltIntoIt(): void
    {
        $found = [];
        foreach (self::pluginFiles() as $file) {
            $found = array_merge($found, self::interpolatedSql((string) file_get_contents($file), basename($file)));
        }

        $this->assertSame([], $found);
    }

    public function testTheTripwireSeesAnInterpolatedStringAndAConcatenatedOne(): void
    {
        $this->assertNotSame([], self::interpolatedSql('<?php $s = "SELECT a FROM t WHERE id = $id";', 'x.php'));
        $this->assertNotSame([], self::interpolatedSql("<?php \$s = 'SELECT a FROM t WHERE id = '.\$id;", 'x.php'));
        $this->assertSame([], self::interpolatedSql('<?php $s = "SELECT a FROM $table WHERE id = :id";', 'x.php'));
    }

    public function testTheLegacyRawEntryPointsAreGone(): void
    {
        $forbidden = '/Database::(query|fetch_array|fetch_row|fetch_assoc|insert_id|escape_string|insert|update|delete)\s*\(|->(query_to_array|get_value_by_query|moo_correct_sql|insert_id)\s*\(|\$(VDB\w*|virtualDatabase)->(query|insert|update)\s*\(|oel_escape_string\s*\(/';
        $found = [];
        foreach (self::pluginFiles() as $file) {
            if ('functions.php' === basename($file) && str_contains($file, '/ajax/inc/')) {
                continue; // defines oel_escape_string(), still used by nothing but kept for the plugin's own helpers
            }
            foreach (file($file) as $number => $text) {
                if (1 === preg_match($forbidden, $text) && !str_starts_with(ltrim($text), '//') && !str_starts_with(ltrim($text), '*')) {
                    $found[] = basename($file).':'.($number + 1).' '.trim($text);
                }
            }
        }

        $this->assertSame([], $found);
    }
}
