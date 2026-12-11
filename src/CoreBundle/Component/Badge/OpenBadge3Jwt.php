<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Badge;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use SensitiveParameter;
use stdClass;

use const JSON_THROW_ON_ERROR;
use const OPENSSL_KEYTYPE_RSA;

/** Narrow RS256 VC-JWT profile; never reuse Chamilo authentication keys for credentials. */
final class OpenBadge3Jwt
{
    public static function sign(array $credential, #[SensitiveParameter] OpenSSLAsymmetricKey $privateKey, string $keyId): string
    {
        OpenBadge3Credential::assertHttpsId($keyId);
        self::rsaDetails($privateKey);

        return JWT::encode(OpenBadge3Credential::jwtPayload($credential), $privateKey, 'RS256', $keyId);
    }

    /**
     * Public parameters only, suitable for publication at the trusted key URL.
     */
    public static function publicJwk(OpenSSLAsymmetricKey $key, string $keyId): array
    {
        OpenBadge3Credential::assertHttpsId($keyId);
        $details = self::rsaDetails($key);

        return [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $keyId,
            'n' => self::base64Url($details['rsa']['n']),
            'e' => self::base64Url($details['rsa']['e']),
        ];
    }

    /**
     * Checks our issued profile's signature and claim consistency against a pre-trusted key.
     * Does not establish issuer trust, JSON-LD conformance, recipient ownership or revocation.
     * Never load a key from an untrusted JWT header in this method.
     */
    public static function verifySignatureAndClaims(string $jwt, OpenSSLAsymmetricKey $publicKey, string $expectedKeyId, string $expectedIssuer): array
    {
        OpenBadge3Credential::assertHttpsId($expectedKeyId);
        OpenBadge3Credential::assertHttpsId($expectedIssuer);
        self::rsaDetails($publicKey);
        if (\strlen($jwt) > 262144 || !preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/D', $jwt)) {
            throw new InvalidArgumentException('Invalid compact credential format.');
        }
        $headers = new stdClass();
        $decoded = JWT::decode($jwt, new Key($publicKey, 'RS256'), $headers);
        if ('RS256' !== ($headers->alg ?? null) || 'JWT' !== ($headers->typ ?? null)
            || $expectedKeyId !== ($headers->kid ?? null)
            || array_diff(array_keys(get_object_vars($headers)), ['alg', 'typ', 'kid'])) {
            throw new InvalidArgumentException('Unexpected credential signature header.');
        }
        $payload = json_decode(json_encode($decoded, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        $credential = array_diff_key($payload, array_flip(['iss', 'sub', 'jti', 'nbf', 'exp']));
        $expected = OpenBadge3Credential::jwtPayload($credential);
        foreach (['iss', 'sub', 'jti', 'nbf', 'exp'] as $name) {
            if (\array_key_exists($name, $expected) !== \array_key_exists($name, $payload)
                || ($expected[$name] ?? null) !== ($payload[$name] ?? null)) {
                throw new InvalidArgumentException('Credential and JWT claims do not match.');
            }
        }
        if ($expectedIssuer !== $payload['iss'] || $payload['nbf'] > time() || (isset($payload['exp']) && $payload['exp'] <= time())) {
            throw new InvalidArgumentException('Credential issuer or validity interval is not accepted.');
        }

        return $credential;
    }

    private static function rsaDetails(#[SensitiveParameter] OpenSSLAsymmetricKey $key): array
    {
        $details = openssl_pkey_get_details($key);
        if (false === $details || OPENSSL_KEYTYPE_RSA !== $details['type'] || $details['bits'] < 2048) {
            throw new InvalidArgumentException('An RSA key of at least 2048 bits is required.');
        }

        return $details;
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
