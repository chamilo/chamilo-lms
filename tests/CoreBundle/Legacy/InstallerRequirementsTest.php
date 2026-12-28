<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The requirements step of the web installer (public/main/install/install.lib.php).
 */
final class InstallerRequirementsTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());

        require_once api_get_path(SYS_CODE_PATH).'install/install.lib.php';
    }

    public function testTheFeaturesOfGdAreListed(): void
    {
        // Set by the page of the installer
        $GLOBALS['originalMemoryLimit'] = (string) \ini_get('memory_limit');

        $severities = [];
        foreach (display_requirements('new', false)['extensions'] as $extension) {
            $severities[$extension['title']] = $extension['status']['severity'];
        }

        $features = [
            'GD: JPEG support' => 'imagecreatefromjpeg',
            'GD: WebP support' => 'imagecreatefromwebp',
            'GD: FreeType support' => 'imagettftext',
        ];
        foreach ($features as $title => $function) {
            $this->assertSame(\function_exists($function) ? 'success' : 'warning', $severities[$title] ?? null, $title);
        }
    }

    public function testGraphvizIsAnOptionalRequirement(): void
    {
        $GLOBALS['originalMemoryLimit'] = (string) \ini_get('memory_limit');

        $statuses = array_column(display_requirements('new', false)['extensions'], 'status', 'title');

        $found = null !== (new ExecutableFinder())->find('dot', null, ['/usr/bin', '/usr/local/bin']);
        $this->assertSame($found ? 'success' : 'warning', $statuses['Graphviz for sequence diagrams']['severity'] ?? null);
    }

    public function testAMissingFeatureOfGdIsAWarning(): void
    {
        $this->assertSame('success', checkGdFeature('strlen')['severity']);
        $this->assertSame('warning', checkGdFeature('no_such_gd_function')['severity']);
    }
}
