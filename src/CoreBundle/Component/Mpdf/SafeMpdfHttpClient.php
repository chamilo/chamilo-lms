<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Mpdf;

use Chamilo\CoreBundle\Helpers\SafeHttpClientHelper;
use Mpdf\Container\SimpleContainer;
use Mpdf\Http\ClientInterface;
use Mpdf\PsrHttpMessageShim\Response;
use Mpdf\PsrHttpMessageShim\Stream;
use Psr\Http\Message\RequestInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * SSRF-safe HTTP client for mPDF (advisory 22.5).
 *
 * When rendering user-authored HTML to PDF, mPDF fetches remote `<img src>` /
 * `@import url()` server-side through its AssetFetcher; the bundled cURL/socket
 * clients have no private-IP filtering, so a student embedding
 * `<img src="http://169.254.169.254/...">` in a portfolio item and exporting to
 * PDF triggers a server-side request to an internal host. Passing
 * `new SafeMpdf($config, SafeMpdfHttpClient::container())` routes every remote asset
 * fetch through SafeHttpClientHelper, which refuses loopback/private/reserved
 * targets, validates each redirect hop and speaks only http(s). Public images
 * keep loading unchanged.
 */
final class SafeMpdfHttpClient implements ClientInterface
{
    /**
     * Container for SafeMpdf, which adds the confined loader of local files.
     */
    public static function container(): SimpleContainer
    {
        return new SimpleContainer(['httpClient' => new self()]);
    }

    public function sendRequest(RequestInterface $request): Response
    {
        $response = new Response();

        try {
            // The export waits for each image, so a server that does not answer must not hold it.
            $remote = SafeHttpClientHelper::create()->request('GET', (string) $request->getUri(), [
                'timeout' => 5,
                'max_duration' => 20,
            ]);
            $statusCode = $remote->getStatusCode();
            // false: read the body regardless of HTTP status (AssetFetcher checks 2xx itself).
            $content = $remote->getContent(false);
        } catch (ExceptionInterface $e) {
            // Blocked, unreachable or transport error: empty response so mPDF skips the asset.
            return $response;
        }

        return $response
            ->withStatus($statusCode)
            ->withBody(Stream::create($content))
        ;
    }
}
