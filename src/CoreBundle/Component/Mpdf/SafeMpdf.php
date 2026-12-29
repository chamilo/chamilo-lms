<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Component\Mpdf;

use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;
use ReflectionClass;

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
     * Remote images always go through the HTTP client that refuses internal addresses.
     *
     * @param mixed $container
     */
    public function __construct(array $config = [], $container = null)
    {
        parent::__construct($config + self::installedFontsConfig(), $container ?? SafeMpdfHttpClient::container());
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

    /**
     * Mpdf throws when a document asks for a font whose file is missing, so only the fonts left by
     * MpdfFontCleanup are declared. Any other font name then falls back to the default font.
     */
    private static function installedFontsConfig(): array
    {
        static $config = null;

        if (null !== $config) {
            return $config;
        }

        $defaults = (new FontVariables())->getDefaults();
        $directory = \dirname((string) (new ReflectionClass(Mpdf::class))->getFileName(), 2).'/ttfonts/';

        $fonts = array_filter($defaults['fontdata'], static function (array $font) use ($directory): bool {
            foreach (['R', 'B', 'I', 'BI'] as $style) {
                if (isset($font[$style]) && !is_file($directory.$font[$style])) {
                    return false;
                }
            }

            return true;
        });

        foreach ($fonts as &$font) {
            if (isset($font['sip-ext']) && !isset($fonts[$font['sip-ext']])) {
                unset($font['sip-ext']);
            }
        }
        unset($font);

        return $config = [
            'fontdata' => $fonts,
            'backupSubsFont' => array_values(array_intersect($defaults['backupSubsFont'], array_keys($fonts))),
            'backupSIPFont' => isset($fonts[$defaults['backupSIPFont']]) ? $defaults['backupSIPFont'] : '',
        ];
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
