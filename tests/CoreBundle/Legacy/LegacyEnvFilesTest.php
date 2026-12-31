<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * The legacy pages and Symfony must read the same configuration files, or the two parts of one platform work with
 * different settings, such as another database server version.
 *
 * It runs the real public/main/inc/global.inc.php and bin/console, each in its own process, in a temporary project
 * whose kernel only prints the configuration it was started with.
 */
class LegacyEnvFilesTest extends TestCase
{
    private const VARIABLES = ['APP_ENV', 'APP_DEBUG', 'DATABASE_HOST', 'DATABASE_SERVER_VERSION'];

    private string $projectDir;

    protected function setUp(): void
    {
        $root = \dirname(__DIR__, 3);
        $this->projectDir = sys_get_temp_dir().'/'.uniqid('legacy-env-files-', true);

        $filesystem = new Filesystem();
        foreach (['public/main/inc/global.inc.php', 'bin/console', 'vendor/autoload_runtime.php'] as $file) {
            $filesystem->copy($root.'/'.$file, $this->projectDir.'/'.$file);
        }

        $filesystem->dumpFile($this->projectDir.'/vendor/autoload.php', \sprintf(
            "<?php\nrequire_once __DIR__.'/kernel.php';\n\nreturn require %s;\n",
            var_export($root.'/vendor/autoload.php', true)
        ));
        $filesystem->dumpFile($this->projectDir.'/vendor/kernel.php', \sprintf(
            <<<'PHP'
                <?php
                namespace Chamilo;

                class Kernel
                {
                    public function __construct(string $environment, bool $debug)
                    {
                        $values = ['kernel environment' => $environment];
                        foreach (%s as $name) {
                            $values[$name] = $_ENV[$name] ?? $_SERVER[$name] ?? null;
                        }
                        echo json_encode($values);

                        exit(0);
                    }
                }
                PHP,
            var_export(self::VARIABLES, true)
        ));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $environment
     */
    #[DataProvider('provideConfigurations')]
    public function testLegacyPagesReadTheSameFilesAsSymfony(array $files, array $environment, string $expectedVersion): void
    {
        foreach ($files as $name => $contents) {
            file_put_contents($this->projectDir.'/'.$name, $contents);
        }

        $symfony = $this->readConfiguration('bin/console', $environment);
        $legacy = $this->readConfiguration('public/main/inc/global.inc.php', $environment);

        $this->assertSame($expectedVersion, $symfony['DATABASE_SERVER_VERSION']);
        $this->assertSame($symfony, $legacy);
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>, string}>
     */
    public static function provideConfigurations(): iterable
    {
        $env = "APP_ENV='prod'\nAPP_DEBUG='0'\nDATABASE_HOST='db'\nDATABASE_SERVER_VERSION='from-env'\n";
        $local = "DATABASE_SERVER_VERSION='from-env-local'\n";

        yield '.env alone' => [['.env' => $env], [], 'from-env'];

        yield '.env.local' => [['.env' => $env, '.env.local' => $local], [], 'from-env-local'];

        yield '.env.local that changes the environment' => [
            [
                '.env' => $env,
                '.env.local' => "APP_ENV='dev'\n",
                '.env.dev' => "DATABASE_SERVER_VERSION='from-env-dev'\n",
            ],
            [],
            'from-env-dev',
        ];

        yield '.env of the environment' => [
            ['.env' => $env, '.env.local' => $local, '.env.prod' => "DATABASE_SERVER_VERSION='from-env-prod'\n"],
            [],
            'from-env-prod',
        ];

        yield '.env.local.php of composer dump-env' => [
            [
                '.env' => $env,
                '.env.local.php' => "<?php return ['APP_ENV' => 'prod', 'DATABASE_SERVER_VERSION' => 'from-dump-env'];\n",
            ],
            [],
            'from-dump-env',
        ];

        yield 'environment variable' => [
            ['.env' => $env, '.env.local' => $local],
            ['DATABASE_SERVER_VERSION' => 'from-environment'],
            'from-environment',
        ];

        yield 'test environment, without .env.local' => [
            ['.env' => $env, '.env.local' => $local, '.env.test' => "DATABASE_HOST='test-db'\n"],
            ['APP_ENV' => 'test'],
            'from-env',
        ];
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array<string, string|null>
     */
    private function readConfiguration(string $script, array $environment): array
    {
        // The variables of the PHPUnit process itself must not reach the script.
        $unset = array_fill_keys(array_keys(getenv() + $_ENV + $_SERVER), false);

        $process = new Process([PHP_BINARY, $this->projectDir.'/'.$script], $this->projectDir, $environment + $unset);
        $process->mustRun();

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }
}
