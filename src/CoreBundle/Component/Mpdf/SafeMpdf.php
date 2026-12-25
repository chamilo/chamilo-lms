<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Component\Mpdf;

use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;

/**
 * Hardened Mpdf wrapper. Mpdf keeps its inline objects as serialized text behind an
 * internal marker, so text of the document must never be read as one of them.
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

    public function SetHTMLHeader($header = '', $OE = '', $write = false)
    {
        if (\is_string($header)) {
            $header = self::sanitizeHtml($header);
        }

        return parent::SetHTMLHeader($header, $OE, $write);
    }

    public function SetHTMLFooter($footer = '', $OE = '')
    {
        if (\is_string($footer)) {
            $footer = self::sanitizeHtml($footer);
        }

        return parent::SetHTMLFooter($footer, $OE);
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

        foreach (explode(',', $data[1], 2) as $pair) {
            $pair = explode('=', $pair, 2);
            $values[$pair[0]] = trim($pair[1], self::OBJECT_IDENTIFIER);
        }

        return unserialize($values['objattr'], ['allowed_classes' => false]);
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

    /**
     * Inside these tags Mpdf builds the text from character codes, after sanitizeHtml() ran.
     *
     * @param string $text
     */
    private function removeMarkerFromCharacterCodes($text)
    {
        if (!$this->tta && !$this->tts && !$this->ttz) {
            return $text;
        }

        while (str_contains((string) $text, self::OBJECT_IDENTIFIER)) {
            $text = str_replace(self::OBJECT_IDENTIFIER, '', $text);
        }

        return $text;
    }
}
