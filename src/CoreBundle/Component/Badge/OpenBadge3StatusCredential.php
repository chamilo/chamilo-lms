<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Badge;

use DateTimeImmutable;
use DateTimeZone;
use Firebase\JWT\JWT;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use SensitiveParameter;

/** W3C Bitstring Status List Credential secured using VC-JOSE-COSE. */
final class OpenBadge3StatusCredential
{
    public static function build(string $id, string $issuer, DateTimeImmutable $now, DateTimeImmutable $until, array $revoked): array
    {
        OpenBadge3Credential::assertHttpsId($id);
        OpenBadge3Credential::assertHttpsId($issuer);
        if ($id === $issuer || $until <= $now) {
            throw new InvalidArgumentException('Invalid status credential identity or validity interval.');
        }
        $utc = new DateTimeZone('UTC');

        return [
            '@context' => ['https://www.w3.org/ns/credentials/v2'],
            'type' => ['VerifiableCredential', 'BitstringStatusListCredential'],
            'id' => $id,
            'issuer' => $issuer,
            'validFrom' => $now->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'validUntil' => $until->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'credentialSubject' => [
                'id' => $id.'#list',
                'type' => 'BitstringStatusList',
                'statusPurpose' => 'revocation',
                'encodedList' => OpenBadge3StatusList::encode($revoked),
            ],
        ];
    }

    public static function sign(array $payload, #[SensitiveParameter] OpenSSLAsymmetricKey $key, string $keyId): string
    {
        OpenBadge3Jwt::publicJwk($key, $keyId);

        return JWT::encode($payload, $key, 'RS256', $keyId, ['typ' => 'vc+jwt']);
    }
}
