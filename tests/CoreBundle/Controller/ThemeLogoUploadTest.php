<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Helpers\ThemeHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Logos are written to the theme directory: only the active theme of the portal can be changed,
 * and an uploaded SVG is served to every visitor, so it keeps no script.
 */
final class ThemeLogoUploadTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testLogosOfAnotherThemeCannotBeChanged(): void
    {
        $this->allowSvgUploads();
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser(
            $this->createUser('logo_admin_other', '', '', 'ROLE_ADMIN'),
        ));

        $client->request('POST', '/themes/another-theme/logos', ['extra' => ['files' => ['email_svg' => $this->createSvgUpload()]]]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertFalse($this->getThemeFilesystem()->directoryExists('another-theme'));

        $client->request('DELETE', '/themes/chamilo/logos/header_png');
        $this->assertResponseStatusCodeSame(403);
        $this->assertTrue($this->getThemeFilesystem()->fileExists('chamilo/images/header-logo.png'));
    }

    public function testUploadedSvgLogoOfTheActiveThemeIsSanitized(): void
    {
        $this->allowSvgUploads();
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser(
            $this->createUser('logo_admin_active', '', '', 'ROLE_ADMIN'),
        ));
        $theme = self::getContainer()->get(ThemeHelper::class)->getVisualTheme();
        $path = $theme.'/images/email-logo.svg';
        $fs = $this->getThemeFilesystem();
        $previous = $fs->fileExists($path) ? $fs->read($path) : null;

        try {
            $client->request('POST', '/themes/'.$theme.'/logos', ['extra' => ['files' => ['email_svg' => $this->createSvgUpload()]]]);
            $this->assertResponseStatusCodeSame(201);

            $stored = $this->getThemeFilesystem()->read($path);
            $this->assertStringContainsString('<rect', $stored);
            $this->assertStringNotContainsString('onload', $stored);
            $this->assertStringNotContainsString('script', $stored);
        } finally {
            $fs = $this->getThemeFilesystem();
            if (null !== $previous) {
                $fs->write($path, $previous);
            } elseif ($fs->fileExists($path)) {
                $fs->delete($path);
            }
        }
    }

    private function allowSvgUploads(): void
    {
        // Without it, the upload policy refuses any SVG before the controller runs
        self::getContainer()->get(SettingsManager::class)->updateSetting('editor.enabled_support_svg', 'true');
    }

    private function createSvgUpload(): UploadedFile
    {
        $file = tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($file, '<svg xmlns="http://www.w3.org/2000/svg" onload = "alert(1)"><script >alert(2)</script ><rect width="1" height="1"/></svg>');

        return new UploadedFile($file, 'logo.svg', 'image/svg+xml', null, true);
    }

    private function getThemeFilesystem(): FilesystemOperator
    {
        return self::getContainer()->get('oneup_flysystem.themes_filesystem');
    }
}
