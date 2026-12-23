<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use RuntimeException;

/** One immutable revision of a file, or of the texts of a resource. Gedmo audits metadata only, never the content. */
#[Gedmo\Loggable]
#[ORM\Entity]
#[ORM\Table(name: 'resource_history')]
#[ORM\UniqueConstraint(name: 'uniq_resource_history_revision', columns: ['resource_file_id', 'revision'])]
#[ORM\Index(name: 'idx_resource_history_node', columns: ['node_id'])]
class ResourceHistory
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ResourceFile::class)]
    #[ORM\JoinColumn(name: 'resource_file_id', nullable: true, onDelete: 'CASCADE')]
    private ?ResourceFile $file;

    /**
     * Owner of the revisions without a file. Those of a file are removed with that file.
     */
    #[ORM\ManyToOne(targetEntity: ResourceNode::class)]
    #[ORM\JoinColumn(name: 'resource_node_id', nullable: true, onDelete: 'CASCADE')]
    private ?ResourceNode $resourceNode = null;

    #[Gedmo\Versioned]
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $revision;

    #[Gedmo\Versioned]
    #[ORM\Column(length: 64)]
    private string $checksum;

    #[Gedmo\Versioned]
    #[ORM\Column(length: 16)]
    private string $operation;

    #[ORM\Column(name: 'node_id', type: 'integer')]
    private int $nodeId;

    #[ORM\Column(name: 'scope_hash', length: 64)]
    private string $scopeHash;

    #[ORM\Column(name: 'actor_id', type: 'integer', nullable: true)]
    private ?int $actorId;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'text')]
    private string $payload;

    public function __construct(?ResourceFile $file, int $nodeId, ?int $revision, string $scopeHash, string $operation, string $content, ?int $actorId)
    {
        $this->file = $file;
        $this->nodeId = $nodeId;
        $this->revision = $revision;
        $this->scopeHash = $scopeHash;
        $this->operation = $operation;
        $this->actorId = $actorId;
        $this->createdAt = new DateTimeImmutable();
        $this->checksum = hash('sha256', $content);
        // Preserve exact bytes even for legacy documents with invalid UTF-8.
        $this->payload = base64_encode($content);
    }

    /**
     * Revision of the texts stored in the database columns of a resource.
     */
    public static function forTexts(ResourceNode $node, int $revision, string $scopeHash, string $operation, string $content, ?int $actorId): self
    {
        $history = new self(null, (int) $node->getId(), $revision, $scopeHash, $operation, $content, $actorId);
        $history->resourceNode = $node;

        return $history;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRevision(): ?int
    {
        return $this->revision;
    }

    /**
     * Private snapshots are outside the sequence of changes to the live file.
     */
    public function isSnapshotFor(string $scope, string $operation): bool
    {
        return null === $this->revision && $this->operation === $operation && hash_equals($this->scopeHash, $scope);
    }

    public function getChecksum(): string
    {
        return $this->checksum;
    }

    public function read(ResourceFile $file): string
    {
        if (null === $file->getId() || $file->getId() !== $this->file?->getId()
            || $file->getResourceNode()?->getId() !== $this->nodeId) {
            throw new RuntimeException('The revision belongs to another resource.');
        }

        return $this->content();
    }

    public function readTexts(ResourceNode $node): string
    {
        if (null === $node->getId() || $node->getId() !== $this->resourceNode?->getId()) {
            throw new RuntimeException('The revision belongs to another resource.');
        }

        return $this->content();
    }

    private function content(): string
    {
        $content = base64_decode($this->payload, true);
        if (false === $content || !hash_equals($this->checksum, hash('sha256', $content))) {
            throw new RuntimeException('The resource revision failed its integrity check.');
        }

        return $content;
    }
}
