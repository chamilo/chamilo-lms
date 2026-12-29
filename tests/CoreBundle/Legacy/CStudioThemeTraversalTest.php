<?php

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * editor/index.php used to store $_GET['changc']/$_GET['changquizz'] verbatim (plus a forced
 * ".css" suffix) into plugin_oel_tools_teachdoc.colors/.quizztheme, with no character filtering.
 * teachdoc-render.php then concatenated that stored value into a file_get_contents() path, and
 * view-page.php echoed it into a <link href> without escaping. This pins the allowlist logic
 * index.php now applies (mirrored here against the real colors/ and quizztheme/ directories,
 * since the check itself is inline in a legacy page that pulls in the whole request bootstrap)
 * and the escaping/defense-in-depth added at the two read sites.
 */
final class CStudioThemeTraversalTest extends TestCase
{
    private string $colorsDir;
    private string $quizzthemeDir;

    protected function setUp(): void
    {
        $base = \dirname(__DIR__, 3).'/public/plugin/CStudio/editor/templates/';
        $this->colorsDir = $base.'colors/';
        $this->quizzthemeDir = $base.'quizztheme/';
    }

    /**
     * The exact allowlist check editor/index.php applies to $_GET['changc']/['changquizz']:
     * basename() first, then require the resulting ".css" file to actually exist.
     */
    private function isAllowedThemeFile(string $dir, string $rawValue): bool
    {
        return is_file($dir.basename($rawValue).'.css');
    }

    public function testAnExistingColorThemeIsAccepted(): void
    {
        $this->assertTrue($this->isAllowedThemeFile($this->colorsDir, 'eco-chami'));
    }

    public function testAnExistingQuizzThemeIsAccepted(): void
    {
        $this->assertTrue($this->isAllowedThemeFile($this->quizzthemeDir, 'white-quizz'));
    }

    public function testAPathTraversalPayloadIsRejected(): void
    {
        $this->assertFalse(
            $this->isAllowedThemeFile($this->colorsDir, '../../../../../../etc/passwd'),
            'basename() strips the traversal, and there is no file literally named "passwd.css" there'
        );
    }

    public function testANonExistentFileNameIsRejected(): void
    {
        $this->assertFalse($this->isAllowedThemeFile($this->colorsDir, 'does-not-exist'));
    }

    public function testIndexPhpAppliesTheAllowlistBeforeStoringEitherValue(): void
    {
        $source = (string) file_get_contents(
            \dirname(__DIR__, 3).'/public/plugin/CStudio/editor/index.php'
        );

        $this->assertStringContainsString(
            "is_file(api_get_path(SYS_PLUGIN_PATH).'CStudio/editor/templates/colors/'.\$candidate.'.css')",
            $source
        );
        $this->assertStringContainsString(
            "is_file(api_get_path(SYS_PLUGIN_PATH).'CStudio/editor/templates/quizztheme/'.\$candidate.'.css')",
            $source
        );
    }

    public function testViewPageEscapesTheStoredColorsValue(): void
    {
        $source = (string) file_get_contents(
            \dirname(__DIR__, 3).'/public/plugin/CStudio/editor/view-page.php'
        );

        $this->assertStringContainsString(
            "htmlspecialchars((string) \$colors_data, \\ENT_QUOTES, 'UTF-8')",
            $source
        );
    }

    public function testTeachdocRenderAppliesBasenameToTheStoredValues(): void
    {
        $source = (string) file_get_contents(
            \dirname(__DIR__, 3).'/public/plugin/CStudio/ajax/teachdoc-render.php'
        );

        $this->assertStringContainsString("basename((string) (\$row['colors'] ?? ''))", $source);
        $this->assertStringContainsString("basename((string) (\$row['quizztheme'] ?? ''))", $source);
    }
}
