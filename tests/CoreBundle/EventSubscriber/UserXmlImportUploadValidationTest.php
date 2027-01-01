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

final class UserXmlImportUploadValidationTest extends TestCase
{
    #[DataProvider('uploadCases')]
    public function testScopedXmlAdmission(string $path, string $route, bool $expected, string $filename = 'users.xml', string $field = 'import_file', string $format = 'xml', string $listType = 'whitelist', string $skip = 'true', string $whitelist = '', string $method = 'POST', bool $extra = false): void
    {
        $temporaryFile = tempnam(sys_get_temp_dir(), 'user_xml_test_');
        self::assertNotFalse($temporaryFile);
        file_put_contents($temporaryFile, '<Contacts><Contact><UserName>qa</UserName></Contact></Contacts>');

        try {
            $request = Request::create($path, $method, ['file_type' => $format]);
            $request->attributes->set('_route', $route);
            $upload = new UploadedFile($temporaryFile, $filename, 'application/xml', UPLOAD_ERR_OK, true);
            $request->files->set($field, $upload);
            if ($extra) {
                $request->files->set('other', new UploadedFile($temporaryFile, 'other.xml', 'application/xml', UPLOAD_ERR_OK, true));
            }
            $settings = $this->createStub(SettingsManager::class);
            $settings->method('getSetting')->willReturnCallback(static fn (string $key, mixed ...$unused): mixed => match ($key) {
                'document.upload_extensions_list_type' => $listType,
                'document.upload_extensions_skip' => $skip,
                'document.upload_extensions_whitelist' => $whitelist,
                'document.upload_extensions_blacklist' => 'xml',
                'document.upload_extensions_replace_by' => 'txt',
                'editor.enabled_support_svg' => 'false',
                default => '',
            });
            if (!$expected) {
                $this->expectException(BadRequestHttpException::class);
            }
            $subscriber = new UploadedFileValidationSubscriber(new UploadFilenamePolicy($settings));
            $subscriber->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
            self::assertSame($upload, $request->files->get($field));
        } finally {
            @unlink($temporaryFile);
        }
    }

    public static function uploadCases(): iterable
    {
        $path = '/admin/user-update-import-data';
        $route = 'admin_user_update_import_start';

        yield 'update XML' => [$path, $route, true];

        yield 'create XML' => ['/admin/user-import-data', 'admin_user_import_start', true];

        yield 'session coach XML' => ['/api/global-reporting/sessions/7/user-import', 'session_coach_user_import', true];

        yield 'session coach wrong route' => ['/api/global-reporting/sessions/7/user-import', $route, false];

        yield 'uppercase extension' => [$path, $route, true, 'users.XML'];

        yield 'whitelist replacement' => [$path, $route, true, 'users.xml', 'import_file', 'xml', 'whitelist', 'false'];

        yield 'already whitelisted' => [$path, $route, true, 'users.xml', 'import_file', 'xml', 'whitelist', 'true', 'xml'];

        yield 'explicit blacklist' => [$path, $route, false, 'users.xml', 'import_file', 'xml', 'blacklist'];

        yield 'explicit blacklist replacement' => [$path, $route, false, 'users.xml', 'import_file', 'xml', 'blacklist', 'false'];

        yield 'unrelated endpoint' => ['/api/documents', $route, false];

        yield 'unmatched route' => [$path, '', false];

        yield 'wrong route' => [$path, 'admin_user_update_import_data', false];

        yield 'wrong field' => [$path, $route, false, 'users.xml', 'file'];

        yield 'wrong format' => [$path, $route, false, 'users.xml', 'import_file', 'csv'];

        yield 'wrong method' => [$path, $route, false, 'users.xml', 'import_file', 'xml', 'whitelist', 'true', '', 'GET'];

        yield 'extra file' => [$path, $route, false, 'users.xml', 'import_file', 'xml', 'whitelist', 'true', '', 'POST', true];

        yield 'double extension' => [$path, $route, false, 'users.html.xml', 'import_file', 'xml', 'whitelist', 'true', 'xml'];

        yield 'executable double extension' => [$path, $route, false, 'users.php.xml'];

        yield 'CSV unaffected' => [$path, $route, true, 'users.csv', 'import_file', 'csv', 'whitelist', 'true', 'csv'];

        yield 'existing JSON import' => ['/api/support-bot/admin/trees/import', '', true, 'users.json', 'file', 'json'];
    }
}
