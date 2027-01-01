<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Exercise;

use Chamilo\CoreBundle\Service\Exercise\QtiImportHtmlSanitizer;
use PHPUnit\Framework\TestCase;

final class QtiImportHtmlSanitizerTest extends TestCase
{
    /**
     * Matching answers are displayed without filtering, so active content of an uploaded package
     * must not reach the database.
     */
    public function testActiveContentIsRemovedAndFormattingKept(): void
    {
        self::assertSame(
            '<b>Bold</b><img src="x.png" alt="x.png" />',
            QtiImportHtmlSanitizer::sanitize('<b>Bold</b><img src="x.png" onerror="alert(1)"><script>alert(2)</script>')
        );
        self::assertSame('<a>Link</a>', QtiImportHtmlSanitizer::sanitize('<a href="javascript:alert(3)">Link</a>'));
    }
}
