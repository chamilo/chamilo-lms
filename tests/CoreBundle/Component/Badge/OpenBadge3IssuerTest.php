<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Component\Badge\OpenBadge3Jwt;
use Chamilo\CoreBundle\Component\Badge\OpenBadge3StatusCredential;
use Chamilo\CoreBundle\Entity\OpenBadge3IssuedCredential;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use DateTimeImmutable;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;

use const OPENSSL_KEYTYPE_RSA;

final class OpenBadge3IssuerTest extends TestCase
{
    public function testIssuerCannotAcceptAnotherOriginOrPrivateJwkMembers(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $jwk = OpenBadge3Jwt::publicJwk($key, 'https://portal.example/key');
        $jwk['kid'] = OpenBadge3Issuer::keyIdFor('https://portal.example', $jwk);
        $issuer = new OpenBadge3Issuer(1, 'https://portal.example', 'QA institution', $jwk);
        self::assertSame('https://portal.example/.well-known/open-badges/issuer', $issuer->getIssuerId());
        self::assertFalse($issuer->hasFreshStatus(new DateTimeImmutable()));
        $this->expectException(InvalidArgumentException::class);
        new OpenBadge3Issuer(2, 'https://other.example', 'Other institution', $jwk);
    }

    public function testStatusCredentialSignatureAndRevocationBit(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $now = new DateTimeImmutable('now');
        $payload = OpenBadge3StatusCredential::build('https://portal.example/status/1', 'https://portal.example/issuer', $now, $now->modify('+24 hours'), [42]);
        $jwt = OpenBadge3StatusCredential::sign($payload, $key, 'https://portal.example/key');
        $headers = new stdClass();
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);
        $decoded = JWT::decode($jwt, new Key($details['key'], 'RS256'), $headers);
        self::assertSame('vc+jwt', $headers->typ);
        self::assertSame('https://portal.example/key', $headers->kid);
        self::assertSame($payload['issuer'], $decoded->issuer);
        self::assertSame('BitstringStatusList', $decoded->credentialSubject->type);
        $compressed = base64_decode(strtr(substr($decoded->credentialSubject->encodedList, 1), '-_', '+/'), true);
        self::assertNotFalse($compressed);
        $bytes = gzdecode($compressed);
        self::assertNotFalse($bytes);
        self::assertSame(16384, \strlen($bytes));
        self::assertSame(0x20, \ord($bytes[5]));
        self::assertSame(0, \ord($bytes[6]));
    }

    public function testRevocationCannotBeResetAndStatusExpires(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $jwk = OpenBadge3Jwt::publicJwk($key, 'https://portal.example/key');
        $jwk['kid'] = OpenBadge3Issuer::keyIdFor('https://portal.example', $jwk);
        $issuer = new OpenBadge3Issuer(1, 'https://portal.example', 'QA institution', $jwk);
        $now = new DateTimeImmutable('2026-12-10T12:00:00Z');
        $later = $now->modify('+24 hours');
        $issuer->replaceStatus('signed.status.list', $later);
        self::assertTrue($issuer->hasFreshStatus($now));
        self::assertFalse($issuer->hasFreshStatus($later));
        $record = new OpenBadge3IssuedCredential(str_repeat('a', 64), $issuer, 1, 2, '00000000-0000-4000-8000-000000000001', 42, 'abc.def.ghi', str_repeat('b', 64), ['name' => 'QA'], 'fixture', $now);
        $record->revoke($now);
        $record->revoke($later);
        self::assertSame($now, $record->getRevokedAt());
        self::assertSame('abc.def.ghi', $record->getJwt());
        self::assertSame(42, $record->getStatusIndex());
    }
}
