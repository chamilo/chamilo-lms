<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use League\Flysystem\FilesystemOperator;
use VirtualDatabase;

/**
 * Publishing a CStudio page copies its uploaded files next to it. They were searched in the plugin
 * code folder instead of the plugins file system where the editor stores them, so they returned 404.
 *
 * Refs #9987.
 */
final class CStudioPublishedImagesTest extends PluginCharacterizationTestCase
{
    use ChamiloTestTrait;

    private const PROJECT = 'teachcs-test-9987';
    private const CACHE = 'CStudio/editor/img_cache/'.self::PROJECT;
    private const OTHER_PROJECT = 'teachcs-test-other';
    private const OTHER_CACHE = 'CStudio/editor/img_cache/'.self::OTHER_PROJECT;
    private const SECRET = 'CStudio/editor/secret-9987.txt';
    private const PAGE = '/scorm/'.self::PROJECT.'.zip/'.self::PROJECT;

    private FilesystemOperator $plugins;
    private FilesystemOperator $assets;
    private int $pageId;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        PluginTestDatabase::pdo()->exec(
            "CREATE TABLE IF NOT EXISTS plugin_oel_tools_teachdoc(
                id INT NOT NULL AUTO_INCREMENT, id_user INT, title LONGTEXT NOT NULL, id_parent INT, order_lst INT,
                type_node INT, type_base INT, colors VARCHAR(25) NOT NULL, quizztheme VARCHAR(25) NOT NULL, id_url INT,
                lp_id INT, behavior TINYINT NOT NULL DEFAULT '0', leveldoc TINYINT NOT NULL DEFAULT '0',
                local_folder VARCHAR(255) NOT NULL, date_create VARCHAR(12) NOT NULL, base_html LONGTEXT NOT NULL,
                base_css LONGTEXT NOT NULL, gpscomps LONGTEXT NOT NULL, gpsstyle LONGTEXT NOT NULL,
                recent_save TINYINT NOT NULL DEFAULT '0', options LONGTEXT NOT NULL, PRIMARY KEY (id))"
        );
    }

    public static function tearDownAfterClass(): void
    {
        PluginTestDatabase::pdo()->exec('DROP TABLE IF EXISTS plugin_oel_tools_teachdoc');
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        require_once api_get_path(SYS_PLUGIN_PATH).'CStudio/0_dal/dal.vdatabase.php';

        require_once api_get_path(SYS_PLUGIN_PATH).'CStudio/0_dal/dal.save.php';

        require_once api_get_path(SYS_PLUGIN_PATH).'CStudio/ajax/inc/teachdoc-render-prepare.php';

        $this->plugins = Container::getPluginsFileSystem();
        $this->assets = Container::getAssetRepository()->getFileSystem();
        $_SESSION['all-files-studio'] = '';
        $this->conn->executeStatement('DELETE FROM plugin_oel_tools_teachdoc');
        $this->pageId = $this->project(self::PROJECT, 0);
    }

    protected function tearDown(): void
    {
        $this->plugins->deleteDirectory(self::CACHE);
        $this->plugins->deleteDirectory(self::OTHER_CACHE);
        $this->plugins->delete(self::SECRET);
        $this->assets->deleteDirectory('/scorm/'.self::PROJECT.'.zip');
        unset($_SESSION['all-files-studio']);

        parent::tearDown();
    }

    public function testUploadedImagesAreCopiedNextToThePublishedPage(): void
    {
        $this->plugins->write(self::CACHE.'/photo.png', 'png-content');
        $this->plugins->write(self::CACHE.'/background.jpg', 'jpg-content');

        $this->publish('<img src="http://localhost/plugin/CStudio/img-cache.php?path='.self::PROJECT.'/photo.png">');
        $this->publish('.panel{background-image:url("img_cache/'.self::PROJECT.'/background.jpg")}');

        $folder = self::PAGE.'/img_cache/'.self::PROJECT;
        $this->assertTrue($this->assets->fileExists($folder.'/photo.png'));
        $this->assertSame('png-content', $this->assets->read($folder.'/photo.png'));
        $this->assertTrue($this->assets->fileExists($folder.'/background.jpg'));
    }

    public function testImagesOfAProjectOfSomeoneElseAreNotCopied(): void
    {
        $course = $this->createCourse('cstudio-published-other');
        $lp = (new CLp())
            ->setLpType(CLp::LP_TYPE)
            ->setTitle('CStudio other project')
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $this->project(self::OTHER_PROJECT, (int) $lp->getIid());
        $this->plugins->write(self::OTHER_CACHE.'/private.png', 'private-content');
        $copy = self::PAGE.'/img_cache/'.self::OTHER_PROJECT.'/private.png';

        $this->loginAs((int) $this->createUser('cstudio-published-outsider')->getId());
        $this->publish('<img src="img_cache/'.self::OTHER_PROJECT.'/private.png">');

        $this->assertFalse($this->assets->fileExists($copy));
        $this->assertFalse(oel_can_use_img_cache_file($this->pageId, self::OTHER_PROJECT.'/private.png'));

        // Whoever may edit both projects may reuse a file of one in the other.
        $this->loginAs((int) $this->getAdmin()->getId());
        $this->publish('<img src="img_cache/'.self::OTHER_PROJECT.'/private.png">');

        $this->assertTrue($this->assets->fileExists($copy));
    }

    public function testFilesOutsideTheImageFolderAreNotCopied(): void
    {
        $this->plugins->write(self::SECRET, 'secret');

        $this->publish('<img src="img_cache/../secret-9987.txt">');

        $this->assertFalse($this->assets->fileExists(self::PAGE.'/secret-9987.txt'));
    }

    /**
     * @psalm-suppress UndefinedFunction setUp() loads the legacy file that declares pagePrepareFileProcess()
     */
    private function publish(string $html): void
    {
        ob_start();

        try {
            pagePrepareFileProcess($this->pageId, self::PAGE, $html, '');
        } finally {
            ob_end_clean();
        }
    }

    private function project(string $folder, int $lpId): int
    {
        return (int) (new VirtualDatabase())->insertRow('plugin_oel_tools_teachdoc', [
            'title' => $folder, 'id_parent' => 0, 'order_lst' => 0, 'type_node' => 2, 'colors' => '',
            'quizztheme' => '', 'lp_id' => $lpId, 'behavior' => 0, 'leveldoc' => 0, 'local_folder' => $folder,
            'date_create' => '', 'base_html' => '', 'base_css' => '', 'gpscomps' => '', 'gpsstyle' => '',
            'options' => '',
        ]);
    }
}
