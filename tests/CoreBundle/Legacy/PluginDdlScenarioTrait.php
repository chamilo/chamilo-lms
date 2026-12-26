<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use DAMA\DoctrineTestBundle\PHPUnit\PHPUnitExtension;
use RuntimeException;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Runs a DDL scenario of a plugin installer / updater / uninstaller in a child process (PluginDdlScenario.php):
 * DDL cannot run inside a test, it breaks the DAMA savepoint. The scenario prints its outcome as JSON (schema of the
 * tables involved plus whatever it observed), which is returned decoded.
 *
 * Tables left by a scenario are dropped by dropPluginDdlTables(), to be called from tearDownAfterClass(): a plugin table
 * with a foreign key to "user" would break the user-FK audit tests.
 */
trait PluginDdlScenarioTrait
{
    /**
     * @return array<string, mixed>
     */
    protected static function runDdlScenario(string $scenario, string $argument = ''): array
    {
        PluginTestDatabase::skipUnlessMySql();
        $script = __DIR__.'/PluginDdlScenario.php';
        exec('APP_ENV=test '.escapeshellarg(PHP_BINARY).' -d memory_limit=2G '.escapeshellarg($script).' '.escapeshellarg($scenario).('' !== $argument ? ' '.escapeshellarg($argument) : '').' 2>&1', $out, $status);
        $output = implode("\n", $out);
        // The updater of a plugin may render a page and exit: the report is what counts, not the exit status.
        if (1 !== preg_match('/##JSON##(.*)$/m', $output, $matches)) {
            throw new RuntimeException('Scenario '.$scenario.' failed (status '.$status.'): '.$output);
        }

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }

    protected static function dropPluginDdlTables(): void
    {
        if (!PluginTestDatabase::isMySql()) {
            return;
        }

        // DAMA 8 (PHPUnit 12) rolls the transaction of a test back when the next one starts, not when it ends: the one of
        // the last test is still open here and its metadata locks would make the child's DROP TABLE wait forever.
        PHPUnitExtension::rollBack();

        self::runDdlScenario('cleanup');
    }
}
