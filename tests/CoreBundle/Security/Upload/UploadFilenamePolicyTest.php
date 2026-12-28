<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\Upload;

use Chamilo\CoreBundle\Security\Upload\UploadFilenamePolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use PHPUnit\Framework\TestCase;

final class UploadFilenamePolicyTest extends TestCase
{
    public function testOfficeExerciseFormatsAreAllowedByTheBuiltInWhitelist(): void
    {
        $policy = new UploadFilenamePolicy($this->settingsManager([
            'document.upload_extensions_list_type' => 'whitelist',
            'document.upload_extensions_skip' => 'true',
            'document.upload_extensions_whitelist' => '',
            'document.upload_extensions_blacklist' => '',
            'document.upload_extensions_replace_by' => 'txt',
            'editor.enabled_support_svg' => 'false',
        ]));

        foreach (['answer.doc', 'answer.docx', 'answer.xls', 'answer.xlsx'] as $fileName) {
            self::assertTrue($policy->filter($fileName)['allowed'], $fileName.' should be allowed.');
        }

        self::assertFalse($policy->filter('answer.exe')['allowed']);
    }

    public function testExplicitBlacklistStillOverridesBuiltInOfficeSupport(): void
    {
        $policy = new UploadFilenamePolicy($this->settingsManager([
            'document.upload_extensions_list_type' => 'blacklist',
            'document.upload_extensions_skip' => 'true',
            'document.upload_extensions_whitelist' => '',
            'document.upload_extensions_blacklist' => 'docx;xlsx',
            'document.upload_extensions_replace_by' => 'txt',
            'editor.enabled_support_svg' => 'false',
        ]));

        self::assertFalse($policy->filter('answer.docx')['allowed']);
        self::assertFalse($policy->filter('answer.xlsx')['allowed']);
        self::assertTrue($policy->filter('answer.doc')['allowed']);
    }

    public function testTheCoursePackagesAreAllowedUnlessTheyAreForbidden(): void
    {
        $settings = [
            'document.upload_extensions_list_type' => 'whitelist',
            'document.upload_extensions_skip' => 'true',
            'document.upload_extensions_whitelist' => 'pdf',
            'document.upload_extensions_blacklist' => 'imscc',
            'document.upload_extensions_replace_by' => 'txt',
            'editor.enabled_support_svg' => 'false',
        ];
        $policy = new UploadFilenamePolicy($this->settingsManager($settings));

        foreach (['course.zip', 'course.mbz', 'course.imscc'] as $fileName) {
            self::assertSame(['allowed' => true, 'filename' => $fileName], $policy->filter($fileName));
        }
        self::assertFalse($policy->filter('course.imscc.exe')['allowed']);
        self::assertStringEndsWith('.phps', $policy->filter('course.php.imscc')['filename']);

        $policy = new UploadFilenamePolicy($this->settingsManager(['document.upload_extensions_list_type' => 'blacklist'] + $settings));
        self::assertFalse($policy->filter('course.imscc')['allowed']);
    }

    public function testSimplePaletteFilenameIsSafeUnderWhitelistWithoutCustomSetting(): void
    {
        $policy = new UploadFilenamePolicy($this->settingsManager([
            'document.upload_extensions_list_type' => 'whitelist',
            'document.upload_extensions_skip' => 'true',
            'document.upload_extensions_whitelist' => '',
            'document.upload_extensions_replace_by' => 'txt',
            'editor.enabled_support_svg' => 'false',
        ]));

        self::assertTrue($policy->filter('chamilo-chart-palette.color')['allowed']);
        self::assertTrue($policy->filter('CHAMILO_COLOR.COLOR')['allowed']);
        self::assertFalse($policy->filter('malicious.html.color')['allowed']);
        self::assertFalse($policy->filter('malicious.php.color')['allowed']);
        self::assertFalse($policy->filter('unsafe name.color')['allowed']);
        self::assertFalse($policy->filter('malicious.php')['allowed']);
    }

    public function testExplicitBlacklistRejectsPaletteFile(): void
    {
        $policy = new UploadFilenamePolicy($this->settingsManager([
            'document.upload_extensions_list_type' => 'blacklist',
            'document.upload_extensions_skip' => 'true',
            'document.upload_extensions_blacklist' => 'color',
            'editor.enabled_support_svg' => 'false',
        ]));

        self::assertFalse($policy->filter('chamilo-chart-palette.color')['allowed']);
        self::assertTrue($policy->filter('ordinary.png')['allowed']);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function settingsManager(array $values): SettingsManager
    {
        $settingsManager = $this->createStub(SettingsManager::class);
        $settingsManager
            ->method('getSetting')
            ->willReturnCallback(
                static fn (string $name, mixed ...$unused): mixed => $values[$name] ?? ''
            )
        ;

        return $settingsManager;
    }
}
