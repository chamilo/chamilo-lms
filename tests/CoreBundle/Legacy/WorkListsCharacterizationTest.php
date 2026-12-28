<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Submission titles are client-supplied file names: the grid and the alert e-mail render HTML.
 */
final class WorkListsCharacterizationTest extends TestCase
{
    public function testSubmissionTitlesAreEscapedBeforeBeingPrintedAsHtml(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/work/work.lib.php');

        $this->assertStringContainsString('api_htmlentities($assignment->getResourceNode()->getTitle(), ENT_QUOTES)', $source);
        $this->assertStringContainsString('api_htmlentities($workData[\'title\'], ENT_QUOTES)', $source);
    }
}
