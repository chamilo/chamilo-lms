<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity;

use Chamilo\CoreBundle\Repository\SessionSubscriptionRequestRepository;
use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A learner's request to be subscribed to a session, decided by their student boss and/or an administrator.
 * A learner may have several requests for one session over time, but only one pending.
 */
#[ORM\Table(name: 'session_subscription_request')]
#[ORM\Index(columns: ['session_id', 'status'], name: 'idx_ssr_session_status')]
#[ORM\Index(columns: ['user_id', 'status'], name: 'idx_ssr_user_status')]
#[ORM\Entity(repositoryClass: SessionSubscriptionRequestRepository::class)]
class SessionSubscriptionRequest
{
    public const int PENDING_BOSS = 1;
    public const int PENDING_ADMIN = 2;
    public const int REJECTED_BOSS = 3;
    public const int REJECTED_ADMIN = 4;
    public const int APPROVED = 5;
    public const int CANCELLED = 6;

    public const array PENDING = [self::PENDING_BOSS, self::PENDING_ADMIN];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: Session::class)]
    #[ORM\JoinColumn(name: 'session_id', nullable: false, onDelete: 'CASCADE')]
    private Session $session;

    #[ORM\ManyToOne(targetEntity: AccessUrl::class)]
    #[ORM\JoinColumn(name: 'access_url_id', nullable: false, onDelete: 'CASCADE')]
    private AccessUrl $accessUrl;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $status;

    #[ORM\Column(name: 'requested_at', type: Types::DATETIME_MUTABLE)]
    private DateTime $requestedAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'boss_decided_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $bossDecidedBy = null;

    #[ORM\Column(name: 'boss_decided_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?DateTime $bossDecidedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'admin_decided_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $adminDecidedBy = null;

    #[ORM\Column(name: 'admin_decided_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?DateTime $adminDecidedAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $reason = null;

    #[ORM\Column(name: 'terms_accepted_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?DateTime $termsAcceptedAt = null;

    #[ORM\Column(name: 'terms_snapshot', type: Types::TEXT, nullable: true)]
    private ?string $termsSnapshot = null;

    #[ORM\Column(name: 'link_expires_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?DateTime $linkExpiresAt = null;

    public function __construct(User $user, Session $session, AccessUrl $accessUrl, int $status)
    {
        $this->user = $user;
        $this->session = $session;
        $this->accessUrl = $accessUrl;
        $this->status = $status;
        $this->requestedAt = self::now();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getSession(): Session
    {
        return $this->session;
    }

    public function getAccessUrl(): AccessUrl
    {
        return $this->accessUrl;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return \in_array($this->status, self::PENDING, true);
    }

    public function getRequestedAt(): DateTime
    {
        return $this->requestedAt;
    }

    public function getBossDecidedBy(): ?User
    {
        return $this->bossDecidedBy;
    }

    public function getBossDecidedAt(): ?DateTime
    {
        return $this->bossDecidedAt;
    }

    public function getAdminDecidedBy(): ?User
    {
        return $this->adminDecidedBy;
    }

    public function getAdminDecidedAt(): ?DateTime
    {
        return $this->adminDecidedAt;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getTermsAcceptedAt(): ?DateTime
    {
        return $this->termsAcceptedAt;
    }

    public function getTermsSnapshot(): ?string
    {
        return $this->termsSnapshot;
    }

    public function getLinkExpiresAt(): ?DateTime
    {
        return $this->linkExpiresAt;
    }

    public function setLinkExpiresAt(?DateTime $linkExpiresAt): self
    {
        $this->linkExpiresAt = $linkExpiresAt;

        return $this;
    }

    public function acceptTerms(string $terms): self
    {
        $this->termsSnapshot = $terms;
        $this->termsAcceptedAt = self::now();

        return $this;
    }

    public function decideAsBoss(User $boss, bool $approve, ?string $reason = null): self
    {
        $this->bossDecidedBy = $boss;
        $this->bossDecidedAt = self::now();
        $this->status = $approve ? self::PENDING_ADMIN : self::REJECTED_BOSS;
        $this->reason = $reason;
        $this->linkExpiresAt = null;

        return $this;
    }

    public function decideAsAdmin(User $admin, bool $approve, ?string $reason = null): self
    {
        $this->adminDecidedBy = $admin;
        $this->adminDecidedAt = self::now();
        $this->status = $approve ? self::APPROVED : self::REJECTED_ADMIN;
        $this->reason = $reason;
        $this->linkExpiresAt = null;

        return $this;
    }

    public function cancel(): self
    {
        $this->status = self::CANCELLED;
        $this->linkExpiresAt = null;

        return $this;
    }

    private static function now(): DateTime
    {
        return new DateTime('now', new DateTimeZone('UTC'));
    }
}
