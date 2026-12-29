<?php

/* For license terms, see /license.txt */

use Chamilo\CoreBundle\Helpers\SafeHttpClientHelper;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Shared helper for the IMS/LTI cartridge auto-detect.
 *
 * Single home for the cartridge fetch+parse logic that used to be duplicated in
 * both the legacy plugin (ImsLtiPlugin::getLaunchUrlFromCartridge) and the
 * Symfony form (Chamilo\LtiBundle\Form\ExternalToolType). Keeping it here means
 * the SSRF control lives in one place.
 */
class ImsLtiCartridge
{
    /**
     * Fetch an LTI cartridge URL and return its blti:launch_url.
     *
     * SSRF protection: the request goes through Symfony's NoPrivateNetworkHttpClient,
     * which blocks any target resolving to a loopback/private/reserved range (incl.
     * the cloud metadata endpoint 169.254.169.254) and re-validates every redirect
     * hop. HttpClient only speaks http(s), so file://, gopher:// etc. are rejected
     * for free and TLS is verified by default.
     *
     * @param string $cartridgeUrl
     *
     * @return string|null the launch URL, or null when the cartridge is
     *                      unreachable/blocked or carries no launch URL
     */
    public static function resolveLaunchUrl($cartridgeUrl): ?string
    {
        if ('' === trim((string) $cartridgeUrl)) {
            return null;
        }

        try {
            $content = SafeHttpClientHelper::create()
                ->request('GET', (string) $cartridgeUrl, ['timeout' => 10])
                ->getContent();
        } catch (ExceptionInterface $e) {
            return null;
        }

        return self::extractLaunchUrlFromCartridgeXml($content);
    }

    /**
     * Parses blti:launch_url out of already-fetched cartridge XML, and rejects anything whose
     * scheme isn't http(s). Split out from resolveLaunchUrl() so it can be exercised without a
     * network fetch, and public for the same reason.
     *
     * The XML content is not otherwise trusted: without this check, a non-http(s) (or outright
     * javascript:) value here would silently bypass the Url() constraint on the tool's
     * launch_url field (ExternalToolType), which only validates the ORIGINAL value before this
     * resolution overwrites it.
     */
    public static function extractLaunchUrlFromCartridgeXml(string $content): ?string
    {
        if ('' === $content) {
            return null;
        }

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET);

        if (false === $xml) {
            return null;
        }

        $result = $xml->xpath('blti:launch_url');

        if (empty($result)) {
            return null;
        }

        $launchUrl = (string) $result[0];

        if (!ImsLtiPlugin::isHttpUrl($launchUrl)) {
            return null;
        }

        return $launchUrl;
    }
}