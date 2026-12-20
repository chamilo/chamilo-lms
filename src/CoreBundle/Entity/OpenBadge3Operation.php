<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;

/** Credential request and audit record, without signing material. */
#[ORM\Entity]
#[ORM\Table(name: 'open_badge3_operation')]
#[ORM\Index(name: 'idx_ob3_operation_queue', columns: ['portal_id', 'state', 'requested_at'])]
class OpenBadge3Operation
{
    #[ORM\Id]
    #[ORM\Column(length: 32)]
    private string $id;

    #[ORM\Column(name: 'portal_id', type: 'integer')]
    private int $portalId;

    #[ORM\Column(name: 'actor_id', type: 'integer')]
    private int $actorId;

    #[ORM\Column(name: 'actor_uuid', length: 36)]
    private string $actorUuid;

    #[ORM\Column(length: 10)]
    private string $action;

    #[ORM\Column(length: 64)]
    private string $target;

    #[ORM\Column(name: 'approval_hash', length: 64, nullable: true)]
    private ?string $approvalHash;

    #[ORM\Column(length: 12)]
    private string $state = 'pending';

    #[ORM\Column(name: 'requested_at', type: 'datetime_immutable')]
    private DateTimeImmutable $requestedAt;

    #[ORM\Column(name: 'completed_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $completedAt = null;

    #[ORM\Column(name: 'cancelled_by_id', type: 'integer', nullable: true)]
    private ?int $cancelledById = null;

    #[ORM\Column(name: 'cancelled_by_uuid', length: 36, nullable: true)]
    private ?string $cancelledByUuid = null;

    public function __construct(int $portalId, User $actor, string $action, string $target, ?string $approvalHash, DateTimeImmutable $requestedAt)
    {
        if ($portalId < 1 || (int) $actor->getId() < 1 || !\in_array($action, ['issue', 'self_issue', 'revoke'], true)
            || (\in_array($action, ['issue', 'self_issue'], true) && (!preg_match('/\A[1-9][0-9]{0,9}\z/D', $target) || !preg_match('/\A[a-f0-9]{64}\z/D', $approvalHash ?? '')))
            || ('revoke' === $action && (!preg_match('/\A[a-f0-9]{64}\z/D', $target) || null !== $approvalHash))) {
            throw new InvalidArgumentException('Invalid Open Badges operation.');
        }
        $this->id = bin2hex(random_bytes(16));
        $this->portalId = $portalId;
        $this->actorId = (int) $actor->getId();
        $this->actorUuid = (string) $actor->getUuid();
        $this->action = $action;
        $this->target = $target;
        $this->approvalHash = $approvalHash;
        $this->requestedAt = $requestedAt;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getActorId(): int
    {
        return $this->actorId;
    }

    public function belongsToActor(User $actor): bool
    {
        return $this->actorId === $actor->getId() && $this->actorUuid === (string) $actor->getUuid();
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    public function getApprovalHash(): ?string
    {
        return $this->approvalHash;
    }
}
