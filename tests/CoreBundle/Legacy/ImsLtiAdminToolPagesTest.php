<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\PluginBundle\Form\FrmEdit;
use Chamilo\PluginBundle\ImsLti\Form\FrmAdd;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The platform LTI admin page adds and edits external tools through create.php and edit.php.
 */
final class ImsLtiAdminToolPagesTest extends TestCase
{
    private const string PLUGIN_DIR = __DIR__.'/../../../public/plugin/ImsLti/';

    public function testEveryPageLinkedFromTheAdminTemplateExists(): void
    {
        $template = (string) file_get_contents(self::PLUGIN_DIR.'view/admin.tpl');
        preg_match_all('/\{\{ pluginBaseUrl \}\}([\w-]+\.php)/', $template, $matches);

        self::assertContains('create.php', $matches[1]);
        self::assertContains('edit.php', $matches[1]);

        foreach (array_unique($matches[1]) as $page) {
            self::assertFileExists(self::PLUGIN_DIR.$page);
        }
    }

    public function testTheFormClassesOfThePagesExist(): void
    {
        self::assertTrue(class_exists(FrmAdd::class));
        self::assertTrue(class_exists(FrmEdit::class));
    }

    #[DataProvider('providePages')]
    public function testThePageChecksAccessTokenAndUrls(string $page, string $enabledGate): void
    {
        $source = (string) file_get_contents(self::PLUGIN_DIR.$page);

        self::assertStringContainsString('api_protect_admin_script();', $source);
        self::assertStringContainsString($enabledGate, $source);
        self::assertStringContainsString('$form->protect();', $source);
        self::assertStringContainsString("['jwks_url', 'launch_url', 'login_url', 'redirect_url']", $source);
        self::assertStringContainsString('ImsLtiPlugin::isHttpUrl(', $source);
    }

    public static function providePages(): iterable
    {
        yield 'add' => ['create.php', '!$plugin->isEnabled()'];

        yield 'edit' => ['edit.php', '!$isPluginEnabled'];
    }
}
