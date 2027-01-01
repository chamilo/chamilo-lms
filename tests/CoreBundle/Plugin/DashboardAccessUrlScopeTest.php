<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Plugin;

use PHPUnit\Framework\TestCase;

/**
 * On a multi-URL platform the Dashboard plugin page only counts and lists what belongs to the current access URL.
 */
final class DashboardAccessUrlScopeTest extends TestCase
{
    public function testCountsAndListsStayInsideTheAccessUrl(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/plugin/Dashboard/admin.php');

        $this->assertStringContainsString('api_is_multiple_url_enabled() ? api_get_current_access_url_id() : null', $source);
        $this->assertStringContainsString("dashboard_count_table(\$connection, 'user', '', \$accessUrlId)", $source);
        $this->assertStringContainsString('dashboard_access_url_condition($table, $accessUrlId)', $source);
    }
}
