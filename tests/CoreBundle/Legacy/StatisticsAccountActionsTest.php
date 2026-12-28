<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * The zombie and duplicated user actions only change accounts the administrator may edit.
 */
final class StatisticsAccountActionsTest extends TestCase
{
    public function testBothReportsFilterTheAccountsTheyAct(): void
    {
        $main = __DIR__.'/../../../public/main/';

        foreach (['admin/statistics/index.php', 'inc/lib/zombie/zombie_report.class.php'] as $file) {
            $this->assertStringContainsString('Statistics::canChangeAccount(', (string) file_get_contents($main.$file), $file);
        }
    }
}
