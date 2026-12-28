<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Component\HTMLPurifier\Filter;

use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Framework\Container;
use HTMLPurifier_Config;
use HTMLPurifier_Context;
use HTMLPurifier_Filter;

/**
 * Class definition for HTMLPurifier that allows (but controls) iframes.
 */
/**
 * Based on: http://stackoverflow.com/questions/4739284/htmlpurifier-iframe-vimeo-and-youtube-video
 * Iframe filter that does some primitive whitelisting in a somewhat recognizable and tweakable way.
 */
class AllowIframes extends HTMLPurifier_Filter
{
    public $name = 'AllowIframes';

    /**
     * @param string               $html
     * @param HTMLPurifier_Config  $config
     * @param HTMLPurifier_Context $context
     *
     * @return string
     */
    public function preFilter($html, $config, $context)
    {
        $html = preg_replace('#<iframe#i', '<img class="MyIframe"', $html);

        return preg_replace('#</iframe>#i', '</img>', $html);
    }

    /**
     * @param string               $html
     * @param HTMLPurifier_Config  $config
     * @param HTMLPurifier_Context $context
     *
     * @return string
     */
    public function postFilter($html, $config, $context)
    {
        $post_regex = '#<img class="MyIframe"([^>]+?)>#';

        return preg_replace_callback($post_regex, [$this, 'postFilterCallback'], $html);
    }

    /**
     * @param array $matches
     *
     * @return string
     */
    protected function postFilterCallback($matches)
    {
        if (preg_match('/(?:^|\s)src="([^"]*)"/', $matches[1], $source)) {
            $geoGebraIframe = self::buildGeoGebraIframe($source[1]);
            if (null !== $geoGebraIframe) {
                return $geoGebraIframe;
            }
        }

        // Domain Whitelist
        $hostName = [];
        preg_match('#https?://(.*)#i', Container::$container->get(AccessUrlHelper::class)->getRequestBaseUrl(), $hostName);

        $youTubeMatch = preg_match('#src="(https:)?//www.youtube(-nocookie)?.com/#i', $matches[1]);
        $vimeoMatch = preg_match('#://player.vimeo.com/#i', $matches[1]);
        $googleMapsMatch = preg_match('#src="https://maps.google.com/#i', $matches[1]);
        $slideShare = preg_match('#src="(https?:)?//www.slideshare.net/#', $matches[1]);
        $platformDomain = preg_match('#src="https?://(.+\.)?'.$hostName[1].'#i', $matches[1]);

        if ($youTubeMatch || $vimeoMatch || $googleMapsMatch || $slideShare || $platformDomain) {
            $extra = ' frameborder="0"';
            if ($youTubeMatch) {
                $extra .= ' allowfullscreen';
            } elseif ($vimeoMatch) {
                $extra .= ' webkitAllowFullScreen mozallowfullscreen allowFullScreen';
            }

            return '<iframe '.$matches[1].$extra.'></iframe>';
        }

        return '';
    }

    /**
     * Only accept the canonical public material iframe created by the editor.
     * Rebuild the attributes rather than forwarding the purified image attributes.
     */
    public static function buildGeoGebraIframe(string $source): ?string
    {
        if (!preg_match('#\Ahttps://www\.geogebra\.org/material/iframe/id/[A-Za-z0-9]{1,64}/width/800/height/500/border/888888/sdz/true\z#', $source)) {
            return null;
        }

        return '<iframe src="'.$source.'" title="GeoGebra" width="800" height="500" style="border:0;max-width:100%" sandbox="allow-scripts allow-same-origin" loading="lazy" referrerpolicy="no-referrer"></iframe>';
    }
}
