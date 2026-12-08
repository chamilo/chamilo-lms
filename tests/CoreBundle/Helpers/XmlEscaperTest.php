<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\XmlEscaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The legacy exports write XML by hand from stored (raw) values: a title such as "A & B <x>" must not break the
 * file nor add elements, and session_import.php (SimpleXML) must read the same value back.
 */
final class XmlEscaperTest extends TestCase
{
    public function testMarkupCharactersAreEscapedAndRoundTrip(): void
    {
        $title = 'A & B <x> "q" \'s\' </SessionName><Evil>1</Evil>';
        $xml = '<Sessions><Session><SessionName>'.XmlEscaper::text($title).'</SessionName></Session></Sessions>';

        $root = simplexml_load_string($xml);

        $this->assertNotFalse($root, 'the exported XML must be well-formed');
        $this->assertSame($title, (string) $root->Session->SessionName);
        $this->assertCount(0, $root->xpath('//Evil'));
    }

    public function testQuotesAreEscapedSoTheValueIsSafeInAnAttributeToo(): void
    {
        $value = 'x" onload="1\' y';
        $root = simplexml_load_string('<a t="'.XmlEscaper::text($value).'"/>');

        $this->assertNotFalse($root);
        $this->assertSame($value, (string) $root['t']);
        $this->assertCount(1, $root->attributes());
    }

    public function testAnAmpersandIsEscapedOnceAndNotDoubleEncodedOnImport(): void
    {
        $this->assertSame('A &amp; B', XmlEscaper::text('A & B'));
        $root = simplexml_load_string('<a>'.XmlEscaper::text('A &amp; B').'</a>');
        // A stored "&amp;" is a literal value and comes back as such.
        $this->assertSame('A &amp; B', (string) $root);
    }

    public function testCharactersForbiddenInXmlAreDropped(): void
    {
        $root = simplexml_load_string('<a>'.XmlEscaper::text("ab\x00\x08\x0Bc\x1F").'</a>');

        $this->assertNotFalse($root);
        $this->assertSame('abc', (string) $root);
    }

    public function testInvalidUtf8DoesNotEmptyTheValue(): void
    {
        $this->assertNotSame('', XmlEscaper::text("caf\xE9"));
    }

    public function testNonStringValuesAreCast(): void
    {
        $this->assertSame('5', XmlEscaper::text(5));
        $this->assertSame('', XmlEscaper::text(null));
    }

    #[DataProvider('tagNames')]
    public function testDataBuiltTagNamesAreValidElementNames(int|string $name, string $expected): void
    {
        $tag = XmlEscaper::tagName($name);

        $this->assertSame($expected, $tag);
        $this->assertNotFalse(simplexml_load_string('<'.$tag.'>x</'.$tag.'>'));
    }

    /**
     * @return array<string, array{string|int, string}>
     */
    public static function tagNames(): array
    {
        return [
            'plain' => ['UserName', 'UserName'],
            'space and brackets' => ['a b><c', 'a_b__c'],
            'attribute injection' => ['x onload="1"', 'x_onload__1_'],
            'leading underscore is kept' => ['_x', '_x'],
            'leading digit' => ['1st', '_1st'],
            'numeric key' => [0, '_0'],
            'empty' => ['', '_'],
        ];
    }

    public function testTheExportsEscapeWhatTheyWrite(): void
    {
        $root = __DIR__.'/../../../public/main/';
        $session = (string) file_get_contents($root.'session/session_export.php');
        $lib = (string) file_get_contents($root.'inc/lib/export.lib.inc.php');

        $this->assertDoesNotMatchRegularExpression('/<(SessionName|Tutor|User|CourseCode)>\$/', $session);
        $this->assertStringNotContainsString("'<'.\$key.'>'.\$value", $lib);
        $this->assertStringContainsString('XmlEscaper::text($value)', $lib);
        $this->assertStringContainsString('XmlEscaper::tagName($key)', $lib);
        $this->assertStringContainsString('XmlEscaper::text($row[\'title\'])', $session);
        // The XML must carry the users and courses again: they were dropped when $add was overwritten.
        $this->assertMatchesRegularExpression('/<SessionCategory>.*\.\$users\s*\.\$courses;/s', $session);
    }
}
