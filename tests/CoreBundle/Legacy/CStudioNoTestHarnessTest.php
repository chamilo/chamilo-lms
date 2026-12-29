<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Plugin files are reachable by anyone through the web server: a developer test harness that writes to disk without
 * any check must not be shipped, and an upgraded installation must delete the copy it has.
 */
final class CStudioNoTestHarnessTest extends TestCase
{
    public function testTheTestHarnessIsNeitherShippedNorKeptOnUpgrade(): void
    {
        $root = \dirname(__DIR__, 3);
        $removed = json_decode((string) file_get_contents($root.'/UPDATE-METADATA.json'), true)['remove'];

        foreach (['test_src.php', 'test-fail.html', 'test_out.html'] as $file) {
            $path = 'public/plugin/CStudio/inc/'.$file;

            $this->assertFileDoesNotExist($root.'/'.$path);
            $this->assertContains($path, $removed);
        }

        // The library it exercised is still used by the editor.
        $this->assertFileExists($root.'/public/plugin/CStudio/inc/tranformSource.php');
    }
}
