<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Service\Reporting\FileIntegrityReportView;
use PHPUnit\Framework\TestCase;

use const JSON_THROW_ON_ERROR;

final class FileIntegrityReportViewTest extends TestCase
{
    public function testOnlyPathsAndPublicReportFieldsAreExposed(): void
    {
        $view = FileIntegrityReportView::report([
            'at' => 123,
            'added' => ['src/example.php' => ['sha256' => 'secret-hash', 'size' => 8]],
            'modified' => ['config/a.yaml' => ['old' => 'old-hash', 'new' => 'new-hash']],
            'permissionsChanged' => ['bin/console' => ['old' => '0644', 'new' => '0755', 'hidden' => 'secret']],
            'unreadable' => ['secret-path'],
            'manifest' => ['hidden'],
            'truncated' => true,
            'addedCount' => 4,
        ]);
        self::assertSame(['src/example.php'], $view['added']);
        self::assertSame(['config/a.yaml'], $view['modified']);
        self::assertSame([['path' => 'bin/console', 'old' => '0644', 'new' => '0755']], $view['permissionsChanged']);
        self::assertSame(4, $view['addedCount']);
        self::assertSame(1, $view['permissionsChangedCount']);
        self::assertSame(1, $view['unreadableCount']);
        self::assertArrayNotHasKey('manifest', $view);
        self::assertStringNotContainsString('hash', json_encode($view, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('secret', json_encode($view, JSON_THROW_ON_ERROR));
    }

    public function testHistoryAndRunStatusKeepTheirExistingShapes(): void
    {
        $history = FileIntegrityReportView::report(['deleted' => ['src/a.php']], true);
        self::assertSame(['src/a.php'], $history['deleted']);
        self::assertSame(1, $history['deletedCount']);
        self::assertNull(FileIntegrityReportView::runStatus(null));
        $status = FileIntegrityReportView::runStatus(['pid' => 123, 'items' => ['src', 'config'], 'completed' => [['name' => 'src', 'files' => 3]], 'alive' => true]);
        self::assertSame(2, $status['total']);
        self::assertSame([['name' => 'src', 'files' => 3]], $status['completed']);
        self::assertTrue($status['alive']);
        self::assertArrayNotHasKey('pid', $status);
    }
}
