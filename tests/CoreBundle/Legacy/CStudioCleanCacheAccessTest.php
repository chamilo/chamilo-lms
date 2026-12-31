<?php

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * cleancache.php of the CStudio editor deletes the projects (and their cached files) of every course whose learning
 * path no longer exists, platform-wide. A teacher who can edit one course must not be able to trigger it: it is
 * limited to platform administrators.
 */
final class CStudioCleanCacheAccessTest extends TestCase
{
    public function testTheCleanUpIsLimitedToPlatformAdministrators(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/plugin/CStudio/editor/import-project/cleancache.php');

        $this->assertStringContainsString('!$VDB->w_is_platform_admin()', $source);
        $this->assertStringNotContainsString('w_api_is_allowed_to_edit', $source, 'editing rights in one course are not enough');
        $this->assertLessThan(
            strpos($source, 'deleteDirectory('),
            strpos($source, 'w_is_platform_admin()'),
            'the access check comes before any deletion'
        );
    }
}
