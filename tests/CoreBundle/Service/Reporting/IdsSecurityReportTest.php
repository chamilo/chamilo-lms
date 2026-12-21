<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Service\Reporting\IdsSecurityReport;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\KernelInterface;

use const JSON_THROW_ON_ERROR;

final class IdsSecurityReportTest extends TestCase
{
    private string $directory;
    private IdsSecurityReport $report;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/chamilo-ids-report-'.bin2hex(random_bytes(8));
        mkdir($this->directory.'/ids', 0o700, true);
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getLogDir')->willReturn($this->directory);
        $this->report = new IdsSecurityReport($kernel);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/ids/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory.'/ids');
        rmdir($this->directory);
    }

    public function testPaginationAndPrivacyAcrossRotations(): void
    {
        $path = $this->directory.'/ids/ids_events.log';
        file_put_contents($path.'.2', "[2026-12-15 10:00:00] [XSS] [IP 192.0.2.1] [URI /old] [PARAM q] Secret OLD\n");
        file_put_contents($path, "[2026-12-17 10:00:00] [SCANNER] [IP 192.0.2.2] [URI /path] [PARAM q] Secret FIRST\n".str_repeat('x', 130000)."\n[2026-12-17 11:00:00] [XSS] [IP 192.0.2.1] [URI /?token=PRIVATE] [PARAM q] Secret LAST");
        $today = new DateTimeImmutable('2026-12-17');
        $first = $this->report->page(1, 1, [], false, $today);
        self::assertSame(3, $first['total']);
        self::assertSame('2026-12-17 11:00:00', $first['items'][0]['date']);
        self::assertSame('SCANNER', $this->report->page(2, 1, [], false, $today)['items'][0]['type']);
        self::assertSame('2026-12-15 10:00:00', $this->report->page(3, 1, [], false, $today)['items'][0]['date']);
        self::assertSame(['192.0.2.1', '192.0.2.2'], array_column($first['stats']['topIps'], 'ip'));
        self::assertSame(['2026-12-15' => 1, '2026-12-17' => 2], $first['stats']['byDay']);
        self::assertStringNotContainsString('PRIVATE', json_encode($first, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('Secret', json_encode($first, JSON_THROW_ON_ERROR));
        $filtered = $this->report->page(1, 25, ['type' => 'xss', 'from' => '2026-12-17'], false, $today);
        self::assertSame(1, $filtered['total']);
        self::assertSame($first['stats'], $filtered['stats']);
        $hidden = $this->report->page(1, 25, ['ip' => '192.0.2.99'], true, $today);
        self::assertSame(3, $hidden['total']);
        self::assertSame([null, null, null], array_column($hidden['items'], 'ip'));
        self::assertSame([], $hidden['stats']['topIps']);
        self::assertStringNotContainsString('192.0.2.', json_encode($hidden, JSON_THROW_ON_ERROR));
    }

    public function testMissingLogsAreAnEmptyReport(): void
    {
        $result = $this->report->page(1, 25, [], false);
        self::assertSame(0, $result['total']);
        self::assertSame([], $result['items']);
    }
}
