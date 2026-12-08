<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\EventSubscriber\UploadedFileValidationSubscriber;
use Chamilo\CoreBundle\Security\Upload\UploadFilenamePolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use const UPLOAD_ERR_OK;

final class BbbAnalyticsUploadValidationTest extends TestCase
{
    private const string SCRIPT = '/plugin/Bbb/analytics.php';

    #[DataProvider('uploadCases')]
    public function testScopedJsonAdmission(string $path, string $field, string $filename, string $listType, string $skip, bool $expected, string $action = 'import', bool $direct = true): void
    {
        $temporaryFile = tempnam(sys_get_temp_dir(), 'bbb_analytics_test_');
        self::assertNotFalse($temporaryFile);
        file_put_contents($temporaryFile, '{}');

        try {
            $script = $direct ? self::SCRIPT : '/index.php';
            $request = Request::create($path, 'POST', ['analytics_action' => $action], [], [], [
                'SCRIPT_NAME' => $script,
                'PHP_SELF' => $script,
                'SCRIPT_FILENAME' => \dirname(__DIR__, 3).'/public'.$script,
            ]);
            $request->files->set($field, new UploadedFile($temporaryFile, $filename, 'application/json', UPLOAD_ERR_OK, true));
            $settings = $this->createMock(SettingsManager::class);
            $settings->method('getSetting')->willReturnCallback(static fn (string $key, mixed ...$unused): mixed => match ($key) {
                'document.upload_extensions_list_type' => $listType,
                'document.upload_extensions_skip' => $skip,
                'document.upload_extensions_whitelist' => '',
                'document.upload_extensions_blacklist' => 'json',
                'document.upload_extensions_replace_by' => 'txt',
                'editor.enabled_support_svg' => 'false',
                default => '',
            });
            if (!$expected) {
                $this->expectException(BadRequestHttpException::class);
            }
            $subscriber = new UploadedFileValidationSubscriber(new UploadFilenamePolicy($settings));
            $subscriber->onKernelRequest(new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
            self::assertSame($filename, $request->files->get($field)->getClientOriginalName());
        } finally {
            @unlink($temporaryFile);
        }
    }

    public static function uploadCases(): iterable
    {
        $path = self::SCRIPT.'?admin=1&meeting_id=8';

        yield 'direct legacy import' => [$path, 'analytics_file', 'report.json', 'whitelist', 'true', true];

        yield 'whitelist replacement mode' => [$path, 'analytics_file', 'report.json', 'whitelist', 'false', true];

        yield 'explicit blacklist' => [$path, 'analytics_file', 'report.json', 'blacklist', 'true', false];

        yield 'explicit blacklist replacement' => [$path, 'analytics_file', 'report.json', 'blacklist', 'false', false];

        yield 'wrong field' => [$path, 'file', 'report.json', 'whitelist', 'true', false];

        yield 'wrong action' => [$path, 'analytics_file', 'report.json', 'whitelist', 'true', false, 'remove'];

        yield 'non-admin view' => [self::SCRIPT.'?meeting_id=8', 'analytics_file', 'report.json', 'whitelist', 'true', false];

        yield 'wrong script' => ['/api/documents?admin=1', 'analytics_file', 'report.json', 'whitelist', 'true', false, 'import', false];

        yield 'same URL but different entry point' => [$path, 'analytics_file', 'report.json', 'whitelist', 'true', false, 'import', false];

        yield 'double extension' => [$path, 'analytics_file', 'report.php.json', 'whitelist', 'true', false];

        yield 'executable' => [$path, 'analytics_file', 'report.php', 'whitelist', 'true', false];

        yield 'existing support bot exception' => ['/api/support-bot/admin/trees/import', 'file', 'report.json', 'whitelist', 'true', true, 'import', false];
    }
}
