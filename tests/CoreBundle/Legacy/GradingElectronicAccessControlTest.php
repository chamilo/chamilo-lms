<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use GradingElectronicPlugin;

/**
 * GradingElectronicPlugin::isAllowed() used to end with
 * "return api_is_teacher() || api_is_course_tutor();" after the properly-scoped check had already
 * failed - api_is_teacher() is a GLOBAL account-status check (is this user A teacher anywhere on the
 * platform), not a right scoped to the CURRENT course. A teacher of course 2 could open course 1's
 * gradebook (or reach it through the legacy generate.php/download.php entry points, or the
 * plugin-region embed) and export/preview course 1's results, write its external-id extra field and
 * generate certificates, none of which they are entitled to do there.
 *
 * isAllowed()'s course-scoped branch (api_is_allowed_to_edit(null, true)) resolves "the current
 * course" through the full legacy cidReq bootstrap (global.inc.php), which a kernel test cannot drive
 * without dispatching a real HTTP request: neither the legacy _real_cid session key (used by
 * GradebookUtils, a different code path) nor the Symfony request_stack's "cid" make
 * api_is_allowed_to_edit() see a current course here, confirmed empirically. So the admin bypass
 * (reachable and testable: it returns before any course resolution) is exercised end to end below,
 * and the removed global-status fallback is additionally pinned at source level, the same technique
 * GradebookAccessControlTest::testPagesGuardTheIdsOfTheRequest() uses for guards that are
 * impractical to drive through the real legacy request bootstrap.
 *
 * Fixture tag: ge_.
 */
final class GradingElectronicAccessControlTest extends PluginCharacterizationTestCase
{
    use ChamiloTestTrait;

    private const PLUGIN_FILE = __DIR__.'/../../../public/plugin/GradingElectronic/src/GradingElectronicPlugin.php';
    private const LEGACY_ENTRY_POINTS = [
        __DIR__.'/../../../public/plugin/GradingElectronic/generate.php',
        __DIR__.'/../../../public/plugin/GradingElectronic/download.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        require_once api_get_path(SYS_PLUGIN_PATH).'GradingElectronic/src/GradingElectronicPlugin.php';
        $this->enablePlugin();
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_real_cid');
        parent::tearDown();
    }

    private function enablePlugin(): void
    {
        $this->conn->executeStatement(
            "INSERT INTO plugin (title, installed, installed_version, source) VALUES ('GradingElectronic', 1, '0.8', 'third_party')"
        );
        $this->conn->executeStatement(
            'INSERT INTO access_url_rel_plugin (plugin_id, url_id, active, configuration) VALUES (?, 1, 1, NULL)',
            [(int) $this->conn->lastInsertId()]
        );
    }

    public function testIsAllowedNoLongerFallsBackToGlobalTeacherOrTutorStatus(): void
    {
        $source = (string) file_get_contents(self::PLUGIN_FILE);
        $isAllowed = substr($source, (int) strpos($source, 'function isAllowed'));
        $isAllowed = substr($isAllowed, 0, (int) strpos($isAllowed, "\n    }"));

        $this->assertStringNotContainsString(
            'api_is_teacher() || api_is_course_tutor()',
            $isAllowed,
            'the removed fallback: a global account status, not a right scoped to the current course'
        );
        $this->assertStringContainsString('api_is_allowed_to_edit', $isAllowed, 'the properly course-scoped check must remain');
    }

    public function testLegacyGenerateAndDownloadEntryPointsAreRemoved(): void
    {
        // Fully superseded by GradingElectronicController (/plugin/grading-electronic/generate), which
        // covers preview, generate and download in one properly-scoped, CSRF-protected POST endpoint.
        // Nothing in the codebase links to these two files any more (IndexBlocksController, templates,
        // Vue components): they were reachable only by guessing the URL.
        foreach (self::LEGACY_ENTRY_POINTS as $path) {
            $this->assertFileDoesNotExist($path);
        }
    }

    public function testAPlatformAdminIsAllowedRegardlessOfCourse(): void
    {
        ChamiloSession::write('_real_cid', 1);
        $this->loginAs((int) $this->getAdmin()->getId());

        $this->assertTrue(GradingElectronicPlugin::create()->isAllowed());
    }
}
