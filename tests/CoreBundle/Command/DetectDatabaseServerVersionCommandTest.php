<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Command;

use Chamilo\CoreBundle\Command\DetectDatabaseServerVersionCommand;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Chamilo does not use .env.local, and the legacy pages only read .env: the version must go to .env.
 */
class DetectDatabaseServerVersionCommandTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/'.uniqid('detect-server-version-', true);
        (new Filesystem())->mkdir($this->projectDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testAddsTheVersionToEnvWithoutCreatingEnvLocal(): void
    {
        file_put_contents($this->projectDir.'/.env', "DATABASE_PASSWORD='secret'\nAPP_ENV='prod'\n");

        $this->assertSame(Command::SUCCESS, $this->runCommand()->getStatusCode());
        $this->assertSame(
            "DATABASE_PASSWORD='secret'\nAPP_ENV='prod'\nDATABASE_SERVER_VERSION='10.11.6-MariaDB'\n",
            file_get_contents($this->projectDir.'/.env')
        );
        $this->assertFileDoesNotExist($this->projectDir.'/.env.local');
    }

    public function testReplacesTheVersionInEnvAndLeavesEnvLocalAlone(): void
    {
        file_put_contents($this->projectDir.'/.env', "DATABASE_SERVER_VERSION='8.4.0'\nAPP_ENV='prod'\n");
        file_put_contents($this->projectDir.'/.env.local', "DATABASE_SERVER_VERSION='8.0.32'\n");

        $this->assertSame(Command::SUCCESS, $this->runCommand()->getStatusCode());
        $this->assertSame(
            "DATABASE_SERVER_VERSION='10.11.6-MariaDB'\nAPP_ENV='prod'\n",
            file_get_contents($this->projectDir.'/.env')
        );
        $this->assertSame(
            "DATABASE_SERVER_VERSION='8.0.32'\n",
            file_get_contents($this->projectDir.'/.env.local')
        );
    }

    public function testFailsWithoutAnEnvFile(): void
    {
        $this->assertSame(Command::FAILURE, $this->runCommand()->getStatusCode());
        $this->assertFileDoesNotExist($this->projectDir.'/.env');
        $this->assertFileDoesNotExist($this->projectDir.'/.env.local');
    }

    private function runCommand(): CommandTester
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('10.11.6-MariaDB');

        $tester = new CommandTester(new DetectDatabaseServerVersionCommand($connection, $this->projectDir));
        $tester->execute([]);

        return $tester;
    }
}
