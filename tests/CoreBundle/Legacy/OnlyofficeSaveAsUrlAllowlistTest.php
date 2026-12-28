<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\Tests\AbstractApiTest;
use OnlyofficeTools;

/**
 * plugins-j-z-03: ajax/saveas.php validated a save-as template URL with its own, weaker
 * isAllowedOnlyofficeSaveAsUrl(), which compared ONLY the hostname - http://<document-server-
 * host>:<any-other-port>/<any-path> passed. OnlyofficeDocumentManager::createFile() then fetched
 * it with a plain file_get_contents(), which follows redirects, and ran no antivirus check on the
 * fetched content - unlike callback.php's own download path, which already got all three right
 * (full origin allowlist, no redirects, antivirus-scanned).
 *
 * The fix drops the separate, weaker helper and reuses callback.php's own
 * OnlyofficeTools::isAllowedDownloadUrl()/fetchRemoteBinary() (now shared, not duplicated) from
 * both saveas.php and createFile(); createFile() also runs the same AntivirusGuard check on
 * fetched remote content that writeResolvedDocumentContent() already applies to a save.
 */
final class OnlyofficeSaveAsUrlAllowlistTest extends AbstractApiTest
{
    private const SAVEAS_FILE = __DIR__.'/../../../public/plugin/Onlyoffice/ajax/saveas.php';
    private const DOCUMENT_MANAGER_FILE = __DIR__.'/../../../public/plugin/Onlyoffice/lib/onlyofficeDocumentManager.php';

    public function testSameHostDifferentPortIsRejected(): void
    {
        $appSettings = $this->fakeAppSettings('http://docserver.example:80', '');

        $this->assertFalse(OnlyofficeTools::isAllowedDownloadUrl('http://docserver.example:8443/convert', $appSettings));
    }

    public function testSameHostDifferentSchemeIsRejected(): void
    {
        $appSettings = $this->fakeAppSettings('http://docserver.example', '');

        $this->assertFalse(OnlyofficeTools::isAllowedDownloadUrl('https://docserver.example/convert', $appSettings));
    }

    public function testExactConfiguredOriginIsAllowed(): void
    {
        $appSettings = $this->fakeAppSettings('http://docserver.example:8080', '');

        $this->assertTrue(OnlyofficeTools::isAllowedDownloadUrl('http://docserver.example:8080/convert', $appSettings));
    }

    public function testInternalUrlOriginIsAlsoAllowed(): void
    {
        $appSettings = $this->fakeAppSettings('https://docserver.example', 'http://docserver-internal.example:8080');

        $this->assertTrue(OnlyofficeTools::isAllowedDownloadUrl('http://docserver-internal.example:8080/convert', $appSettings));
    }

    public function testCompletelyUnrelatedHostIsRejected(): void
    {
        $appSettings = $this->fakeAppSettings('http://docserver.example', '');

        $this->assertFalse(OnlyofficeTools::isAllowedDownloadUrl('http://attacker.example/evil', $appSettings));
    }

    public function testSaveAsUsesTheSharedAllowlistHelperNotItsOwnWeakerOne(): void
    {
        $source = (string) file_get_contents(self::SAVEAS_FILE);

        $this->assertStringContainsString('OnlyofficeTools::isAllowedDownloadUrl($templateUrl, $appSettings)', $source);
        $this->assertStringNotContainsString('function isAllowedOnlyofficeSaveAsUrl', $source);
    }

    public function testCreateFileFetchesRemoteTemplatesThroughTheSharedSafeHelper(): void
    {
        $source = (string) file_get_contents(self::DOCUMENT_MANAGER_FILE);

        $this->assertStringContainsString('OnlyofficeTools::fetchRemoteBinary($templatePath, $appSettings)', $source);
    }

    public function testCreateFileScansFetchedRemoteContentWithTheAntivirusGuard(): void
    {
        $source = (string) file_get_contents(self::DOCUMENT_MANAGER_FILE);

        $this->assertStringContainsString('AntivirusGuard::class', $source);
        $this->assertStringContainsString('assertContent($content, $fileTitle, \'onlyoffice\')', $source);
    }

    private function fakeAppSettings(string $documentServerUrl, string $documentServerInternalUrl): object
    {
        return new class($documentServerUrl, $documentServerInternalUrl) {
            public function __construct(
                private readonly string $documentServerUrl,
                private readonly string $documentServerInternalUrl,
            ) {}

            public function getDocumentServerUrl(): string
            {
                return $this->documentServerUrl;
            }

            public function getDocumentServerInternalUrl(): string
            {
                return $this->documentServerInternalUrl;
            }
        };
    }
}
