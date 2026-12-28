<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Access guards of legacy pages that are plain scripts and cannot run in this harness.
 */
final class LegacyPageGuardsTripwireTest extends TestCase
{
    public function testTheMoodleMigrationPageIsForPlatformAdminsOnly(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/plugin/MigrationMoodle/admin.php');
        // With an argument, api_protect_admin_script() also admits session admins or HR managers.
        $this->assertMatchesRegularExpression('/^api_protect_admin_script\(\);/m', $source);
    }
}
