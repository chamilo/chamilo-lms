<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use Chamilo\CoreBundle\Component\Badge\OpenBadge3StatusList;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use RuntimeException;

use const JSON_THROW_ON_ERROR;

/** Signed academic snapshot; deliberately not cascade-linked to mutable academic records. */
#[ORM\Entity]
#[ORM\Table(name: 'open_badge3_issued_credential')]
#[ORM\UniqueConstraint(name: 'uniq_ob3_assignment', columns: ['issuer_id', 'assignment_id'])]
#[ORM\UniqueConstraint(name: 'uniq_ob3_status', columns: ['issuer_id', 'status_index'])]
#[ORM\UniqueConstraint(name: 'uniq_ob3_academic_scope', columns: ['issuer_id', 'owner_uuid', 'source_skill_id', 'source_course_id', 'source_session_id'])]
#[ORM\Index(name: 'idx_ob3_achievement', columns: ['issuer_id', 'achievement_key'])]
#[ORM\Index(name: 'idx_ob3_owner', columns: ['issuer_id', 'owner_id'])]
class OpenBadge3IssuedCredential
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $token;

    #[ORM\ManyToOne(targetEntity: OpenBadge3Issuer::class)]
    #[ORM\JoinColumn(name: 'issuer_id', referencedColumnName: 'portal_id', nullable: false, onDelete: 'RESTRICT')]
    private OpenBadge3Issuer $issuer;

    #[ORM\Column(name: 'assignment_id', type: 'integer')]
    private int $assignmentId;

    #[ORM\Column(name: 'owner_id', type: 'integer')]
    private int $ownerId;

    #[ORM\Column(name: 'owner_uuid', length: 36)]
    private string $ownerUuid;

    #[ORM\Column(name: 'status_index', type: 'integer')]
    private int $statusIndex;

    #[ORM\Column(type: 'text')]
    private string $jwt;

    #[ORM\Column(name: 'achievement_key', length: 64)]
    private string $achievementKey;

    #[ORM\Column(type: 'json')]
    private array $achievement;

    #[ORM\Column(name: 'image_base64', type: 'text')]
    private string $imageBase64;

    #[ORM\Column(name: 'issued_at', type: 'datetime_immutable')]
    private DateTimeImmutable $issuedAt;

    #[ORM\Column(name: 'revoked_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $revokedAt = null;

    // Null identifies a historical pilot record whose academic scope was not stored.
    #[ORM\Column(name: 'source_skill_id', type: 'integer', nullable: true)]
    private ?int $sourceSkillId = null;

    #[ORM\Column(name: 'source_course_id', type: 'integer', nullable: true)]
    private ?int $sourceCourseId = null;

    #[ORM\Column(name: 'source_session_id', type: 'integer', nullable: true)]
    private ?int $sourceSessionId = null;

    public function __construct(string $token, OpenBadge3Issuer $issuer, int $assignmentId, int $ownerId, string $ownerUuid, int $statusIndex, string $jwt, string $achievementKey, array $achievement, string $png, DateTimeImmutable $issuedAt, ?int $sourceSkillId = null, ?int $sourceCourseId = null, ?int $sourceSessionId = null)
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $token) || !preg_match('/\A[a-f0-9]{64}\z/D', $achievementKey)
            || $assignmentId < 1 || $ownerId < 1 || $statusIndex < 0 || $statusIndex >= OpenBadge3StatusList::SIZE
            || !preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/D', $jwt) || \strlen($jwt) > 262144
            || '' === $png || \strlen($png) > 4194304) {
            throw new InvalidArgumentException('Invalid credential record.');
        }
        if ((null === $sourceSkillId && (null !== $sourceCourseId || null !== $sourceSessionId))
            || (null !== $sourceSkillId && ($sourceSkillId < 1 || null === $sourceCourseId || $sourceCourseId < 0 || null === $sourceSessionId || $sourceSessionId < 0))) {
            throw new InvalidArgumentException('Invalid academic scope.');
        }
        $this->sourceSkillId = $sourceSkillId;
        $this->sourceCourseId = $sourceCourseId;
        $this->sourceSessionId = $sourceSessionId;
        $this->token = $token;
        $this->issuer = $issuer;
        $this->assignmentId = $assignmentId;
        $this->ownerId = $ownerId;
        $this->ownerUuid = $ownerUuid;
        $this->statusIndex = $statusIndex;
        $this->jwt = $jwt;
        $this->achievementKey = $achievementKey;
        $this->achievement = $achievement;
        $this->imageBase64 = base64_encode($png);
        $this->issuedAt = $issuedAt;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function getIssuer(): OpenBadge3Issuer
    {
        return $this->issuer;
    }

    public function getAssignmentId(): int
    {
        return $this->assignmentId;
    }

    public function getOwnerId(): int
    {
        return $this->ownerId;
    }

    public function belongsTo(User $user): bool
    {
        return $this->ownerId === $user->getId() && $this->ownerUuid === (string) $user->getUuid();
    }

    public function matchesAcademicScope(int $skillId, int $courseId, int $sessionId): bool
    {
        if (null !== $this->sourceSkillId) {
            return $skillId === $this->sourceSkillId && $courseId === $this->sourceCourseId && $sessionId === $this->sourceSessionId;
        }
        // Historical achievement keys commit to the original skill ID and public snapshot,
        // not the course/session. Conservatively block that skill across all contexts.
        $name = $this->achievement['name'] ?? null;
        $description = $this->achievement['description'] ?? null;
        $criteria = $this->achievement['criteria']['narrative'] ?? null;
        if (!\is_string($name) || !\is_string($description) || !\is_string($criteria)) {
            throw new RuntimeException('Historical achievement requires manual review.');
        }
        $candidate = hash('sha256', json_encode([$skillId, $name, $description, $criteria, hash('sha256', $this->getImage())], JSON_THROW_ON_ERROR));

        return hash_equals($this->achievementKey, $candidate);
    }

    public function getStatusIndex(): int
    {
        return $this->statusIndex;
    }

    public function getJwt(): string
    {
        return $this->jwt;
    }

    public function getDownloadFilename(string $format): string
    {
        if (!\in_array($format, ['jwt', 'png'], true)) {
            throw new InvalidArgumentException('Unsupported credential download format.');
        }
        // Restrict the ASCII filename to safe characters and use the immutable achievement title.
        $title = strtolower((string) ($this->achievement['name'] ?? ''));
        $slug = trim(substr((string) preg_replace('/[^a-z0-9]+/', '-', $title), 0, 72), '-');
        if ('' === $slug) {
            $slug = 'credential';
        }

        return 'open-badge3-'.$slug.'-'.$this->assignmentId.'-'.substr($this->token, 0, 12).'.'.$format;
    }

    public function getImage(): string
    {
        $image = base64_decode($this->imageBase64, true);
        if (false === $image) {
            throw new InvalidArgumentException('Invalid stored badge image.');
        }

        return $image;
    }

    public function getRevokedAt(): ?DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function revoke(DateTimeImmutable $now): void
    {
        $this->revokedAt ??= $now;
    }
}
