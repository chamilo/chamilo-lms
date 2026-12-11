<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Component\Badge\OpenBadge3Credential;
use Chamilo\CoreBundle\Component\Badge\OpenBadge3Jwt;
use Chamilo\CoreBundle\Component\Badge\OpenBadge3Png;
use Chamilo\CoreBundle\Component\Badge\OpenBadge3StatusList;
use Chamilo\CoreBundle\Component\Badge\OpenBadgePng;
use DateTimeImmutable;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\TestCase;

use const JSON_THROW_ON_ERROR;
use const OPENSSL_ALGO_SHA256;
use const OPENSSL_KEYTYPE_RSA;

final class OpenBadge3Test extends TestCase
{
    private const string KEY_ID = 'https://issuer.example.org/keys/test';
    private const string ISSUER_ID = 'https://issuer.example.org/profile';

    private static OpenSSLAsymmetricKey $key;
    private static OpenSSLAsymmetricKey $publicKey;

    public static function setUpBeforeClass(): void
    {
        self::$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::$publicKey = openssl_pkey_get_public(openssl_pkey_get_details(self::$key)['key']);
    }

    public function testCredentialUsesCurrentContextsAndDoesNotExposeRecipientEmail(): void
    {
        $credential = self::credential();
        $payload = OpenBadge3Credential::jwtPayload($credential);
        self::assertSame(OpenBadge3Credential::CONTEXT, $payload['@context']);
        self::assertSame(['VerifiableCredential', 'OpenBadgeCredential'], $payload['type']);
        self::assertSame(self::ISSUER_ID, $payload['iss']);
        self::assertSame($credential['credentialSubject']['id'], $payload['sub']);
        self::assertSame($credential['id'], $payload['jti']);
        self::assertSame(strtotime('2024-01-01T00:00:00Z'), $payload['nbf']);
        self::assertSame(strtotime('2090-01-01T00:00:00Z'), $payload['exp']);
        self::assertArrayNotHasKey('vc', $payload);
        self::assertStringNotContainsString('recipient@example.org', json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame('sha256$'.hash('sha256', 'recipient@example.org'.str_repeat('a', 64)), $payload['credentialSubject']['identifier'][0]['identityHash']);
    }

    public function testSignatureAndClaimsWithTrustedKey(): void
    {
        $credential = self::credential();
        $jwt = OpenBadge3Jwt::sign($credential, self::$key, self::KEY_ID);
        self::assertSame($credential, OpenBadge3Jwt::verifySignatureAndClaims($jwt, self::$publicKey, self::KEY_ID, self::ISSUER_ID));
        $jwk = OpenBadge3Jwt::publicJwk(self::$key, self::KEY_ID);
        self::assertSame(['kty', 'use', 'alg', 'kid', 'n', 'e'], array_keys($jwk));
        self::assertSame('RS256', $jwk['alg']);
        [$head, $body, $signature] = explode('.', $jwt);
        self::assertSame(1, openssl_verify($head.'.'.$body, base64_decode(strtr($signature, '-_', '+/'), true), self::$publicKey, OPENSSL_ALGO_SHA256));
    }

    public function testTamperedCredentialCannotBeVerified(): void
    {
        $jwt = OpenBadge3Jwt::sign(self::credential(), self::$key, self::KEY_ID);
        [$head, $body, $signature] = explode('.', $jwt);
        $payload = json_decode(base64_decode(strtr($body, '-_', '+/'), true), true, 64, JSON_THROW_ON_ERROR);
        $payload['name'] = 'Tampered';
        $body = rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $this->expectException(SignatureInvalidException::class);
        OpenBadge3Jwt::verifySignatureAndClaims($head.'.'.$body.'.'.$signature, self::$publicKey, self::KEY_ID, self::ISSUER_ID);
    }

    public function testValidSignatureWithMismatchingSubjectIsRejected(): void
    {
        $payload = OpenBadge3Credential::jwtPayload(self::credential());
        $payload['sub'] = 'https://issuer.example.org/subjects/other';
        $jwt = JWT::encode($payload, self::$key, 'RS256', self::KEY_ID);
        $this->expectException(InvalidArgumentException::class);
        OpenBadge3Jwt::verifySignatureAndClaims($jwt, self::$publicKey, self::KEY_ID, self::ISSUER_ID);
    }

    public function testWrongIssuerIsRejectedEvenWithValidSignature(): void
    {
        $jwt = OpenBadge3Jwt::sign(self::credential(), self::$key, self::KEY_ID);
        $this->expectException(InvalidArgumentException::class);
        OpenBadge3Jwt::verifySignatureAndClaims($jwt, self::$publicKey, self::KEY_ID, 'https://other.example.org/profile');
    }

    public function testUntrustedKeyIsRejected(): void
    {
        $jwt = OpenBadge3Jwt::sign(self::credential(), self::$key, self::KEY_ID);
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->expectException(SignatureInvalidException::class);
        OpenBadge3Jwt::verifySignatureAndClaims($jwt, openssl_pkey_get_public(openssl_pkey_get_details($other)['key']), self::KEY_ID, self::ISSUER_ID);
    }

    public function testRevocationListUsesW3cBitOrderingAndMinimumLength(): void
    {
        $encoded = OpenBadge3StatusList::encode([0, 7, 8, 131071]);
        self::assertStringStartsWith('u', $encoded);
        $compressed = base64_decode(strtr(substr($encoded, 1), '-_', '+/'), true);
        if (false === $compressed) {
            self::fail('The encoded status list must contain valid base64url data.');
        }
        $raw = gzdecode($compressed);
        if (false === $raw) {
            self::fail('The compressed status list must contain valid gzip data.');
        }
        self::assertSame(16384, \strlen($raw));
        self::assertSame(0x81, \ord($raw[0]));
        self::assertSame(0x80, \ord($raw[1]));
        self::assertSame(0x01, \ord($raw[16383]));
    }

    public function testOutOfRangeStatusIndexIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OpenBadge3StatusList::encode([OpenBadge3StatusList::SIZE]);
    }

    public function testPngRebakingReplacesOldCredentialsWithoutChangingImage(): void
    {
        $png = self::png();
        $ob2 = OpenBadgePng::bake($png, ['id' => 'https://issuer.example.org/old']);
        $jwt = OpenBadge3Jwt::sign(self::credential(), self::$key, self::KEY_ID);
        $ob3 = OpenBadge3Png::bake($ob2, $jwt);
        OpenBadgePng::validate($ob3);
        self::assertSame(1, substr_count($ob3, "openbadgecredential\0\0\0\0\0"));
        self::assertStringContainsString($jwt, $ob3);
        self::assertStringNotContainsString("openbadges\0", $ob3);
        self::assertSame($ob3, OpenBadge3Png::bake($ob3, $jwt));
        self::assertSame(substr($png, 0, -12), substr($ob3, 0, \strlen($png) - 12));
    }

    private static function credential(): array
    {
        return OpenBadge3Credential::build(
            'https://issuer.example.org/credentials/uuid',
            self::ISSUER_ID,
            'Example institution',
            'https://issuer.example.org/subjects/uuid',
            'recipient@example.org',
            str_repeat('a', 64),
            'https://issuer.example.org/achievements/uuid',
            'Sample achievement',
            'Sample description',
            'Complete the assessment.',
            'https://issuer.example.org/images/badge.png',
            new DateTimeImmutable('2024-01-01T00:00:00Z'),
            'https://issuer.example.org/status/1',
            7,
            new DateTimeImmutable('2090-01-01T00:00:00Z'),
        );
    }

    private static function png(): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0))
            .$chunk('IDAT', gzcompress("\0\xff\x80\0\xff"))
            .$chunk('IEND', '');
    }
}
