<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * get_migration_status.php and migrate.php have no authentication of their own, so both must
 * refuse to run once the platform is installed and up to date.
 *
 * Executing either legacy script in-process is not practical here: both exit()/die() on the locked
 * path and read the real environment/database, which a unit test must not depend on. As with other
 * legacy pages in this test tree (see MyStudentsTrackingAccessTest), the fix is pinned by source:
 * the guard must be present, in the same shape as migrate.php's, and it must run BEFORE
 * checkMigrationStatus() so no internal state is ever read for a locked request.
 */
final class GetMigrationStatusInstallerLockTest extends TestCase
{
    public function testTheInstallerLockGuardRunsBeforeCheckMigrationStatus(): void
    {
        $source = (string) file_get_contents(
            __DIR__.'/../../../public/main/install/get_migration_status.php'
        );
        self::assertNotSame('', $source, 'get_migration_status.php is missing');

        self::assertStringContainsString('if (isInstallerLocked()) {', $source);
        self::assertStringContainsString('http_response_code(409);', $source);

        $guardPos = strpos($source, 'if (isInstallerLocked()) {');
        $checkPos = strpos($source, 'checkMigrationStatus()');

        self::assertIsInt($guardPos);
        self::assertIsInt($checkPos);
        self::assertGreaterThan(
            $guardPos,
            $checkPos,
            'the installer-lock guard must run before checkMigrationStatus() leaks any internal state'
        );
    }

    /**
     * The locked response must match migrate.php's own shape (status code and JSON keys), for
     * consistency between the two sibling endpoints.
     */
    public function testTheLockedResponseShapeMatchesMigratePhp(): void
    {
        $migrationStatusSource = (string) file_get_contents(
            __DIR__.'/../../../public/main/install/get_migration_status.php'
        );
        $migrateSource = (string) file_get_contents(__DIR__.'/../../../public/main/install/migrate.php');
        self::assertNotSame('', $migrateSource, 'migrate.php is missing');

        foreach (
            [
                "'status' => false,",
                "'message' => 'Chamilo is already installed.',",
                "'progress_percentage' => 0,",
                "'current_migration' => '',",
                "'redirect_to_step7' => false,",
            ] as $expectedFragment
        ) {
            self::assertStringContainsString($expectedFragment, $migrationStatusSource);
            self::assertStringContainsString(
                $expectedFragment,
                $migrateSource,
                'get_migration_status.php\'s locked response must match migrate.php\'s own shape'
            );
        }
    }
}
