<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

use const PREG_OFFSET_CAPTURE;

final class BuyCoursesSalesCharacterizationTest extends TestCase
{
    public function testEveryCallerRegistersPayoutsOnlyForANewlyCompletedSale(): void
    {
        $files = glob(__DIR__.'/../../../public/plugin/BuyCourses/src/*.php') ?: [];
        $calls = 0;
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all('/^[ \t]*\$plugin->store(Subscription)?Payouts\(/m', $source, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [, $offset]) {
                ++$calls;
                $this->assertStringContainsString(
                    'if ($newlyCompleted) {',
                    substr($source, max(0, $offset - 120), 120),
                    basename($file)
                );
            }
        }
        $this->assertGreaterThanOrEqual(7, $calls);
    }
}
