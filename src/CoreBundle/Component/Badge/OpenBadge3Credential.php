<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Badge;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

use const FILTER_VALIDATE_EMAIL;
use const FILTER_VALIDATE_URL;

/** Builds a restricted OB3/VCDM 2.0 credential profile from trusted issuer data. */
final class OpenBadge3Credential
{
    public const array CONTEXT = [
        'https://www.w3.org/ns/credentials/v2',
        'https://purl.imsglobal.org/spec/ob/v3p0/context-3.0.3.json',
    ];

    /**
     * IDs, dates, salt and status index must come from the issuer's persistent issuance record.
     * No request-supplied achievement or recipient data may reach this method without authorization.
     */
    public static function build(
        string $credentialId,
        string $issuerId,
        string $issuerName,
        string $subjectId,
        string $recipientEmail,
        string $salt,
        string $achievementId,
        string $achievementName,
        string $description,
        string $criteria,
        string $imageUrl,
        DateTimeInterface $validFrom,
        string $statusListUrl,
        int $statusIndex,
        ?DateTimeInterface $validUntil = null,
    ): array {
        foreach ([$credentialId, $issuerId, $subjectId, $achievementId, $imageUrl, $statusListUrl] as $url) {
            self::assertHttpsId($url);
        }
        if (5 !== \count(array_unique([$credentialId, $issuerId, $subjectId, $achievementId, $statusListUrl]))) {
            throw new InvalidArgumentException('Credential, issuer, subject, achievement and status list identifiers must be distinct.');
        }
        if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) || !preg_match('/\A[0-9a-f]{64}\z/D', $salt)) {
            throw new InvalidArgumentException('A valid recipient email and a persistent random 32-byte hex salt are required.');
        }
        if ($statusIndex < 0 || $statusIndex >= OpenBadge3StatusList::SIZE) {
            throw new InvalidArgumentException('Invalid credential status index.');
        }
        if (null !== $validUntil && $validUntil->getTimestamp() <= $validFrom->getTimestamp()) {
            throw new InvalidArgumentException('Credential expiry must follow its start date.');
        }
        $issuerName = self::text($issuerName);
        $achievementName = self::text($achievementName);
        $credential = [
            '@context' => self::CONTEXT,
            'id' => $credentialId,
            'type' => ['VerifiableCredential', 'OpenBadgeCredential'],
            'name' => $achievementName,
            'issuer' => ['id' => $issuerId, 'type' => ['Profile'], 'name' => $issuerName],
            'validFrom' => self::date($validFrom),
            'credentialSubject' => [
                'id' => $subjectId,
                'type' => ['AchievementSubject'],
                'identifier' => [[
                    'type' => 'IdentityObject',
                    'hashed' => true,
                    'identityType' => 'emailAddress',
                    'identityHash' => 'sha256$'.hash('sha256', $recipientEmail.$salt),
                    'salt' => $salt,
                ]],
                'achievement' => [
                    'id' => $achievementId,
                    'type' => ['Achievement'],
                    'name' => $achievementName,
                    'description' => self::text($description),
                    'criteria' => ['narrative' => self::text($criteria)],
                    'image' => ['id' => $imageUrl, 'type' => 'Image'],
                ],
            ],
            'credentialStatus' => [
                'id' => $statusListUrl.'#'.$statusIndex,
                'type' => 'BitstringStatusListEntry',
                'statusPurpose' => 'revocation',
                'statusListIndex' => (string) $statusIndex,
                'statusListCredential' => $statusListUrl,
            ],
        ];
        if (null !== $validUntil) {
            $credential['validUntil'] = self::date($validUntil);
        }

        return $credential;
    }

    /**
     * Maps the VC 2.0 document to the OB3 VC-JWT payload (not the legacy vc claim).
     */
    public static function jwtPayload(array $credential): array
    {
        if (self::CONTEXT !== ($credential['@context'] ?? null)
            || ['VerifiableCredential', 'OpenBadgeCredential'] !== ($credential['type'] ?? null)
            || isset($credential['proof'])) {
            throw new InvalidArgumentException('Expected an unsigned OB3 VC 2.0 document.');
        }
        foreach (['iss', 'sub', 'jti', 'nbf', 'exp', 'vc', 'iat', 'aud'] as $claim) {
            if (\array_key_exists($claim, $credential)) {
                throw new InvalidArgumentException('Unexpected JWT claim in credential document.');
            }
        }
        foreach ([$credential['id'] ?? null, $credential['issuer']['id'] ?? null, $credential['credentialSubject']['id'] ?? null] as $id) {
            if (!\is_string($id)) {
                throw new InvalidArgumentException('A credential, issuer and subject identifier are required.');
            }
            self::assertHttpsId($id);
        }
        $payload = $credential + [
            'iss' => $credential['issuer']['id'],
            'sub' => $credential['credentialSubject']['id'],
            'jti' => $credential['id'],
            'nbf' => self::timestamp($credential['validFrom'] ?? null),
        ];
        if (\array_key_exists('validUntil', $credential)) {
            $payload['exp'] = self::timestamp($credential['validUntil']);
            if ($payload['exp'] <= $payload['nbf']) {
                throw new InvalidArgumentException('Credential expiry must follow its start date.');
            }
        }

        return $payload;
    }

    public static function assertHttpsId(string $url): void
    {
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !\is_array($parts)
            || 'https' !== ($parts['scheme'] ?? '') || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f\\\]/', $url)) {
            throw new InvalidArgumentException('A stable HTTPS identifier without credentials or fragment is required.');
        }
    }

    private static function timestamp(mixed $value): int
    {
        if (!\is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $value)) {
            throw new InvalidArgumentException('Expected a UTC date with second precision.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
        if (false === $date || self::date($date) !== $value) {
            throw new InvalidArgumentException('Invalid credential date.');
        }

        return $date->getTimestamp();
    }

    private static function date(DateTimeInterface $date): string
    {
        return DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function text(string $value): string
    {
        $value = trim(strip_tags($value));
        if ('' === $value || \strlen($value) > 32768 || !preg_match('//u', $value) || str_contains($value, "\0")) {
            throw new InvalidArgumentException('Required credential text is missing or invalid.');
        }

        return $value;
    }
}
