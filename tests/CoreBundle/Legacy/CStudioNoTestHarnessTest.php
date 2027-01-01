<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Plugin files are reachable by anyone through the web server: a developer test harness that writes to disk without
 * any check must not be shipped.
 */
final class CStudioNoTestHarnessTest extends TestCase
{
    public function testTheTestHarnessIsNeitherShipped(): void
    {
        $root = \dirname(__DIR__, 3);
        foreach (['test_src.php', 'test-fail.html', 'test_out.html'] as $file) {
            $path = 'public/plugin/CStudio/inc/'.$file;

            $this->assertFileDoesNotExist($root.'/'.$path);
        }

        // The library it exercised is still used by the editor.
        $this->assertFileExists($root.'/public/plugin/CStudio/inc/tranformSource.php');
    }
}
