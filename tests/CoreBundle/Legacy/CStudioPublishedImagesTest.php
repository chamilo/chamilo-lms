<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use League\Flysystem\FilesystemOperator;

/**
 * Publishing a CStudio page copies its uploaded files next to it. They were searched in the plugin
 * code folder instead of the plugins file system where the editor stores them, so they returned 404.
 *
 * Refs #9987.
 */
final class CStudioPublishedImagesTest extends AbstractApiTest
{
    private const PROJECT = 'teachcs-test-9987';
    private const CACHE = 'CStudio/editor/img_cache/'.self::PROJECT;
    private const SECRET = 'CStudio/editor/secret-9987.txt';
    private const PAGE = '/scorm/'.self::PROJECT.'.zip/'.self::PROJECT;

    private FilesystemOperator $plugins;
    private FilesystemOperator $assets;

    protected function setUp(): void
    {
        parent::setUp();
        Container::setLegacyServices(self::getContainer());

        require_once api_get_path(SYS_PLUGIN_PATH).'CStudio/0_dal/dal.vdatabase.php';

        require_once api_get_path(SYS_PLUGIN_PATH).'CStudio/ajax/inc/teachdoc-render-prepare.php';

        $this->plugins = Container::getPluginsFileSystem();
        $this->assets = Container::getAssetRepository()->getFileSystem();
        $_SESSION['all-files-studio'] = '';
    }

    protected function tearDown(): void
    {
        $this->plugins->deleteDirectory(self::CACHE);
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
            pagePrepareFileProcess(1, self::PAGE, $html, '');
        } finally {
            ob_end_clean();
        }
    }
}
