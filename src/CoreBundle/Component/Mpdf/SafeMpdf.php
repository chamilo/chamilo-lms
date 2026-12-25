<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Component\Mpdf;

use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;

/**
 * Hardened Mpdf wrapper that strips internal object-identifier sequences
 * before HTML parsing.
 */
class SafeMpdf extends Mpdf
{
    public static function sanitizeHtml(string $html): string
    {
        if ('' === $html) {
            return '';
        }

        $b1 = '(?:\xbb|\xc2\xbb|&(?:raquo|#0*187|#x0*bb);?)';
        $b2 = '(?:\xa4|\xc2\xa4|&(?:curren|#0*164|#x0*a4);?)';
        $b3 = '(?:\xac|\xc2\xac|&(?:not|#0*172|#x0*ac);?)';
        $pattern = '/'.$b1.$b2.$b3.'/i';

        do {
            $prev = $html;
            $html = str_replace(self::OBJECT_IDENTIFIER, '', $html);
            $html = (string) preg_replace($pattern, '', $html);
        } while ($html !== $prev);

        return $html;
    }

    public function WriteHTML($html, $mode = HTMLParserMode::DEFAULT_MODE, $init = true, $close = true)
    {
        if (\is_string($html) && HTMLParserMode::HEADER_CSS !== $mode) {
            $html = self::sanitizeHtml($html);
        }

        return parent::WriteHTML($html, $mode, $init, $close);
    }

    public function SetHTMLHeader($header = '', $side = '', $write = false)
    {
        if (\is_string($header)) {
            $header = self::sanitizeHtml($header);
        }

        return parent::SetHTMLHeader($header, $side, $write);
    }

    public function SetHTMLFooter($footer = '', $side = '')
    {
        if (\is_string($footer)) {
            $footer = self::sanitizeHtml($footer);
        }

        return parent::SetHTMLFooter($footer, $side);
    }
}
