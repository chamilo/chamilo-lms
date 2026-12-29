<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\CommonFileHelper;
use Chamilo\Tests\ChamiloTestTrait;
use InvalidArgumentException;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The common files are public files of one access URL. They must never let in a type a browser
 * would run as a script, and they must show in the PDF exports, whose renderer cannot fetch them.
 */
class CommonFileHelperTest extends KernelTestCase
{
    use ChamiloTestTrait;

    /**
     * A 1x1 transparent PNG.
     */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /**
     * @var string[]
     */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function testAPictureIsStoredInTheFolderOfItsUrlAndKeepsAStableAddress(): void
    {
        self::bootKernel();
        $helper = self::getContainer()->get(CommonFileHelper::class);
        $url = $this->getAccessUrl();

        $file = $helper->create($this->upload('Logo RAS.png', base64_decode(self::PNG)), $url, null);
        $second = $helper->create($this->upload('Logo RAS.png', base64_decode(self::PNG)), $url, null);

        try {
            $this->assertSame('logo-ras.png', $file->getFileName());
            $this->assertSame('logo-ras-1.png', $second->getFileName(), 'A second file of the same name must not replace the first one.');
            $this->assertSame('/assets/common/'.$url->getId().'/logo-ras.png', $helper->getPublicPath($file));
            $this->assertTrue($this->assets()->fileExists('common/'.$url->getId().'/logo-ras.png'));
        } finally {
            $helper->delete($file);
            $helper->delete($second);
        }

        $this->assertFalse($this->assets()->fileExists('common/'.$url->getId().'/logo-ras.png'));
    }

    public function testAnSvgImageIsRefused(): void
    {
        self::bootKernel();
        $helper = self::getContainer()->get(CommonFileHelper::class);

        $this->expectException(InvalidArgumentException::class);
        $helper->create(
            $this->upload('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            $this->getAccessUrl(),
            null
        );
    }

    public function testAnHtmlPageNamedAsAPictureIsRefused(): void
    {
        self::bootKernel();
        $helper = self::getContainer()->get(CommonFileHelper::class);

        $this->expectException(InvalidArgumentException::class);
        $helper->create($this->upload('logo.png', '<html><script>alert(1)</script></html>'), $this->getAccessUrl(), null);
    }

    public function testAReplacementMustKeepTheTypeOfTheFile(): void
    {
        self::bootKernel();
        $helper = self::getContainer()->get(CommonFileHelper::class);
        $file = $helper->create($this->upload('logo.png', base64_decode(self::PNG)), $this->getAccessUrl(), null);

        try {
            $this->expectException(InvalidArgumentException::class);
            $helper->replace($file, $this->upload('logo.pdf', "%PDF-1.4\n%%EOF\n"));
        } finally {
            $helper->delete($file);
        }
    }

    public function testOnlyTheFilesOfTheCurrentUrlCanBeServed(): void
    {
        $this->assertTrue(CommonFileHelper::isServablePath('common/3/logo.png', 3));
        $this->assertFalse(CommonFileHelper::isServablePath('common/3/logo.png', 4), 'A file of another URL does not exist here.');
        $this->assertFalse(CommonFileHelper::isServablePath('common/3/logo.svg', 3));
        $this->assertFalse(CommonFileHelper::isServablePath('common/3/sub/logo.png', 3));
    }

    public function testThePicturesOfTheUrlAreEmbeddedInThePdfAndNoOtherAddress(): void
    {
        self::bootKernel();
        $assets = $this->assets();
        $assets->write('common/7/logo.png', base64_decode(self::PNG));

        try {
            $html = '<img src="/assets/common/7/logo.png">'
                .'<img src="https://campus.example.org/assets/common/7/logo.png">'
                .'<img src="https://elsewhere.example.org/assets/common/7/logo.png">'
                .'<img src="/assets/common/8/logo.png">';

            $result = self::getContainer()->get(CommonFileHelper::class)->inlineForPdf($html, 7, ['campus.example.org']);

            $this->assertSame(2, substr_count($result, 'src="data:image/png;base64,'.self::PNG.'"'));
            $this->assertStringContainsString('https://elsewhere.example.org/assets/common/7/logo.png', $result, 'Another site is not this storage.');
            $this->assertStringContainsString('/assets/common/8/logo.png', $result, 'Another URL keeps its own files.');
        } finally {
            $assets->delete('common/7/logo.png');
        }
    }

    public function testThePdfRendererReceivesTheEmbeddedPicture(): void
    {
        self::bootKernel();
        $url = $this->getAccessUrl();
        $helper = self::getContainer()->get(CommonFileHelper::class);
        $file = $helper->create($this->upload('pdf-logo.png', base64_decode(self::PNG)), $url, null);
        // SafeMpdf reads the current URL from the container, as during a request.
        Container::setContainer(self::getContainer());

        try {
            $mpdf = new SafeMpdf(['tempDir' => sys_get_temp_dir().'/mpdf-common-file-test']);
            $mpdf->WriteHTML('<p>Logo</p><img src="'.$helper->getPublicPath($file).'">');

            $mpdf->Output('', 'S');

            // mPDF puts its own "no image" picture in place of a picture it could not read.
            $loaded = array_keys($mpdf->images);
            $this->assertNotEmpty($loaded);
            $this->assertSame([], preg_grep('~no_image~', $loaded), 'The PDF must hold the picture, not the missing image one.');
        } finally {
            $helper->delete($file);
        }
    }

    private function assets(): FilesystemOperator
    {
        return self::getContainer()->get('oneup_flysystem.asset_filesystem');
    }

    private function upload(string $name, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'common-file-');
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }
}
