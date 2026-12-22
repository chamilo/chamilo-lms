<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity;

use Chamilo\CourseBundle\Entity\CDocument;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use LogicException;

/** One analyzed document and its optional, explicitly approved AI revision. */
#[ORM\Entity]
#[ORM\Table(name: 'ai_document_recommendation')]
#[ORM\Index(name: 'idx_ai_doc_rec_scope', columns: ['course_id', 'session_id', 'author_id', 'id'])]
#[ORM\Index(name: 'idx_ai_original_history', columns: ['original_history_id'])]
#[ORM\Index(name: 'idx_ai_proposed_history', columns: ['proposed_history_id'])]
class AiDocumentRecommendation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: CDocument::class)]
    #[ORM\JoinColumn(name: 'document_id', referencedColumnName: 'iid', nullable: false, onDelete: 'CASCADE')]
    private CDocument $document;

    #[ORM\ManyToOne(targetEntity: Course::class)]
    #[ORM\JoinColumn(name: 'course_id', nullable: false, onDelete: 'CASCADE')]
    private Course $course;

    #[ORM\ManyToOne(targetEntity: Session::class)]
    #[ORM\JoinColumn(name: 'session_id', nullable: true, onDelete: 'CASCADE')]
    private ?Session $session;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'author_id', nullable: false, onDelete: 'CASCADE')]
    private User $author;

    #[ORM\Column(length: 32)]
    private string $analysisId;

    #[ORM\Column(length: 32)]
    private string $source;

    #[ORM\Column(length: 255)]
    private string $provider;

    #[ORM\Column(length: 64)]
    private string $originalSha256;

    #[ORM\Column(type: 'integer')]
    private int $resourceFileId;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: 'json')]
    private array $recommendations;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: 'json')]
    private array $selectedRecommendations = [];

    #[ORM\ManyToOne(targetEntity: ResourceHistory::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'original_history_id', nullable: true, onDelete: 'SET NULL')]
    private ?ResourceHistory $originalHistory = null;

    #[ORM\ManyToOne(targetEntity: ResourceHistory::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'proposed_history_id', nullable: true, onDelete: 'SET NULL')]
    private ?ResourceHistory $proposedHistory = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $appliedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $restoredAt = null;

    #[ORM\Version]
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $version = 1;

    /**
     * @param list<string> $recommendations
     */
    public function __construct(CDocument $document, Course $course, ?Session $session, User $author, string $analysisId, string $source, string $provider, int $resourceFileId, string $originalSha256, array $recommendations)
    {
        $this->document = $document;
        $this->course = $course;
        $this->session = $session;
        $this->author = $author;
        $this->analysisId = $analysisId;
        $this->source = $source;
        $this->provider = $provider;
        $this->resourceFileId = $resourceFileId;
        $this->originalSha256 = $originalSha256;
        $this->recommendations = $recommendations;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDocument(): CDocument
    {
        return $this->document;
    }

    public function getCourse(): Course
    {
        return $this->course;
    }

    public function getSession(): ?Session
    {
        return $this->session;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getAnalysisId(): string
    {
        return $this->analysisId;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getOriginalSha256(): string
    {
        return $this->originalSha256;
    }

    public function getResourceFileId(): int
    {
        return $this->resourceFileId;
    }

    public function getRecommendations(): array
    {
        return $this->recommendations;
    }

    public function getSelectedRecommendations(): array
    {
        return $this->selectedRecommendations;
    }

    /**
     * Called after the tool has authorized the record and resolved its current file.
     *
     * @return array{?string, ?string}
     */
    public function readPreview(ResourceFile $file): array
    {
        if (null === $this->originalHistory && null === $this->proposedHistory && null === $this->appliedAt) {
            return [null, null];
        }
        $scope = $this->snapshotScope($file);
        if (!$this->originalHistory?->isSnapshotFor($scope, 'ai_original')
            || !$this->proposedHistory?->isSnapshotFor($scope, 'ai_proposed')
            || !hash_equals($this->originalSha256, $this->originalHistory->getChecksum())) {
            throw new LogicException('Invalid recommendation history.');
        }

        return [$this->originalHistory->read($file), $this->proposedHistory->read($file)];
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getAppliedAt(): ?DateTimeImmutable
    {
        return $this->appliedAt;
    }

    public function getRestoredAt(): ?DateTimeImmutable
    {
        return $this->restoredAt;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getStatus(): string
    {
        return match (true) {
            null !== $this->restoredAt => 'restored',
            null !== $this->appliedAt => 'applied',
            null !== $this->proposedHistory => 'preview',
            default => 'recommended',
        };
    }

    /**
     * @param list<string> $selected
     */
    public function setPreview(ResourceFile $file, string $original, string $proposed, array $selected): void
    {
        if (null !== $this->appliedAt || !hash_equals($this->originalSha256, hash('sha256', $original)) || $original === $proposed) {
            throw new LogicException('The analysis no longer matches this document.');
        }
        $scope = $this->snapshotScope($file);
        $nodeId = (int) $file->getResourceNode()->getId();
        $this->originalHistory ??= new ResourceHistory($file, $nodeId, null, $scope, 'ai_original', $original, null);
        $this->proposedHistory = new ResourceHistory($file, $nodeId, null, $scope, 'ai_proposed', $proposed, $this->author->getId());
        $this->selectedRecommendations = $selected;
    }

    public function markApplied(): void
    {
        if ('preview' !== $this->getStatus()) {
            throw new LogicException('Only a preview can be applied.');
        }
        $this->appliedAt = new DateTimeImmutable();
    }

    public function markRestored(): void
    {
        if ('applied' !== $this->getStatus()) {
            throw new LogicException('Only an applied revision can be restored.');
        }
        $this->restoredAt = new DateTimeImmutable();
    }

    /**
     * Bind private previews to the authorized recommendation, independently of live file revisions.
     * Keep the encoding in sync with the V310 history backfill.
     */
    private function snapshotScope(ResourceFile $file): string
    {
        if (null === $this->id || $file->getId() !== $this->resourceFileId || null === $file->getResourceNode()?->getId()
            || $file->getResourceNode()->getId() !== $this->document->getResourceNode()?->getId()) {
            throw new LogicException('The recommendation belongs to another resource.');
        }

        return hash('sha256', implode(':', [
            'ai-v1', $this->id, $this->course->getId(), $this->session?->getId() ?? 0,
            $this->author->getId(), $this->document->getIid(), $this->resourceFileId,
        ]));
    }
}
