<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\PluginBundle\MigrationMoodle\Loader\CourseModulesScormLoader;
use Chamilo\PluginBundle\MigrationMoodle\Transformer\Property\LoadedScormScoLookup;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use Exception;
use ReflectionProperty;
use Throwable;
use ZipArchive;

/**
 * The MigrationMoodle SCORM loader must store a Moodle SCORM exactly like an uploaded SCORM is stored
 * (ScormPackageImporter): an Asset of category scorm holding the extracted files, a SCORM learning path with
 * the items of the manifest, and the ZIP registered as a document of the learning path. No Moodle database
 * exists here: the loader receives what the task would extract, and the Moodle data dir is a temp dir.
 */
final class MigrationMoodleScormLoaderTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private Course $course;
    private string $moodleData;
    private string $packageName;
    private mixed $sessionBefore = null;

    /**
     * @var list<string>
     */
    private array $assetFolders = [];

    protected function setUp(): void
    {
        parent::setUp();
        // The loader may register a CLI session in Container: put it back as found.
        $this->sessionBefore = (new ReflectionProperty(Container::class, 'session'))->getValue();
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());

        $plugin = api_get_path(SYS_PLUGIN_PATH).'MigrationMoodle/src/';

        require_once $plugin.'Interfaces/LoaderInterface.php';

        require_once $plugin.'Traits/FileFinderTrait.php';

        require_once $plugin.'Loader/CourseModulesScormLoader.php';

        require_once $plugin.'Traits/MapTrait.php';

        require_once $plugin.'Interfaces/TransformPropertyInterface.php';

        require_once $plugin.'Transformer/Property/LoadedKeyLookup.php';

        require_once $plugin.'Transformer/Property/LoadedScormLookup.php';

        require_once $plugin.'Transformer/Property/LoadedScormScoLookup.php';

        $this->course = $this->createCourse('moodle-scorm');
        $this->moodleData = sys_get_temp_dir().'/moodle_scorm_test_'.uniqid();
        mkdir($this->moodleData, 0777, true);
        $this->packageName = 'moodle-test-'.uniqid().'.zip';
    }

    protected function tearDown(): void
    {
        $fs = self::getContainer()->get(AssetRepository::class)->getFileSystem();
        foreach ($this->assetFolders as $folder) {
            if ($fs->directoryExists($folder)) {
                $fs->deleteDirectory($folder);
            }
        }
        $this->removeDir($this->moodleData);
        (new ReflectionProperty(Container::class, 'session'))->setValue(null, $this->sessionBefore);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $entry) {
            is_dir($entry) ? $this->removeDir($entry) : unlink($entry);
        }
        @rmdir($dir);
    }

    private function manifest(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>
<manifest identifier="MANIFEST1" version="1.0"
  xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2"
  xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">
  <organizations default="ORG-1">
    <organization identifier="ORG-1">
      <title>Organization title</title>
      <item identifier="ITEM-1" identifierref="RES-1"><title>First</title></item>
      <item identifier="ITEM-2" identifierref="RES-2"><title>Second</title></item>
    </organization>
  </organizations>
  <resources>
    <resource identifier="RES-1" type="webcontent" adlcp:scormtype="sco" href="one.html"><file href="one.html"/></resource>
    <resource identifier="RES-2" type="webcontent" adlcp:scormtype="sco" href="two.html"><file href="two.html"/></resource>
  </resources>
</manifest>';
    }

    /**
     * Puts a ZIP in the fake Moodle data dir and returns its contenthash.
     */
    private function moodleFile(array $files): string
    {
        $hash = sha1(uniqid('', true));
        $dir = $this->moodleData.'/filedir/'.substr($hash, 0, 2).'/'.substr($hash, 2, 2);
        mkdir($dir, 0777, true);
        $zip = new ZipArchive();
        $zip->open($dir.'/'.$hash, ZipArchive::CREATE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $hash;
    }

    private function loader(): CourseModulesScormLoader
    {
        $dir = $this->moodleData;

        return new class($dir) extends CourseModulesScormLoader {
            public function __construct(
                private string $dir
            ) {}

            protected function findFilePath($contentHash)
            {
                $path = $this->dir.'/filedir/'.substr($contentHash, 0, 2).'/'.substr($contentHash, 2, 2).'/'.$contentHash;
                if (!file_exists($path)) {
                    throw new Exception("File $contentHash not found in {$this->dir}/filedir");
                }

                return $path;
            }
        };
    }

    private function data(string $contentHash, array $override = []): array
    {
        // In UTC, like the database: a date in another zone is converted when it is saved.
        $created = new DateTime('2020-01-02 03:04:05', new DateTimeZone('UTC'));

        return $override + [
            'c_id' => $this->course->getId(),
            'name' => 'Moodle SCORM name',
            'ref' => 'ORG-1',
            'path' => 'ignored',
            'use_max_score' => 100,
            'hide_toc_frame' => 1,
            'created_on' => $created,
            'modified_on' => new DateTime('2021-02-03 04:05:06', new DateTimeZone('UTC')),
            'publicated_on' => null,
            'contenthash' => $contentHash,
            'package_name' => $this->packageName,
        ];
    }

    private function conn()
    {
        return $this->getEntityManager()->getConnection();
    }

    public function testTheLoaderStoresTheScormLikeAnUploadedOne(): void
    {
        $hash = $this->moodleFile([
            'imsmanifest.xml' => $this->manifest(),
            'one.html' => '<html>one</html>',
            'sub/two.html' => '<html>two</html>',
            'two.html' => '<html>two</html>',
        ]);

        $lpId = $this->loader()->load($this->data($hash));

        $em = $this->getEntityManager();
        $lp = $em->find(CLp::class, $lpId);
        $this->assertSame(CLp::SCORM_TYPE, $lp->getLpType());
        // Moodle side metadata that the importer does not know.
        $this->assertSame('Moodle SCORM name', $lp->getTitle());
        $this->assertSame('ORG-1', $lp->getRef());
        $this->assertSame(1, $lp->getUseMaxScore());
        $this->assertTrue($lp->getHideTocFrame());
        $this->assertSame('local', $lp->getContentLocal());
        $this->assertSame('2020-01-02 03:04:05', $lp->getCreatedOn()->format('Y-m-d H:i:s'));
        $this->assertSame('2021-02-03 04:05:06', $lp->getModifiedOn()->format('Y-m-d H:i:s'));

        // The Asset of category scorm, with the files extracted into its storage folder.
        $asset = $lp->getAsset();
        $this->assertInstanceOf(Asset::class, $asset);
        $this->assertSame(Asset::SCORM, $asset->getCategory());
        $this->assertSame($this->packageName, $asset->getTitle());
        $assetRepo = self::getContainer()->get(AssetRepository::class);
        $folder = rtrim((string) $assetRepo->getFolder($asset), '/');
        $this->assetFolders[] = $folder;
        $fs = $assetRepo->getFileSystem();
        $this->assertStringStartsWith(
            str_replace('.zip', '', $this->packageName).'-1-',
            $lp->getPath(),
            'The path is the package root: name, organization index and asset id'
        );
        $this->assertTrue($fs->fileExists($folder.'/'.$lp->getPath().'/one.html'));
        $this->assertTrue($fs->fileExists($folder.'/'.$lp->getPath().'/sub/two.html'));
        $this->assertSame('<html>one</html>', $fs->read($folder.'/'.$lp->getPath().'/one.html'));

        // The items come from the manifest, the ref being the identifier the Moodle sco has.
        $items = $em->getRepository(CLpItem::class)->findBy(['lp' => $lp], ['displayOrder' => 'ASC']);
        $items = array_values(array_filter($items, static fn (CLpItem $i) => 'root' !== $i->getItemType()));
        $this->assertSame(['ITEM-1', 'ITEM-2'], array_map(static fn (CLpItem $i) => $i->getRef(), $items));
        $this->assertSame(['First', 'Second'], array_map(static fn (CLpItem $i) => $i->getTitle(), $items));
        $this->assertSame(['one.html', 'two.html'], array_map(static fn (CLpItem $i) => $i->getPath(), $items));
        $this->assertSame(['sco', 'sco'], array_map(static fn (CLpItem $i) => $i->getItemType(), $items));

        // The course link, without session.
        $this->assertSame(
            1,
            (int) $this->conn()->fetchOne(
                'SELECT COUNT(*) FROM resource_link WHERE resource_node_id = ? AND c_id = ? AND session_id IS NULL',
                [$lp->getResourceNode()->getId(), $this->course->getId()]
            )
        );
        $this->assertSame(1, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM c_lp_item WHERE lp_id = ? AND item_type = ?', [$lpId, 'root']));

        // The ZIP is registered as a document of the learning path.
        $this->assertSame(
            1,
            (int) $this->conn()->fetchOne(
                'SELECT COUNT(*) FROM resource_node rn INNER JOIN c_document d ON d.resource_node_id = rn.id WHERE rn.title = ?',
                [$this->packageName]
            )
        );
        // The admin is the creator when nobody is logged in, and the token is left as it was found.
        $this->assertSame(1, $lp->getResourceNode()->getCreator()->getId());
        $this->assertNull(self::getContainer()->get('security.token_storage')->getToken());
    }

    public function testAMissingPackageFileFailsWithAClearMessage(): void
    {
        $this->expectExceptionMessage('not found in');
        $this->loader()->load($this->data(sha1('nothing')));
    }

    public function testASCORMWithoutPackageFileFailsWithAClearMessage(): void
    {
        $this->expectExceptionMessage('has no package file in Moodle');
        $this->loader()->load($this->data('', ['contenthash' => null]));
    }

    public function testAnInvalidZipCreatesNothing(): void
    {
        $hash = $this->moodleFile(['readme.txt' => 'no manifest here']);
        $lps = (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM c_lp');
        $assets = (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM asset');

        try {
            $this->loader()->load($this->data($hash));
            $this->fail('A package without manifest must be rejected');
        } catch (Throwable $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        $this->assertSame($lps, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM c_lp'));
        $this->assertSame($assets, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM asset'));
        $this->assertNull(self::getContainer()->get('security.token_storage')->getToken());
    }

    public function testTheScoLookupFindsTheItemCreatedByTheImporterByIdentifier(): void
    {
        $hash = $this->moodleFile([
            'imsmanifest.xml' => $this->manifest(),
            'one.html' => '1',
            'two.html' => '2',
        ]);
        $lpId = $this->loader()->load($this->data($hash));
        $lp = $this->getEntityManager()->find(CLp::class, $lpId);
        $this->assetFolders[] = rtrim((string) self::getContainer()->get(AssetRepository::class)->getFolder($lp->getAsset()), '/');

        $lookup = new class($lpId) extends LoadedScormScoLookup {
            public function __construct(
                private int $lpId
            ) {}

            protected function findLpId($scormId)
            {
                return 77 === $scormId ? $this->lpId : 0;
            }
        };

        $second = $lookup->transform(['scorm' => 77, 'identifier' => 'ITEM-2']);
        $item = $this->getEntityManager()->find(CLpItem::class, $second);
        $this->assertSame('Second', $item->getTitle());
        $this->assertSame($lpId, $item->getLp()->getIid());

        try {
            $lookup->transform(['scorm' => 77, 'identifier' => 'NOPE']);
            $this->fail('An unknown identifier must not map to an item');
        } catch (Exception $exception) {
            $this->assertStringContainsString('not found in the learning path', $exception->getMessage());
        }

        $this->expectExceptionMessage('not found searching item');
        $lookup->transform(['scorm' => 5, 'identifier' => 'ITEM-1']);
    }
}
