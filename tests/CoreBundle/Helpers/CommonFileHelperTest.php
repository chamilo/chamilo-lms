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

use const PHP_URL_HOST;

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

        $file = $helper->create($this->upload('Test Logo Unit.png', base64_decode(self::PNG)), $url, null);
        $second = $helper->create($this->upload('Test Logo Unit.png', base64_decode(self::PNG)), $url, null);

        try {
            // The file is public: its address must not be guessable from the name of the uploaded file.
            $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}-test-logo-unit\.png$/', $file->getFileName());
            $this->assertNotSame($file->getFileName(), $second->getFileName(), 'A second file of the same name must not replace the first one.');
            $this->assertSame('/assets/common/'.$url->getId().'/'.$file->getFileName(), $helper->getPublicPath($file));
            $this->assertTrue($this->assets()->fileExists('common/'.$url->getId().'/'.$file->getFileName()));
            $this->assertTrue(CommonFileHelper::isServablePath('common/'.$url->getId().'/'.$file->getFileName()));
        } finally {
            $storedPath = 'common/'.$url->getId().'/'.$file->getFileName();
            $helper->delete($file);
            $helper->delete($second);
        }

        $this->assertFalse($this->assets()->fileExists($storedPath));
    }

    public function testAVeryLongNameStillFitsItsColumn(): void
    {
        self::bootKernel();
        $helper = self::getContainer()->get(CommonFileHelper::class);
        $file = $helper->create($this->upload(str_repeat('a', 250).'.png', base64_decode(self::PNG)), $this->getAccessUrl(), null);

        try {
            $this->assertLessThanOrEqual(190, \strlen($file->getFileName()));
        } finally {
            $helper->delete($file);
        }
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

    public function testTheFilesOfEveryUrlCanBeServedButNoOtherPath(): void
    {
        // A system template is used on every URL, with the common files of the URL it was written on.
        $this->assertTrue(CommonFileHelper::isServablePath('common/3/logo.png'));
        $this->assertTrue(CommonFileHelper::isServablePath('common/4/logo.png'));
        $this->assertFalse(CommonFileHelper::isServablePath('common/3/logo.svg'));
        $this->assertFalse(CommonFileHelper::isServablePath('common/3/sub/logo.png'));
        $this->assertFalse(CommonFileHelper::isServablePath('common/logo.png'));
    }

    public function testThePicturesOfEveryUrlAreEmbeddedInThePdfAndNoOtherAddress(): void
    {
        self::bootKernel();
        $assets = $this->assets();
        $assets->write('common/7/logo.png', base64_decode(self::PNG));
        $assets->write('common/8/logo.png', base64_decode(self::PNG));

        try {
            // The template was written on URL 8, the PDF is made on URL 7: its picture must still show.
            $html = '<img src="/assets/common/7/logo.png">'
                .'<img src="https://campus.example.org/assets/common/7/logo.png">'
                .'<img src="https://elsewhere.example.org/assets/common/7/logo.png">'
                .'<img src="/assets/common/8/logo.png">';

            $result = self::getContainer()->get(CommonFileHelper::class)->inlineForPdf($html, ['campus.example.org']);

            $this->assertSame(3, substr_count($result, 'src="data:image/png;base64,'.self::PNG.'"'));
            $this->assertStringNotContainsString('/assets/common/8/logo.png', $result, 'The file of another URL is embedded too.');
            $this->assertStringContainsString('https://elsewhere.example.org/assets/common/7/logo.png', $result, 'Another site is not this storage.');
        } finally {
            $assets->delete('common/7/logo.png');
            $assets->delete('common/8/logo.png');
        }
    }

    public function testThePlatformHostsAreTheHostsOfItsUrls(): void
    {
        self::bootKernel();

        $this->assertContains(
            (string) parse_url((string) $this->getAccessUrl()->getUrl(), PHP_URL_HOST),
            self::getContainer()->get(CommonFileHelper::class)->getPlatformHosts()
        );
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
