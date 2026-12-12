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

final class UserTextAnonymizeUploadValidationTest extends TestCase
{
    #[DataProvider('uploadCases')]
    public function testScopedTextAdmission(string $path, string $route, bool $expected, string $filename = 'users.txt', string $field = 'import_file', string $format = 'txt', string $listType = 'whitelist', string $skip = 'true', string $whitelist = '', string $method = 'POST', bool $extra = false): void
    {
        $temporaryFile = tempnam(sys_get_temp_dir(), 'user_txt_test_');
        self::assertNotFalse($temporaryFile);
        file_put_contents($temporaryFile, "qa_user\n");

        try {
            $request = Request::create($path, $method, ['file_type' => $format]);
            $request->attributes->set('_route', $route);
            $upload = new UploadedFile($temporaryFile, $filename, 'text/plain', UPLOAD_ERR_OK, true);
            $request->files->set($field, $upload);
            if ($extra) {
                $request->files->set('other', new UploadedFile($temporaryFile, 'other.txt', 'text/plain', UPLOAD_ERR_OK, true));
            }
            $settings = $this->createStub(SettingsManager::class);
            $settings->method('getSetting')->willReturnCallback(static fn (string $key, mixed ...$unused): mixed => match ($key) {
                'document.upload_extensions_list_type' => $listType,
                'document.upload_extensions_skip' => $skip,
                'document.upload_extensions_whitelist' => $whitelist,
                'document.upload_extensions_blacklist' => 'txt',
                'document.upload_extensions_replace_by' => 'dangerous',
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
        $path = '/admin/user-anonymize-import-data';
        $route = 'admin_user_anonymize_import_preview';

        yield 'username list' => [$path, $route, true];

        yield 'uppercase extension' => [$path, $route, true, 'users.TXT'];

        yield 'whitelist replacement' => [$path, $route, true, 'users.txt', 'import_file', 'txt', 'whitelist', 'false'];

        yield 'already whitelisted' => [$path, $route, true, 'users.txt', 'import_file', 'txt', 'whitelist', 'true', 'txt'];

        yield 'explicit blacklist' => [$path, $route, false, 'users.txt', 'import_file', 'txt', 'blacklist'];

        yield 'explicit blacklist replacement' => [$path, $route, false, 'users.txt', 'import_file', 'txt', 'blacklist', 'false'];

        yield 'unrelated endpoint' => ['/api/documents', $route, false];

        yield 'wrong route' => [$path, 'admin_user_anonymize_import_data', false];

        yield 'wrong field' => [$path, $route, false, 'users.txt', 'file'];

        yield 'wrong extension' => [$path, $route, false, 'users.csv', 'import_file', 'txt', 'whitelist', 'true', 'csv'];

        yield 'wrong method' => [$path, $route, false, 'users.txt', 'import_file', 'txt', 'whitelist', 'true', '', 'GET'];

        yield 'extra file' => [$path, $route, false, 'users.txt', 'import_file', 'txt', 'whitelist', 'true', '', 'POST', true];

        yield 'double extension' => [$path, $route, false, 'users.php.txt', 'import_file', 'txt', 'whitelist', 'true', 'txt'];
    }
}
