<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'short_url')]
#[ORM\UniqueConstraint(name: 'uniq_short_url_code', columns: ['code'])]
#[ORM\Index(name: 'idx_short_url_portal', columns: ['access_url_id'])]
class ShortUrl
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 32)]
    private string $code;

    #[ORM\Column(name: 'original_link', type: 'text')]
    private string $originalLink;

    #[ORM\ManyToOne(targetEntity: AccessUrl::class)]
    #[ORM\JoinColumn(name: 'access_url_id', nullable: false, onDelete: 'CASCADE')]
    private AccessUrl $accessUrl;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'accessed_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $accessedAt = null;

    public function __construct(AccessUrl $accessUrl, string $originalLink, DateTimeImmutable $createdAt, ?DateTimeImmutable $expiresAt)
    {
        $this->accessUrl = $accessUrl;
        $this->originalLink = $originalLink;
        $this->code = bin2hex(random_bytes(16));
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getOriginalLink(): string
    {
        return $this->originalLink;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): ?DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isExpired(DateTimeImmutable $now): bool
    {
        return null !== $this->expiresAt && $this->expiresAt <= $now;
    }

    public function getAccessedAt(): ?DateTimeImmutable
    {
        return $this->accessedAt;
    }

    public function markAccessed(DateTimeImmutable $now): void
    {
        $this->accessedAt = $now;
    }
}
