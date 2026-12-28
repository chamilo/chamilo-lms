<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * A calendar description is rich text shown to other users: it is sanitized before being saved.
 */
final class LearningCalendarPluginCharacterizationTest extends TestCase
{
    public function testBothSaveActionsSanitizeTheDescription(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/plugin/LearningCalendar/start.php');

        $this->assertSame(
            2,
            substr_count($source, "'description' => Security::remove_XSS((string) \$values['description'])")
        );
    }
}
