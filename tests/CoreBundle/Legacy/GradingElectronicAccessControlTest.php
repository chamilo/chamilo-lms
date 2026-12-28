<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use GradingElectronicPlugin;

/**
 * A teacher of one course must not export another course's results: GradingElectronic only honours the right of the
 * current course. That branch needs the legacy request bootstrap, so it is pinned at source level.
 *
 * Fixture tag: ge_.
 */
final class GradingElectronicAccessControlTest extends PluginCharacterizationTestCase
{
    use ChamiloTestTrait;

    private const PLUGIN_FILE = __DIR__.'/../../../public/plugin/GradingElectronic/src/GradingElectronicPlugin.php';
    private const GENERATE_FILE = __DIR__.'/../../../public/plugin/GradingElectronic/generate.php';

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

    public function testTheLegacyGenerateScriptUsesTheCourseScopedCheck(): void
    {
        $source = (string) file_get_contents(self::GENERATE_FILE);

        $this->assertStringContainsString('$gradingElectronic->isAllowed()', $source);
        $this->assertStringNotContainsString('api_is_teacher()', $source);
    }

    public function testAPlatformAdminIsAllowedRegardlessOfCourse(): void
    {
        ChamiloSession::write('_real_cid', 1);
        $this->loginAs((int) $this->getAdmin()->getId());

        $this->assertTrue(GradingElectronicPlugin::create()->isAllowed());
    }
}
