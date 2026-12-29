<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\PluginBundle\H5pImport\H5pImporter\H5pPackageTools;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * preloadedDependencies[].machineName in the uploaded h5p.json used to be concatenated into a
 * filesystem path (buildLibraryFolderName()/resolveExistingLibraryPath()) with no validation, and
 * checkPackageIntegrity() then renamed - or, if a same-named directory already existed in the
 * uploader's shared libraries folder, recursively removed - whatever that path resolved to. A
 * machineName of "../../victim/SomeLib" could escape the package's own extraction directory and
 * reach another course's library storage.
 */
final class H5pPackageToolsLibraryPathTraversalTest extends KernelTestCase
{
    private Filesystem $filesystem;
    private string $baseDir;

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
        $request->setLocale('en_US');
        Container::setRequest($request);

        $this->filesystem = new Filesystem();
        $this->baseDir = sys_get_temp_dir().'/h5p_traversal_test_'.bin2hex(random_bytes(8));
        $this->filesystem->mkdir($this->baseDir);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->baseDir);
        parent::tearDown();
    }

    private function h5pJson(string $machineName): object
    {
        return (object) [
            'preloadedDependencies' => [
                (object) [
                    'machineName' => $machineName,
                    'majorVersion' => 1,
                    'minorVersion' => 0,
                ],
            ],
        ];
    }

    public function testATraversingMachineNameIsRejectedAndTheVictimDirectoryIsUntouched(): void
    {
        // Another course's own shared library, outside the uploader's package entirely.
        $victimDir = $this->baseDir.'/victim_course/libraries/SomeLib-1.0';
        $this->filesystem->mkdir($victimDir);
        file_put_contents($victimDir.'/library.json', '{}');
        file_put_contents($victimDir.'/marker.txt', 'still here');

        // The uploader's own package: $courseStoragePath/h5p_imports/<pkg>, so sharedLibrariesDir
        // resolves to $courseStoragePath/libraries (dirname($packageDir, 2).'/libraries').
        $packageDir = $this->baseDir.'/attacker_course/h5p_imports/pkg';
        $this->filesystem->mkdir($packageDir);
        file_put_contents($packageDir.'/h5p.json', '{}');
        file_put_contents($packageDir.'/content.json', '{}');

        $h5pJson = $this->h5pJson('../../../victim_course/libraries/SomeLib');

        $this->assertFalse(
            H5pPackageTools::checkPackageIntegrity($h5pJson, $packageDir),
            'a machineName containing ".." must make the integrity check fail, not resolve a path outside the package'
        );

        $this->assertFileExists($victimDir.'/marker.txt', 'the traversal must not touch another course\'s library directory');
        $this->assertDirectoryDoesNotExist(
            $this->baseDir.'/attacker_course/libraries/SomeLib-1.0',
            'nothing must have been moved into the attacker\'s own shared libraries directory either'
        );
    }

    public function testASlashInMachineNameIsAlsoRejected(): void
    {
        $packageDir = $this->baseDir.'/attacker_course2/h5p_imports/pkg';
        $this->filesystem->mkdir($packageDir);
        file_put_contents($packageDir.'/h5p.json', '{}');
        file_put_contents($packageDir.'/content.json', '{}');

        $h5pJson = $this->h5pJson('Foo/Bar');

        $this->assertFalse(H5pPackageTools::checkPackageIntegrity($h5pJson, $packageDir));
    }

    public function testALegitimateMachineNameStillPasses(): void
    {
        $packageDir = $this->baseDir.'/legit_course/h5p_imports/pkg';
        $this->filesystem->mkdir($packageDir.'/H5P.MultiChoice-1.16');
        file_put_contents($packageDir.'/H5P.MultiChoice-1.16/library.json', '{}');
        file_put_contents($packageDir.'/h5p.json', '{}');
        file_put_contents($packageDir.'/content.json', '{}');

        $h5pJson = (object) [
            'preloadedDependencies' => [
                (object) ['machineName' => 'H5P.MultiChoice', 'majorVersion' => 1, 'minorVersion' => 16],
            ],
        ];

        $this->assertTrue(H5pPackageTools::checkPackageIntegrity($h5pJson, $packageDir));
        $this->assertDirectoryExists($this->baseDir.'/legit_course/libraries/H5P.MultiChoice-1.16');
    }
}
