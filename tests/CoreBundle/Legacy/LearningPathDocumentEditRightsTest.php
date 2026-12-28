<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Editing a learning path does not give the right to rewrite any document.
 */
final class LearningPathDocumentEditRightsTest extends TestCase
{
    public function testEditDocumentChecksTheDocumentItself(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/lp/learnpath.class.php');

        $this->assertStringContainsString("isGranted('EDIT', \$document->getResourceNode())", $source);
    }
}
