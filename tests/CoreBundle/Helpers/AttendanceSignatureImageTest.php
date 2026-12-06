<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\AttendanceSignatureImage;
use PHPUnit\Framework\TestCase;

use const IMAGETYPE_PNG;

final class AttendanceSignatureImageTest extends TestCase
{
    private const string SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAMgAAABQCAYAAABcbTqwAAADVElEQVR4nO3c0ZKcIBCFYUjl/V+ZXFllTbQFBfo0/N9ddrMrOBy7cdzJpZQE4Nof7wEAyggIYCAggIGAAAYCAhgICGAgIICBgAAGAgIYCAhgkAhIzpnnXSDJPSBHOM4hITBQ8dd7AGcEA2pcK4gVCMICBe4tFqDMLSBUCEQgXUEIEby5BORq4ZdScikle4wHuDM9IFQFRCLRYlmVg0DB09SA3LVW1r+xF7ULokQFeaJ20tBfzrlcPVXhbVpAaqrH09exJqVA/JoSEOUTAD/nqnH1vdnjueL2LFZrlcg5FyrLGp4Wv9LrPLyCtLRWrf8H8UQKR0pBNumRKG40FVjtVEq6bxTnkZ/N+7Z69Pr52aKNd4ZoFeOXdAVRP3ln6ptND9HDkdLATfpOV9OnhbDbDYYVgnEYUkFGXjXVrsi1FwK1cY8QdZ9hmdZivT0xyifUCsduIVmpapx1D8gurdXb58pWC8mKVeNMepN+x3uR8djM+sE4dA3IqOqhdKLfzPH3+94B/2rVdupKt7tY0V/0Gj0vABHvbO0UjEO3Nwpn7D1+jzHzBekxv6j7sx2DcejSYkV94Wv1ml/ETfvO4Ugp6Cb9MGNx9Q5/lJDssgl/8rnFml09ZrZZI+emWnV3rxi/QleQkUYvYMVKQjj+96mCeFwFPW4GjDiGx7FaxnC2YzAOryuI19VuhQA+/e5Z55Z9xrOuLVbkk3m3WGbMySMkVI06r1os77ag9/G95zNzHASjTchNes8XUSUcd8ftVUlop95pDojSgvpKcS4jQkLVeK8pIN63IS2tY1MMx6Hney1UjW8+t1hK7Ugt5XAcvjwBTDD6qQ5IhEVVI/I8akJCO9VXyE36nZoPT/j9mvKCadmPUDXGqLrNq7ywap/NUp7DE2vsVIyxlqogKV0vmMjhSOm+khCO8R4Dor64nsaiPv5aLWOmnernMSCRT/Yq4TjU/O175PkpanrURPXvqGtvgSqO/Y3Vgq9s6IdXz7RjP656wVrJcpv0K6suolXnpWT5gLCI8MUyAbkKAuHAV8sE5GB9eDTQaplNOjDCchUE6ImAAAYCAhgICGAgIICBgAAGAgIYCAhgICCAgYAABgICGAgIYCAggIGAAAYCAhgICGAgIIDhH/olcKu9AwSxAAAAAElFTkSuQmCC';

    public function testPngIsNormalizedForPdfRendering(): void
    {
        $result = AttendanceSignatureImage::toDataUri(self::SIGNATURE);
        self::assertNotNull($result);
        self::assertStringStartsWith('data:image/png;base64,', $result);
        $size = getimagesizefromstring(base64_decode(substr($result, 22), true));
        self::assertSame(320, $size[0]);
        self::assertSame(120, $size[1]);
        self::assertSame(IMAGETYPE_PNG, $size[2]);
    }

    public function testUnsafeOrInvalidSignaturesAreIgnored(): void
    {
        $oversizedHeader = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 100000, 100000)."\x08\x06\x00\x00\x00";
        foreach ([
            null,
            '',
            'https://example.invalid/signature.png',
            'file:///etc/passwd',
            '<img src="https://example.invalid/signature.png">',
            'data:image/svg+xml;base64,PHN2Zz4=',
            'data:image/png;base64,AAAA',
            'data:image/png;base64,invalid"',
            'data:image/png;base64,'.str_repeat('A', 65536),
            'data:image/png;base64,'.base64_encode($oversizedHeader),
            'data:image/png;base64,'.base64_encode(substr(base64_decode(substr(self::SIGNATURE, 22), true), 0, 33)),
        ] as $value) {
            self::assertNull(AttendanceSignatureImage::toDataUri($value));
        }
    }
}
