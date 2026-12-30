<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\ColorTheme;

use Chamilo\CoreBundle\Service\ColorTheme\ColorThemeArchive;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ZipArchive;

use const JSON_THROW_ON_ERROR;

final class ColorThemeArchiveTest extends TestCase
{
    private string $archive;

    protected function setUp(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'chamilo_theme_test_');
        self::assertIsString($path);
        $this->archive = $path;
    }

    protected function tearDown(): void
    {
        if (isset($this->archive) && is_file($this->archive)) {
            unlink($this->archive);
        }
    }

    public function testRoundTripPreservesColorVariablesAndDescription(): void
    {
        $vars = ['--color-primary-base' => '46 117 163', '--color-secondary-gradient' => '-1 86 130'];
        ColorThemeArchive::write($this->archive, 'My Theme', $vars);

        $result = ColorThemeArchive::read($this->archive);
        self::assertSame('My Theme', $result['name']);
        self::assertSame($vars, $result['variables']);
        self::assertSame([], $result['assets']);
        self::assertFalse($result['customCss']);
    }

    public function testCustomCssRoundTripKeepsSafeRulesAndDropsImports(): void
    {
        $css = "@import url('https://evil.example/a.css');\n.ok { color: red; }\n@keyframes spin { from { opacity: 0; } to { opacity: 1; } }\n";
        ColorThemeArchive::write($this->archive, 'My Theme', ['--color-primary-base' => '46 117 163'], [
            'custom.css' => $css,
        ]);

        $result = ColorThemeArchive::read($this->archive);

        self::assertTrue($result['customCss']);
        self::assertArrayHasKey('custom.css', $result['assets']);
        self::assertStringContainsString('.ok', $result['assets']['custom.css']);
        self::assertStringContainsString('@keyframes spin', $result['assets']['custom.css']);
        self::assertStringNotContainsString('@import', strtolower($result['assets']['custom.css']));
        self::assertStringNotContainsString('evil.example', $result['assets']['custom.css']);
    }

    public function testOversizedCustomCssIsRejected(): void
    {
        $this->writeRawPackage([
            'theme.json' => $this->manifest(),
            'custom.css' => str_repeat('a', 256 * 1024 + 1),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('256 KB');
        ColorThemeArchive::read($this->archive);
    }

    public function testInvalidCustomCssIsRejected(): void
    {
        $this->writeRawPackage([
            'theme.json' => $this->manifest(),
            'custom.css' => '{{{{',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not valid CSS');
        ColorThemeArchive::read($this->archive);
    }

    public function testUnsafeColorValuesCannotBecomeCss(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ColorThemeArchive::write($this->archive, 'Test', ['--color-primary-base' => 'red; } body { display:none']);
    }

    public function testOutOfRangeColorChannelIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ColorThemeArchive::validateVariables(['--color-primary-base' => '999 0 1']);
    }

    public function testArbitraryZipEntryIsRejectedBeforeExtraction(): void
    {
        $this->writeRawPackage([
            'theme.json' => $this->manifest(),
            '../outside.php' => '<?php echo 1;',
        ]);

        $this->expectException(InvalidArgumentException::class);
        ColorThemeArchive::read($this->archive);
    }

    public function testExternalScriptIsRejected(): void
    {
        $this->writeRawPackage([
            'theme.json' => $this->manifest(),
            'tiny-settings.js' => 'alert(1)',
        ]);

        $this->expectException(InvalidArgumentException::class);
        ColorThemeArchive::read($this->archive);
    }

    public function testIncompatibleVersionIsRejected(): void
    {
        $this->writeRawPackage([
            'theme.json' => json_encode([
                'formatVersion' => 1,
                'chamiloVersion' => '4.0',
                'name' => 'Test',
                'variables' => ['--color-primary-base' => '46 117 163'],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->expectException(InvalidArgumentException::class);
        ColorThemeArchive::read($this->archive);
    }

    public function testInvalidImageIsRejected(): void
    {
        $this->writeRawPackage([
            'theme.json' => $this->manifest(),
            'images/header-logo.png' => 'not a PNG',
        ]);

        $this->expectException(InvalidArgumentException::class);
        ColorThemeArchive::read($this->archive);
    }

    public function testMissingDescriptionIsRejected(): void
    {
        $this->writeRawPackage(['images/header-logo.png' => 'a']);

        $this->expectException(InvalidArgumentException::class);
        ColorThemeArchive::read($this->archive);
    }

    private function manifest(): string
    {
        return json_encode([
            'formatVersion' => 1,
            'chamiloVersion' => '3.1',
            'name' => 'Test',
            'variables' => ['--color-primary-base' => '46 117 163'],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $files
     */
    private function writeRawPackage(array $files): void
    {
        $zip = new ZipArchive();
        self::assertTrue(true === $zip->open($this->archive, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
    }
}
