<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Symfony\Component\HttpFoundation\Request;

use const JSON_HEX_AMP;
use const JSON_HEX_APOS;
use const JSON_HEX_QUOT;
use const JSON_HEX_TAG;
use const JSON_UNESCAPED_UNICODE;
use const WEB_PATH;

/**
 * legacy-lib-sqli-01: public/plugin/Onlyoffice/editor.php accepted a returnUrl containing
 * '<', '>' or '"' (FILTER_VALIDATE_URL does not reject them) and printed it inside an inline
 * <script> block with json_encode(..., JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), with no
 * JSON_HEX_TAG: a literal "</script>" in the value closed the block and ran attacker markup in
 * the victim's session.
 *
 * editor.php is a script that runs its side-effecting top level when included (course access
 * checks, document lookup), so the validator functions are extracted from its source, matching
 * the pattern SessionManagerAdminGridRequestTest uses for model.ajax.php.
 */
final class OnlyofficeEditorReturnUrlTest extends AbstractApiTest
{
    private static bool $loaded = false;

    protected function setUp(): void
    {
        parent::setUp();

        // api_get_path(WEB_PATH) builds an absolute URL from the current request's scheme/host;
        // without one it falls back to a bare "/", which would make isOnlyofficeSafeInternalUrl()
        // reject everything regardless of the fix under test.
        Container::setContainer(self::getContainer());
        Container::setRequest(Request::create('https://onlyoffice-test.example/'));

        if (!self::$loaded && !\function_exists('isOnlyofficeSafeInternalUrl')) {
            $source = (string) file_get_contents(
                __DIR__.'/../../../public/plugin/Onlyoffice/editor.php'
            );
            $start = strpos($source, "/**\n * Resolve a safe internal return URL for editor navigation.");
            $end = strpos($source, "/**\n * Resolve and validate a document path inside the current course directory.");
            $this->assertNotFalse($start);
            $this->assertNotFalse($end);
            // Trusted, local, non-user-controlled source (this repo's own plugin file), sliced to
            // just the pure function definitions between two fixed docblock markers -- same
            // extraction pattern SessionManagerAdminGridRequestTest uses for model.ajax.php.
            eval(substr($source, $start, $end - $start));
            self::$loaded = true;
        }
    }

    public function testScriptClosingPayloadInReturnUrlIsRejected(): void
    {
        $webPath = rtrim((string) api_get_path(WEB_PATH), '/');
        $this->assertNotSame('', $webPath, 'Precondition: the test must resolve a real absolute WEB_PATH.');
        $payload = $webPath.'/x</script><script>alert(document.domain)</script>';

        $resolved = resolveOnlyofficeEditorReturnUrl($payload);

        $this->assertSame('', $resolved, 'A returnUrl carrying a script-closing payload must be rejected.');
    }

    public function testQuoteAndAngleBracketCharactersAreRejectedByTheValidator(): void
    {
        $webPath = rtrim((string) api_get_path(WEB_PATH), '/');
        $this->assertNotSame('', $webPath, 'Precondition: the test must resolve a real absolute WEB_PATH.');

        $this->assertFalse(isOnlyofficeSafeInternalUrl($webPath.'/<script>'));
        $this->assertFalse(isOnlyofficeSafeInternalUrl($webPath.'/"onmouseover=alert(1)'));
        $this->assertFalse(isOnlyofficeSafeInternalUrl($webPath."/'onmouseover=alert(1)"));
    }

    public function testLegitimateRelativeReturnUrlStillResolves(): void
    {
        $webPath = rtrim((string) api_get_path(WEB_PATH), '/');
        $this->assertNotSame('', $webPath, 'Precondition: the test must resolve a real absolute WEB_PATH.');

        $resolved = resolveOnlyofficeEditorReturnUrl('/course/home.php?cid=9');

        $this->assertSame($webPath.'/course/home.php?cid=9', $resolved);
    }

    public function testJsonHexFlagsNeutralizeAScriptClosingTag(): void
    {
        $encoded = json_encode(
            '</script><script>alert(1)</script>',
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
        );

        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('</script>', $encoded);
    }
}
