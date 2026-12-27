<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Mpdf;

use Mpdf\AssetFetcher;
use Mpdf\Http\ClientInterface;
use Mpdf\Mpdf;
use Psr\Log\NullLogger;

/**
 * Loads the images and stylesheets of a PDF document.
 *
 * Mpdf's own class opens an address such as `//10.0.0.5/` or `/img/logo.png` with fopen(), which sends a request
 * without any filter. Here a file only comes from SafeMpdfLocalContentLoader, and an address only from the HTTP client.
 */
final class SafeMpdfAssetFetcher extends AssetFetcher
{
    public function __construct(
        private readonly Mpdf $pdf,
        private readonly SafeMpdfLocalContentLoader $files,
        ClientInterface $http,
    ) {
        parent::__construct($pdf, $files, $http, new NullLogger());
    }

    /**
     * @param string      $path
     * @param null|string $originalSrc
     */
    public function fetchDataFromPath($path, $originalSrc = null): string
    {
        $url = (string) $path;
        $this->pdf->GetFullPath($url);

        // The source as written comes first: an exporter gives the system path of a file there.
        foreach ([(string) $originalSrc, (string) $path] as $source) {
            $content = $this->files->load($source);
            if ('' !== $content) {
                return $content;
            }
        }

        if (1 !== preg_match('~^https?://~i', $url)) {
            return $this->files->load($url);
        }

        $content = $this->files->loadPublicUrl($url);

        return '' !== $content ? $content : (string) $this->fetchRemoteContent($url);
    }
}
