<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Component\Mpdf;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\CommonFileHelper;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Throwable;

/**
 * Mpdf that reads its remote files through SafeMpdfHttpClient and embeds the common pictures of every
 * URL, which the HTTP client cannot fetch from the platform itself.
 */
class SafeMpdf extends Mpdf
{
    public function __construct(array $config = [], $container = null)
    {
        parent::__construct($config, $container ?? SafeMpdfHttpClient::container());
    }

    /**
     * @param string $html
     * @param int    $mode
     * @param bool   $init
     * @param bool   $close
     */
    public function WriteHTML($html, $mode = HTMLParserMode::DEFAULT_MODE, $init = true, $close = true)
    {
        return parent::WriteHTML(self::inlineCommonFiles((string) $html), $mode, $init, $close);
    }

    private static function inlineCommonFiles(string $html): string
    {
        if (null === Container::$container || !str_contains($html, '/assets/'.CommonFileHelper::CATEGORY.'/')) {
            return $html;
        }

        try {
            $helper = Container::$container->get(CommonFileHelper::class);
            $hosts = $helper->getPlatformHosts();
            $requestHost = Container::getRequest()?->getHost();
            if (null !== $requestHost) {
                $hosts[] = $requestHost;
            }

            return $helper->inlineForPdf($html, $hosts);
        } catch (Throwable) {
            return $html;
        }
    }
}
