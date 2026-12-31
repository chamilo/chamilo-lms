<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Mpdf;

use ArrayObject;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Mpdf\Mpdf;
use PHPUnit\Framework\TestCase;

/**
 * Text of a document must never become an internal object of Mpdf, and the inline
 * objects that Mpdf creates itself must still work.
 */
final class SafeMpdfTest extends TestCase
{
    public function testInlineObjectsNeverCreateClassInstances(): void
    {
        $data = ['type' => 'image', 'width' => 12.5, 'item' => new ArrayObject()];

        $result = $this->createPdf(SafeMpdf::class)->_getObjAttr($this->mark(serialize($data)));

        self::assertSame('image', $result['type']);
        self::assertSame(12.5, $result['width']);
        self::assertNotInstanceOf(ArrayObject::class, $result['item']);
    }

    public function testTextBuiltFromCharacterCodesCannotHoldAnInlineObject(): void
    {
        $pdf = $this->createPdf(SafeMpdf::class);
        $pdf->tta = true;
        $pdf->_saveTextBuffer($this->mark(serialize(['type' => 'image'])));

        self::assertStringNotContainsString(Mpdf::OBJECT_IDENTIFIER, $pdf->textbuffer[0][0]);
    }

    public function testTextOfTheDocumentIsNeverReadAsAnInlineObject(): void
    {
        $text = "\u{BB}\u{A4}\u{AC}type=image,objattr=".serialize(['type' => 'image']);

        foreach (['<p>%s</p>', '<table><tr><td>%s</td></tr></table>', '<ul><li>%s</li></ul>'] as $format) {
            $pdf = new class(['mode' => 'c', 'tempDir' => \dirname(__DIR__, 4).'/var/cache/mpdf-test']) extends SafeMpdf {
                public array $objects = [];

                public function _getObjAttr($t)
                {
                    $this->objects[] = $t;

                    return parent::_getObjAttr($t);
                }
            };
            $pdf->WriteHTML(\sprintf($format, $text));

            self::assertStringNotContainsString('type=image', implode('', $pdf->objects));
        }
    }

    public function testMarkerIsReplacedSoThatTheTextAroundItCannotFormAnotherOne(): void
    {
        $text = str_repeat("\u{BB}", 3).str_repeat("\u{A4}\u{AC}", 3);

        $result = $this->createPdf(SafeMpdf::class)->lesser_entity_decode($text);

        self::assertStringNotContainsString("\u{BB}\u{A4}\u{AC}", $result);
    }

    public function testTextWithTheNotSignAfterAMultibyteCharacterIsRendered(): void
    {
        $html = "<p>\u{4EE4}\u{AC}p \u{6EE4}&not;q</p>";

        self::assertSame($this->render(Mpdf::class, $html), $this->render(SafeMpdf::class, $html));
    }

    public function testMalformedInlineObjectDoesNotStopTheExport(): void
    {
        $pdf = $this->createPdf(SafeMpdf::class);

        self::assertFalse($pdf->_getObjAttr(Mpdf::OBJECT_IDENTIFIER.'text'.Mpdf::OBJECT_IDENTIFIER));
        self::assertFalse($pdf->_getObjAttr(Mpdf::OBJECT_IDENTIFIER.'type=image'.Mpdf::OBJECT_IDENTIFIER));
    }

    public function testInlineObjectsOfMpdfAreRenderedAsBefore(): void
    {
        $html = '<h1>Title</h1><hr><ul><li>One</li><li>Two</li></ul><p>a &raquo; b <a name="x" href="#x">link</a></p>'
            .'<img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==" width="20">'
            .'<table border="1"><tr><td>Cell <img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==" width="9">'
            .'<table><tr><td>Nested</td></tr></table></td></tr></table>'
            .'<form><input type="text" value="v"><input type="checkbox" checked><textarea>Area</textarea><select><option>S</option></select></form>'
            .'<barcode code="978-0-9542246-0" type="ISBN"/><dottab/> end <meter value="3" max="5">3</meter>';

        self::assertSame($this->render(Mpdf::class, $html), $this->render(SafeMpdf::class, $html));
    }

    private function mark(string $serialized): string
    {
        return Mpdf::OBJECT_IDENTIFIER.'type=image,objattr='.$serialized.Mpdf::OBJECT_IDENTIFIER;
    }

    /**
     * @template T of Mpdf
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function createPdf(string $class): Mpdf
    {
        return new $class(['mode' => 'utf-8', 'tempDir' => \dirname(__DIR__, 4).'/var/cache/mpdf-test']);
    }

    /**
     * The page content, without the dates and ids that change in each document.
     *
     * @param class-string<Mpdf> $class
     *
     * @return array<int, string>
     */
    private function render(string $class, string $html): array
    {
        $pdf = $this->createPdf($class);
        $pdf->WriteHTML($html);

        return $pdf->pages;
    }
}
