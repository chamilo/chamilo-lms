<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Mpdf;

use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdfAssetFetcher;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdfLocalContentLoader;
use Mpdf\Container\SimpleContainer;
use Mpdf\Http\ClientInterface;
use Mpdf\Mpdf;
use Mpdf\PsrHttpMessageShim\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * The author of a document chooses its images, so an image must never show a private file of the server, and every
 * address must go through the HTTP client that refuses internal hosts.
 */
final class SafeMpdfAssetFetcherTest extends TestCase
{
    private const string PROJECT = __DIR__.'/../../../..';

    /**
     * @var list<string>
     */
    private array $requests = [];
    private array $savedServer;

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        $_SERVER['HTTP_HOST'] = 'portal.example.org:8080';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        unset($_SERVER['HTTPS']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
    }

    public function testImagesOfThePortalAreReadFromDiskHoweverTheyAreWritten(): void
    {
        $expected = file_get_contents(self::PROJECT.'/public/img/accept.png');

        foreach ([
            '/img/accept.png',
            '/img/accept.png?v=2',
            'http://portal.example.org:8080/img/accept.png',
            realpath(self::PROJECT.'/public/img/accept.png'),
        ] as $source) {
            self::assertSame($expected, $this->fetch($source), $source);
        }
        self::assertSame([], $this->requests);
    }

    public function testEveryOtherAddressGoesThroughTheHttpClient(): void
    {
        // Mpdf opened the first ones with fopen(), without any filter.
        foreach ([
            '//10.0.0.5:8080/action.png' => 'http://10.0.0.5:8080/action.png',
            '/r/document/files/1/view' => 'http://portal.example.org:8080/r/document/files/1/view',
            '/main/inc/global.inc.php' => 'http://portal.example.org:8080/main/inc/global.inc.php',
            'https://images.example.com/a.png' => 'https://images.example.com/a.png',
        ] as $source => $address) {
            $this->requests = [];
            self::assertSame('', $this->fetch($source));
            self::assertSame([$address], $this->requests);
        }
    }

    public function testPrivateFilesOfTheServerAreRefused(): void
    {
        $image = file_get_contents(self::PROJECT.'/public/img/accept.png');
        $private = [
            sys_get_temp_dir().'/mpdf_private_'.uniqid().'.png',
            self::PROJECT.'/var/upload/mpdf_private_'.uniqid().'.png',
        ];

        try {
            foreach ($private as $file) {
                self::assertNotFalse(file_put_contents($file, $image));
                $real = (string) realpath($file);
                foreach ([$real, self::PROJECT.'/public/img/../../var/upload/'.basename($file), 'file://'.$real] as $source) {
                    self::assertSame('', $this->fetch($source), $source);
                }
            }
            self::assertSame('', $this->fetch((string) realpath(self::PROJECT.'/public/index.php')));
        } finally {
            array_map('unlink', array_filter($private, is_file(...)));
        }
    }

    public function testTheDrawingsThatMpdfWritesItselfAreShown(): void
    {
        $image = base64_encode((string) file_get_contents(self::PROJECT.'/public/img/accept.png'));
        $html = '<style>p { background-image: url("data:image/png;base64,'.$image.'"); }</style>'
            .'<p>Text</p><svg width="20" height="20"><rect width="20" height="20" fill="red"/></svg><meter value="3" max="5">3</meter>';
        $config = ['mode' => 'c', 'tempDir' => sys_get_temp_dir().'/mpdf-test-'.uniqid()];
        $expected = new Mpdf($config);
        $expected->WriteHTML($html);
        $actual = new SafeMpdf($config);
        $actual->WriteHTML($html);

        self::assertNotSame([], $expected->formobjects);
        self::assertCount(\count($expected->formobjects), $actual->formobjects);
        self::assertSame($expected->pages, $actual->pages);
    }

    public function testAMissingImageStillShowsTheIconOfMpdf(): void
    {
        $pdf = $this->createPdf();

        self::assertNotSame('', $this->fetch($pdf->noImageFile));
        $pdf->WriteHTML('<p><img src="/img/no_such_image.png"></p>');
        self::assertArrayHasKey($pdf->noImageFile, $pdf->images);
    }

    private function fetch(string $source): string
    {
        $pdf = $this->createPdf();

        return (new SafeMpdfAssetFetcher($pdf, new SafeMpdfLocalContentLoader(), $this->httpClient()))
            ->fetchDataFromPath($source, $source)
        ;
    }

    private function createPdf(): SafeMpdf
    {
        return new SafeMpdf(
            ['mode' => 'c', 'tempDir' => sys_get_temp_dir().'/mpdf-test'],
            new SimpleContainer(['httpClient' => $this->httpClient()])
        );
    }

    /**
     * Notes each address and answers without content.
     */
    private function httpClient(): ClientInterface
    {
        return new class($this->requests) implements ClientInterface {
            public function __construct(
                private array &$requests
            ) {}

            public function sendRequest(RequestInterface $request): Response
            {
                $this->requests[] = (string) $request->getUri();

                return new Response();
            }
        };
    }
}
