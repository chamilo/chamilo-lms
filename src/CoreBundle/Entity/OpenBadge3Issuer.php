<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use Chamilo\CoreBundle\Component\Badge\OpenBadge3Credential;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;

/** Durable portal identity. Private signing material is never stored in this entity. */
#[ORM\Entity]
#[ORM\Table(name: 'open_badge3_issuer')]
#[ORM\UniqueConstraint(name: 'uniq_ob3_origin', columns: ['origin'])]
#[ORM\UniqueConstraint(name: 'uniq_ob3_key', columns: ['key_fingerprint'])]
class OpenBadge3Issuer
{
    #[ORM\Id]
    #[ORM\Column(name: 'portal_id', type: 'integer')]
    private int $portalId;

    #[ORM\Column(length: 255)]
    private string $origin;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(name: 'key_fingerprint', length: 64)]
    private string $keyFingerprint;

    #[ORM\Column(name: 'public_jwk', type: 'json')]
    private array $publicJwk;

    #[ORM\Column(name: 'status_jwt', type: 'text')]
    private string $statusJwt = '';

    #[ORM\Column(name: 'status_valid_until', type: 'datetime_immutable')]
    private DateTimeImmutable $statusValidUntil;

    public function __construct(int $portalId, string $origin, string $name, array $publicJwk)
    {
        self::assertOrigin($origin);
        if ($portalId < 1 || '' === trim($name) || \strlen($name) > 255 || $name !== strip_tags($name)
            || array_diff(array_keys($publicJwk), ['kty', 'use', 'alg', 'kid', 'n', 'e'])
            || 'RSA' !== ($publicJwk['kty'] ?? null) || 'RS256' !== ($publicJwk['alg'] ?? null)
            || !\is_string($publicJwk['n'] ?? null) || !\is_string($publicJwk['e'] ?? null)
            || !preg_match('/\A[A-Za-z0-9_-]+\z/D', $publicJwk['n']) || !preg_match('/\A[A-Za-z0-9_-]+\z/D', $publicJwk['e'])
            || self::keyIdFor($origin, $publicJwk) !== ($publicJwk['kid'] ?? null)) {
            throw new InvalidArgumentException('Invalid Open Badges issuer configuration.');
        }
        $this->portalId = $portalId;
        $this->origin = $origin;
        $this->name = trim($name);
        $this->keyFingerprint = self::fingerprint($publicJwk);
        $this->publicJwk = $publicJwk;
        $this->statusValidUntil = new DateTimeImmutable('@0');
    }

    public static function assertOrigin(string $origin): void
    {
        OpenBadge3Credential::assertHttpsId($origin);
        $parts = parse_url($origin);
        if (\strlen($origin) > 255 || isset($parts['path']) || isset($parts['query']) || strtolower($origin) !== $origin) {
            throw new InvalidArgumentException('A canonical HTTPS portal origin without a path is required.');
        }
    }

    public static function fingerprint(array $jwk): string
    {
        return hash('sha256', $jwk['n'].'.'.$jwk['e']);
    }

    public static function keyIdFor(string $origin, array $jwk): string
    {
        return $origin.'/.well-known/open-badges/keys/'.self::fingerprint($jwk);
    }

    public function getPortalId(): int
    {
        return $this->portalId;
    }

    public function getOrigin(): string
    {
        return $this->origin;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getIssuerId(): string
    {
        return $this->origin.'/.well-known/open-badges/issuer';
    }

    public function getStatusId(): string
    {
        return $this->origin.'/.well-known/open-badges/status/1';
    }

    public function getPublicJwk(): array
    {
        return $this->publicJwk;
    }

    public function getKeyId(): string
    {
        return $this->publicJwk['kid'];
    }

    public function rotatePublicKey(array $publicJwk): void
    {
        $candidate = new self($this->portalId, $this->origin, $this->name, $publicJwk);
        $this->publicJwk = $candidate->publicJwk;
        $this->keyFingerprint = $candidate->keyFingerprint;
    }

    public function getStatusValidUntil(): DateTimeImmutable
    {
        return $this->statusValidUntil;
    }

    public function getStatusJwt(): string
    {
        return $this->statusJwt;
    }

    public function hasFreshStatus(DateTimeImmutable $now): bool
    {
        return '' !== $this->statusJwt && $this->statusValidUntil > $now;
    }

    public function replaceStatus(string $jwt, DateTimeImmutable $validUntil): void
    {
        $this->statusJwt = $jwt;
        $this->statusValidUntil = $validUntil;
    }
}
