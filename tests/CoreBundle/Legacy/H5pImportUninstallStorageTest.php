<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use H5pImportPlugin;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem as SfFilesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Uninstalling H5pImport must remove the H5P content where Chamilo 2 stores it (the "H5pImport" prefix of the
 * plugins filesystem and the extraction workspace of the cache), and nothing else: other plugins' files stay.
 * It used to read course_sys_path, which no longer exists, so it removed nothing and left every package behind.
 */
final class H5pImportUninstallStorageTest extends KernelTestCase
{
    private string $root;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new HttpSession(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/plugin/H5pImport/start.php');
        $request->setSession($session);
        Container::setRequest($request);

        require_once api_get_path(SYS_PLUGIN_PATH).'H5pImport/H5pImportPlugin.php';

        $this->root = sys_get_temp_dir().'/h5p_uninstall_'.bin2hex(random_bytes(4));
        mkdir($this->root.'/plugins', 0777, true);
        mkdir($this->root.'/cache/course_1', 0777, true);
        file_put_contents($this->root.'/cache/course_1/leftover.txt', 'x');
    }

    protected function tearDown(): void
    {
        (new SfFilesystem())->remove($this->root);
        parent::tearDown();
    }

    public function testUninstallRemovesTheH5pContentAndKeepsTheRest(): void
    {
        $fs = new Filesystem(new LocalFilesystemAdapter($this->root.'/plugins'));
        $fs->write('H5pImport/course_1/content/pkg/content.json', '{}');
        $fs->write('H5pImport/course_2/libraries/H5P.X-1.0/x.js', 'x');
        $fs->write('OtherPlugin/course_1/keep.txt', 'keep');
        $fs->write('course_1/h5p-named-by-a-course.txt', 'keep');

        $this->remove($fs);

        self::assertFalse($fs->directoryExists('H5pImport'));
        self::assertFalse($fs->fileExists('H5pImport/course_1/content/pkg/content.json'));
        self::assertTrue($fs->fileExists('OtherPlugin/course_1/keep.txt'));
        self::assertTrue($fs->fileExists('course_1/h5p-named-by-a-course.txt'));
        self::assertFileDoesNotExist($this->root.'/cache/course_1/leftover.txt');
    }

    public function testUninstallWithNothingStoredIsHarmless(): void
    {
        $fs = new Filesystem(new LocalFilesystemAdapter($this->root.'/plugins'));
        $fs->write('OtherPlugin/keep.txt', 'keep');

        $this->remove($fs);

        self::assertTrue($fs->fileExists('OtherPlugin/keep.txt'));
    }

    private function remove(Filesystem $fs): void
    {
        $plugin = (new ReflectionClass(H5pImportPlugin::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($plugin, 'removeH5pDirectories');
        $method->invoke($plugin, $fs, $this->root.'/cache');
    }
}
