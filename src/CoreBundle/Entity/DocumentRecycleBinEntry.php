<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use Chamilo\CoreBundle\Repository\DocumentRecycleBinEntryRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A course document moved out of the documents tool until it is restored or purged.
 */
#[ORM\Table(name: 'document_recycle_bin')]
#[ORM\Index(name: 'idx_doc_recycle_context', columns: ['course_id', 'restored_at'])]
#[ORM\Index(name: 'idx_doc_recycle_node', columns: ['resource_node_id', 'restored_at'])]
#[ORM\Index(name: 'idx_doc_recycle_deleted', columns: ['deleted_at'])]
#[ORM\Entity(repositoryClass: DocumentRecycleBinEntryRepository::class)]
class DocumentRecycleBinEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'document_id', type: 'integer')]
    private int $documentId;

    #[ORM\Column(name: 'resource_node_id', type: 'integer')]
    private int $resourceNodeId;

    #[ORM\Column(name: 'course_id', type: 'integer')]
    private int $courseId;

    #[ORM\Column(name: 'session_id', type: 'integer', nullable: true)]
    private ?int $sessionId = null;

    #[ORM\Column(name: 'group_id', type: 'integer', nullable: true)]
    private ?int $groupId = null;

    #[ORM\Column(name: 'parent_resource_node_id', type: 'integer', nullable: true)]
    private ?int $parentResourceNodeId = null;

    #[ORM\Column(name: 'title', type: 'text')]
    private string $title = '';

    #[ORM\Column(name: 'filetype', type: 'string', length: 15)]
    private string $filetype = 'file';

    /**
     * Resource links hidden when the document was deleted.
     *
     * @var list<int>
     */
    #[ORM\Column(name: 'link_ids', type: 'json')]
    private array $linkIds = [];

    /**
     * Document resource nodes included in this deletion, root first.
     *
     * @var list<int>
     */
    #[ORM\Column(name: 'node_ids', type: 'json')]
    private array $nodeIds = [];

    /**
     * True when every link of the document in the course was archived.
     */
    #[ORM\Column(name: 'course_wide', type: 'boolean', options: ['default' => false])]
    private bool $courseWide = false;

    #[ORM\Column(name: 'deleted_by', type: 'integer')]
    private int $deletedBy;

    #[ORM\Column(name: 'deleted_at', type: 'datetime_immutable')]
    private DateTimeImmutable $deletedAt;

    #[ORM\Column(name: 'restored_by', type: 'integer', nullable: true)]
    private ?int $restoredBy = null;

    #[ORM\Column(name: 'restored_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $restoredAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDocumentId(): int
    {
        return $this->documentId;
    }

    public function setDocumentId(int $documentId): self
    {
        $this->documentId = $documentId;

        return $this;
    }

    public function getResourceNodeId(): int
    {
        return $this->resourceNodeId;
    }

    public function setResourceNodeId(int $resourceNodeId): self
    {
        $this->resourceNodeId = $resourceNodeId;

        return $this;
    }

    public function getCourseId(): int
    {
        return $this->courseId;
    }

    public function setCourseId(int $courseId): self
    {
        $this->courseId = $courseId;

        return $this;
    }

    public function getSessionId(): ?int
    {
        return $this->sessionId;
    }

    public function setSessionId(?int $sessionId): self
    {
        $this->sessionId = $sessionId;

        return $this;
    }

    public function getGroupId(): ?int
    {
        return $this->groupId;
    }

    public function setGroupId(?int $groupId): self
    {
        $this->groupId = $groupId;

        return $this;
    }

    public function getParentResourceNodeId(): ?int
    {
        return $this->parentResourceNodeId;
    }

    public function setParentResourceNodeId(?int $parentResourceNodeId): self
    {
        $this->parentResourceNodeId = $parentResourceNodeId;

        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getFiletype(): string
    {
        return $this->filetype;
    }

    public function setFiletype(string $filetype): self
    {
        $this->filetype = $filetype;

        return $this;
    }

    /**
     * @return list<int>
     */
    public function getLinkIds(): array
    {
        return self::positiveIds($this->linkIds);
    }

    /**
     * @param list<int> $linkIds
     */
    public function setLinkIds(array $linkIds): self
    {
        $this->linkIds = self::positiveIds($linkIds);

        return $this;
    }

    /**
     * @return list<int>
     */
    public function getNodeIds(): array
    {
        return self::positiveIds($this->nodeIds);
    }

    /**
     * @param list<int> $nodeIds
     */
    public function setNodeIds(array $nodeIds): self
    {
        $this->nodeIds = self::positiveIds($nodeIds);

        return $this;
    }

    public function isCourseWide(): bool
    {
        return $this->courseWide;
    }

    public function setCourseWide(bool $courseWide): self
    {
        $this->courseWide = $courseWide;

        return $this;
    }

    public function getDeletedBy(): int
    {
        return $this->deletedBy;
    }

    public function setDeletedBy(int $deletedBy): self
    {
        $this->deletedBy = $deletedBy;

        return $this;
    }

    public function getDeletedAt(): DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(DateTimeImmutable $deletedAt): self
    {
        $this->deletedAt = $deletedAt;

        return $this;
    }

    public function getRestoredBy(): ?int
    {
        return $this->restoredBy;
    }

    public function setRestoredBy(?int $restoredBy): self
    {
        $this->restoredBy = $restoredBy;

        return $this;
    }

    public function getRestoredAt(): ?DateTimeImmutable
    {
        return $this->restoredAt;
    }

    public function setRestoredAt(?DateTimeImmutable $restoredAt): self
    {
        $this->restoredAt = $restoredAt;

        return $this;
    }

    /**
     * @param list<mixed> $ids
     *
     * @return list<int>
     */
    private static function positiveIds(array $ids): array
    {
        $clean = [];
        foreach ($ids as $id) {
            if (\is_int($id) || (\is_string($id) && ctype_digit($id))) {
                $value = (int) $id;
                if ($value > 0) {
                    $clean[$value] = $value;
                }
            }
        }

        return array_values($clean);
    }
}
