<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** Public verification keys survive routine signing key rotation. */
#[ORM\Entity]
#[ORM\Table(name: 'open_badge3_signing_key')]
#[ORM\Index(name: 'idx_ob3_key_portal', columns: ['portal_id'])]
class OpenBadge3SigningKey
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $fingerprint;

    #[ORM\Column(name: 'portal_id', type: 'integer')]
    private int $portalId;

    #[ORM\Column(name: 'public_jwk', type: 'json')]
    private array $publicJwk;

    #[ORM\Column(name: 'registered_at', type: 'datetime_immutable')]
    private DateTimeImmutable $registeredAt;

    public function __construct(OpenBadge3Issuer $issuer, DateTimeImmutable $registeredAt)
    {
        $this->portalId = $issuer->getPortalId();
        $this->publicJwk = $issuer->getPublicJwk();
        $this->fingerprint = OpenBadge3Issuer::fingerprint($this->publicJwk);
        $this->registeredAt = $registeredAt;
    }

    public function getPortalId(): int
    {
        return $this->portalId;
    }

    public function getPublicJwk(): array
    {
        return $this->publicJwk;
    }
}
