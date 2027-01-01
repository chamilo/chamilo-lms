<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\Service\Exercise\QtiImportHtmlSanitizer;
use PHPUnit\Framework\TestCase;

final class QtiImportHtmlSanitizerTest extends TestCase
{
    /**
     * Blanks written with another separator survive too, "<" inside a blank is escaped, and a blank
     * placed inside an attribute can't close it.
     */
    public function testFillBlanksSanitizerKeepsOtherSeparatorsAndEscapesBlanks(): void
    {
        self::assertSame(
            ['Use {word} and {a&lt;b} here <img src="x.png" alt="{q&quot; onerror=&quot;alert(1)}" />::4,1,2:150,150,150:1@0', 7.0],
            QtiImportHtmlSanitizer::sanitizeFillBlanksAnswer('Use {word} and {a<b} here <img src="x.png" alt="{q" onerror="alert(1)}">::4,1,2:150,150,150:1@0', 7.0)
        );
        self::assertSame(
            ['<b>[x]</b> &amp; [y||z]::1,1:200,200:0@0', 2.0],
            QtiImportHtmlSanitizer::sanitizeFillBlanksAnswer('<b onmouseover="alert(1)">[x]</b> & [y||z]::1,1:200,200:0@0', 2.0)
        );
    }
}
