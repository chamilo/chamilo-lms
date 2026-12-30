<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\ColorTheme;

use Chamilo\CoreBundle\Service\ColorTheme\ColorThemeCssSanitizer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ColorThemeCssSanitizerTest extends TestCase
{
    public function testEscapedUrlIsNotWrittenBack(): void
    {
        $css = ColorThemeCssSanitizer::sanitize('body{background:\75 rl(javascript:alert(1))} .ok{color:red}');

        self::assertStringContainsString('.ok', $css);
        self::assertStringContainsString('red', $css);
        self::assertStringNotContainsString('javascript', strtolower($css));
        self::assertStringNotContainsString('\75', $css);
        self::assertStringNotContainsString('url(', strtolower($css));
    }

    public function testImportNamespaceAndRemoteFontAreRemoved(): void
    {
        $css = ColorThemeCssSanitizer::sanitize(<<<'CSS'
            @import url("https://evil.example/a.css");
            @namespace url("https://evil.example/ns");
            @font-face { font-family: Remote; src: url("https://evil.example/a.woff"); }
            @font-face { font-family: Local; src: local("Arial"); }
            .ok { color: red; }
            CSS);

        self::assertStringNotContainsString('@import', strtolower($css));
        self::assertStringNotContainsString('@namespace', strtolower($css));
        self::assertStringNotContainsString('evil.example', $css);
        self::assertStringNotContainsString('Remote', $css);
        self::assertStringContainsString('local("Arial")', $css);
        self::assertStringContainsString('.ok', $css);
    }

    public function testExpressionBehaviorAndBindingAreRemoved(): void
    {
        $css = ColorThemeCssSanitizer::sanitize(<<<'CSS'
            .expr { width: expression(alert(1)); color: red; }
            .behavior { behavior: url(xss.htc); color: green; }
            .binding { -moz-binding: url("https://evil.example/x.xml"); color: blue; }
            CSS);

        self::assertStringNotContainsString('expression', strtolower($css));
        self::assertStringNotContainsString('behavior:', strtolower($css));
        self::assertStringNotContainsString('-moz-binding', strtolower($css));
        self::assertStringNotContainsString('javascript', strtolower($css));
        self::assertStringContainsString('red', $css);
        self::assertStringContainsString('green', $css);
        self::assertStringContainsString('blue', $css);
    }

    public function testExternalAndTraversingUrlsAreRemoved(): void
    {
        $css = ColorThemeCssSanitizer::sanitize(<<<'CSS'
            .proto { background: url(//evil.example/a.png); color: red; }
            .abs { background: url(https://evil.example/a.png); color: red; }
            .script { background: url("javascript:alert(1)"); color: red; }
            .vb { background: url("vbscript:msgbox(1)"); color: red; }
            .up { background: url("../secret.png"); color: red; }
            .root { background: url("/etc/passwd"); color: red; }
            .ok { background: url("images/snow.png"); color: green; }
            .data { background: url("data:image/png;base64,AAAA"); }
            CSS);

        self::assertStringNotContainsString('evil.example', $css);
        self::assertStringNotContainsString('javascript', strtolower($css));
        self::assertStringNotContainsString('vbscript', strtolower($css));
        self::assertStringNotContainsString('secret.png', $css);
        self::assertStringNotContainsString('passwd', $css);
        self::assertStringContainsString('images/snow.png', $css);
        self::assertStringContainsString('data:image/png', $css);
        self::assertStringContainsString('green', $css);
    }

    public function testAttributeValueSelectorsAreRemoved(): void
    {
        $css = ColorThemeCssSanitizer::sanitize(<<<'CSS'
            input[value^="a"] { background: url("images/a.png"); }
            input[\76 alue^="b"] { color: red; }
            a[href*="secret"] { color: red; }
            [hidden] { display: none; }
            .ok { color: green; }
            CSS);

        self::assertStringNotContainsString('value', strtolower($css));
        self::assertStringNotContainsString('href', strtolower($css));
        self::assertStringNotContainsString('images/a.png', $css);
        self::assertStringContainsString('[hidden]', $css);
        self::assertStringContainsString('.ok', $css);
    }

    public function testHarmlessModernCssIsKept(): void
    {
        $css = ColorThemeCssSanitizer::sanitize(<<<'CSS'
            :root { --spot: 10 20 30; }
            .card::before { content: ""; }
            .card { animation: spin 1s linear; color: rgb(var(--spot)); }
            @keyframes spin { from { opacity: 0; } to { opacity: 1; } }
            @media (max-width: 900px) { .card { color: green; } }
            CSS);

        self::assertStringContainsString('--spot', $css);
        self::assertStringContainsString('::before', $css);
        self::assertStringContainsString('@keyframes spin', $css);
        self::assertStringContainsString('@media', $css);
        self::assertStringContainsString('rgb(var(--spot))', $css);
    }

    public function testSlashAlphaOnAVariableIsRestored(): void
    {
        $css = ColorThemeCssSanitizer::sanitize('.swatch { border-color: rgb(var(--xmas-gold) / 0.7); }');

        self::assertMatchesRegularExpression('/rgb\(var\(--xmas-gold\)\s*\/\s*\.?7\)/', $css);
    }

    public function testSvgScriptIsNotKept(): void
    {
        $svg = rawurlencode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><circle r="1"/></svg>');
        $css = ColorThemeCssSanitizer::sanitize('div{background:url("data:image/svg+xml,'.$svg.'")}');

        self::assertStringNotContainsString('<script', strtolower(rawurldecode($css)));
        self::assertStringNotContainsString('alert(1)', $css);
    }

    public function testInvalidCssIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not valid CSS');
        ColorThemeCssSanitizer::sanitize('{{{{');
    }

    public function testChristmasCustomCssKeepsItsDecorations(): void
    {
        $source = (string) file_get_contents(__DIR__.'/fixtures/xmas-custom.css');
        $css = ColorThemeCssSanitizer::sanitize($source);

        self::assertStringContainsString('@keyframes xmas-snow-a', $css);
        self::assertStringContainsString('@keyframes xmas-twinkle', $css);
        self::assertStringContainsString('data:image/svg+xml', $css);
        self::assertStringContainsString('.app-topbar', $css);
        self::assertStringContainsString('body.page-login', $css);
        self::assertStringContainsString('prefers-reduced-motion', $css);
        self::assertStringContainsString('--xmas-candy', $css);
        self::assertMatchesRegularExpression('/rgb\(var\(--xmas-gold\)\s*\/\s*\.?7\)/', $css);
        self::assertStringNotContainsString('@import', strtolower($css));
        self::assertStringNotContainsString('javascript:', strtolower($css));

        $again = ColorThemeCssSanitizer::sanitize($css);
        self::assertStringContainsString('@keyframes xmas-snow-a', $again);
        self::assertStringContainsString('data:image/svg+xml', $again);
        self::assertMatchesRegularExpression('/rgb\(var\(--xmas-gold\)\s*\/\s*\.?7\)/', $again);
    }
}
