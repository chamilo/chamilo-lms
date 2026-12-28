<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Accounts imported from Moodle get a password that cannot be derived from the import time.
 */
final class MigrationMoodleChamiloLoadersTest extends TestCase
{
    public function testUsersLoaderGivesARandomPassword(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/plugin/MigrationMoodle/src/Loader/UsersLoader.php');

        $this->assertStringContainsString('bin2hex(random_bytes(32))', $source);
        $this->assertStringNotContainsString('md5(time())', $source);
    }
}
