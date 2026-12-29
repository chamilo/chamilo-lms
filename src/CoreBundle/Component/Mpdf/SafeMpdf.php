<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Component\Mpdf;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CommonFileHelper;
use Mpdf\Config\ConfigVariables;
use Mpdf\Container\SimpleContainer;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Throwable;

use const PHP_URL_HOST;

/**
 * Hardened Mpdf wrapper. Mpdf keeps its inline objects as serialized text behind an
 * internal marker, so text of the document must never be read as one of them.
 */
class SafeMpdf extends Mpdf
{
    /**
     * The marker as text, before Mpdf converts the text for a core font.
     */
    private const string MARKER_TEXT = "\u{BB}\u{A4}\u{AC}";

    /**
     * Remote images always go through the HTTP client that refuses internal addresses, and local ones through the
     * loader that refuses the private files of the server.
     *
     * @param null|SimpleContainer $container
     */
    public function __construct(array $config = [], $container = null)
    {
        $container ??= SafeMpdfHttpClient::container();
        $httpClient = $container->get('httpClient');
        $config['tempDir'] ??= (new ConfigVariables())->getDefaults()['tempDir'];
        $files = new SafeMpdfLocalContentLoader($config['tempDir']);

        parent::__construct($config, new SimpleContainer([
            'httpClient' => $httpClient,
            'localContentLoader' => $files,
            'assetFetcher' => new SafeMpdfAssetFetcher($this, $files, $httpClient),
        ]));
    }

    /**
     * The common files of the current URL are public but served by this same platform, which the
     * HTTP client refuses to call: they are read from the storage and embedded instead.
     *
     * @param string $html
     * @param int    $mode
     * @param bool   $init
     * @param bool   $close
     */
    public function WriteHTML($html, $mode = HTMLParserMode::DEFAULT_MODE, $init = true, $close = true)
    {
        return parent::WriteHTML(self::inlineCommonFiles((string) $html), $mode, $init, $close);
    }

    /**
     * Mpdf decodes every text of the document here, so the marker is removed from the final text.
     *
     * @param string $html
     */
    public function lesser_entity_decode($html)
    {
        return str_replace(self::MARKER_TEXT, ' ', parent::lesser_entity_decode($html));
    }

    /**
     * Mpdf stores only arrays and scalars here, so no class has to be allowed.
     *
     * @param string $t
     */
    public function _getObjAttr($t)
    {
        $data = explode(self::OBJECT_IDENTIFIER, $t, 2);
        $values = [];

        foreach (explode(',', $data[1] ?? '', 2) as $pair) {
            $pair = explode('=', $pair, 2);
            $values[$pair[0]] = trim($pair[1] ?? '', self::OBJECT_IDENTIFIER);
        }

        return unserialize($values['objattr'] ?? '', ['allowed_classes' => false]);
    }

    /**
     * @param string $t
     * @param mixed  $link
     * @param mixed  $intlink
     * @param mixed  $return
     */
    public function _saveTextBuffer($t, $link = '', $intlink = '', $return = false)
    {
        return parent::_saveTextBuffer($this->removeMarkerFromCharacterCodes($t), $link, $intlink, $return);
    }

    /**
     * @param string $t
     * @param mixed  $link
     * @param mixed  $intlink
     */
    public function _saveCellTextBuffer($t, $link = '', $intlink = ''): void
    {
        parent::_saveCellTextBuffer($this->removeMarkerFromCharacterCodes($t), $link, $intlink);
    }

    private static function inlineCommonFiles(string $html): string
    {
        if (null === Container::$container || !str_contains($html, '/assets/'.CommonFileHelper::CATEGORY.'/')) {
            return $html;
        }

        try {
            $url = Container::$container->get(AccessUrlHelper::class)->getCurrent();
            if (null === $url) {
                return $html;
            }

            $hosts = [];
            $urlHost = parse_url((string) $url->getUrl(), PHP_URL_HOST);
            if (\is_string($urlHost)) {
                $hosts[] = $urlHost;
            }
            $requestHost = Container::getRequest()?->getHost();
            if (null !== $requestHost) {
                $hosts[] = $requestHost;
            }

            return Container::$container->get(CommonFileHelper::class)->inlineForPdf($html, (int) $url->getId(), $hosts);
        } catch (Throwable) {
            return $html;
        }
    }

    /**
     * Inside these tags Mpdf builds the text from character codes, after lesser_entity_decode() ran.
     *
     * @param string $text
     */
    private function removeMarkerFromCharacterCodes($text)
    {
        if (!$this->tta && !$this->tts && !$this->ttz) {
            return $text;
        }

        return str_replace(self::OBJECT_IDENTIFIER, ' ', (string) $text);
    }
}
