<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * legacy-ajax-07 #8: plugin.ajax.php?a=list_documents echoed the SERVER's own absolute filesystem
 * path ($sysBase.'/var/upload/resource'.$relPath) in the "url" field of every listed document, to
 * any course teacher calling this action -- disclosing the application's install layout. It now
 * resolves a proper web-reachable download URL through the existing resource routing system
 * (ResourceRepository::getResourceFileDownloadUrl(), already used elsewhere in the codebase for
 * exactly this), while still using the disk path only internally for the existence/size checks.
 *
 * Source-pin: list_documents is a single long try{} block with no isolated action dispatch to
 * bootstrap in a unit test the way the other legacy-ajax fixes in this batch could; the route this
 * now goes through (chamilo_core_resource_download) was confirmed registered and returning a
 * relative path ("/r/{tool}/{type}/{id}/download") via `bin/console debug:router`.
 */
final class PluginAjaxListDocumentsPathLeakTest extends TestCase
{
    public function testListDocumentsNoLongerEchoesTheDiskPath(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/plugin.ajax.php');

        $case = strpos($source, "if (\$action === 'list_documents') {");
        $this->assertNotFalse($case);

        $diskPathBuilt = strpos($source, '$diskPath = $sysBase', $case);
        $existenceCheck = strpos($source, 'is_file($diskPath) || !is_readable($diskPath)', $case);
        $downloadUrlCall = strpos($source, 'getResourceFileDownloadUrl($doc)', $case);
        $urlField = strpos($source, "'url'      => \$docRepo->getResourceFileDownloadUrl(\$doc)", $case);
        $sizeStillUsesDiskPath = strpos($source, '@filesize($diskPath)', $case);

        $this->assertNotFalse($diskPathBuilt, 'the disk path must still be computed for the existence/size checks');
        $this->assertNotFalse($existenceCheck, 'the existence check on disk must be preserved');
        $this->assertNotFalse($downloadUrlCall, 'list_documents must resolve the URL through getResourceFileDownloadUrl(), not the raw disk path');
        $this->assertNotFalse($urlField, 'the "url" field must come from getResourceFileDownloadUrl(), not $diskPath');
        $this->assertNotFalse($sizeStillUsesDiskPath, 'the size field may still read the real file from disk');

        // The raw disk path must never be assigned to the "url" field again.
        $this->assertStringNotContainsString("'url'      => \$diskPath", $source);
    }
}
