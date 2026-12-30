<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Settings;

use Chamilo\CoreBundle\Settings\SettingValueDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SettingValueDecoderTest extends TestCase
{
    #[DataProvider('values')]
    public function testDecode(mixed $value, mixed $expected): void
    {
        self::assertSame($expected, SettingValueDecoder::decode($value));
    }

    public static function values(): iterable
    {
        yield 'array' => [['email', 'phone'], ['email', 'phone']];

        yield 'JSON object' => ['{"options":{"a":true}}', ['options' => ['a' => true]]];

        yield 'JSON list' => ['["email"]', ['email']];

        yield 'serialized' => [serialize(['a' => 1]), ['a' => 1]];

        yield 'serialized object is refused' => ['O:8:"stdClass":0:{}', 'O:8:"stdClass":0:{}'];

        yield 'comma separated' => [' email, phone,, 0 ', ['email', 'phone', '0']];

        yield 'one word' => ['email', 'email'];

        yield 'PHP array' => ["array('a' => true)", ['a' => true]];

        yield 'broken PHP array' => ['array(', 'array('];

        yield 'empty' => ['', ''];

        yield 'null' => [null, null];

        yield 'boolean text' => ['true', 'true'];
    }
}
