<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity;

use DateTime;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Gedmo\Timestampable\Traits\TimestampableEntity;
use Stringable;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Vich\UploaderBundle\FileAbstraction\ReplacingFile;
use Vich\UploaderBundle\Mapping\Attribute as Vich;

#[Vich\Uploadable]
#[ORM\Table(name: 'asset')]
#[ORM\Entity]
class Asset implements Stringable
{
    use TimestampableEntity;

    public const string SCORM = 'scorm';
    public const string WATERMARK = 'watermark';
    // public const CSS = 'css';
    public const string EXTRA_FIELD = 'ef';
    public const string COURSE_CATEGORY = 'course_category';
    public const string SKILL = 'skill';
    public const string EXERCISE_ATTEMPT = 'exercise_attempt';
    public const string EXERCISE_FEEDBACK = 'exercise_feedback';
    public const string SYSTEM_TEMPLATE = 'system_template';
    public const string TEMPLATE = 'template';
    public const string SESSION = 'session';
    public const string LINK = 'link';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    protected Uuid $id;

    #[Assert\NotBlank]
    #[ORM\Column(type: 'text')]
    protected ?string $title = null;

    #[Assert\NotBlank]
    #[Assert\Choice(choices: [
        self::SCORM, self::WATERMARK, self::EXTRA_FIELD, self::COURSE_CATEGORY, self::SKILL,
    ], message: 'Choose a valid category.')]
    #[ORM\Column(type: 'string', length: 255)]
    protected ?string $category = null;

    #[Vich\UploadableField(
        mapping: 'assets',
        fileNameProperty: 'title',
        size: 'size',
        mimeType: 'mimeType',
        originalName: 'originalName',
        dimensions: 'dimensions'
    )]
    #[Assert\NotNull]
    protected ?File $file = null;

    #[ORM\Column(type: 'boolean')]
    protected bool $compressed;

    #[Groups(['resource_file:read', 'resource_node:read', 'document:read'])]
    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $mimeType = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $originalName = null;

    #[Groups(['resource_file:read', 'resource_node:read', 'document:read'])]
    #[ORM\Column(type: 'simple_array', nullable: true)]
    protected ?array $dimensions;

    #[ORM\Column(type: 'integer')]
    protected ?int $size = null;

    #[ORM\Column(name: 'crop', type: 'string', length: 255, nullable: true)]
    protected ?string $crop = null;

    #[ORM\Column(type: 'json', nullable: true)]
    protected ?array $metadata;

    #[ORM\Column(name: 'description', type: 'text', nullable: true)]
    protected ?string $description = null;

    /**
     * @var DateTime
     */
    #[Gedmo\Timestampable(on: 'update')]
    #[ORM\Column(type: 'datetime')]
    protected $updatedAt;

    public function __construct()
    {
        $this->id = Uuid::v4();
        $this->metadata = [];
        $this->dimensions = [];
        $this->size = 0;
        $this->compressed = false;
        $this->crop = '';
    }

    /**
     * File handles injected by Vich are request-local and cannot be serialized
     * when an authenticated user references an asset through a session.
     */
    public function __serialize(): array
    {
        $data = array_intersect_key(get_object_vars($this), get_class_vars(self::class));
        unset($data['file']);

        return $data;
    }

    public function __unserialize(array $data): void
    {
        $properties = get_class_vars(self::class);
        foreach ($data as $property => $value) {
            if (!\is_string($property)) {
                continue;
            }
            // Accept the protected property names from previously serialized assets.
            if (str_starts_with($property, "\0*\0")) {
                $property = substr($property, 3);
            }
            if ('file' !== $property && \array_key_exists($property, $properties)) {
                $this->{$property} = $value;
            }
        }
    }

    public function __toString(): string
    {
        return $this->getOriginalName();
    }

    public function getOriginalName(): string
    {
        return (string) $this->originalName;
    }

    public function setOriginalName(?string $originalName): self
    {
        $this->originalName = $originalName;

        return $this;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getFileUrl(): string
    {
        return $this->getFolder().'/'.$this->getOriginalName();
    }

    public function getFolder(): string
    {
        return $this->category.'/'.$this->getOriginalName();
    }

    public function isImage(): bool
    {
        $mimeType = $this->getMimeType();

        return str_contains($mimeType, 'image');
    }

    public function getMimeType(): ?string
    {
        return $this->mimeType;
    }

    public function setMimeType(?string $mimeType): self
    {
        $this->mimeType = $mimeType;

        return $this;
    }

    public function isVideo(): bool
    {
        $mimeType = $this->getMimeType();

        return str_contains($mimeType, 'video');
    }

    public function getCrop(): ?string
    {
        return $this->crop;
    }

    public function setCrop(string $crop): self
    {
        $this->crop = $crop;

        return $this;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function setSize(?int $size): self
    {
        $this->size = $size;

        return $this;
    }

    public function getWidth(): int
    {
        $data = $this->getDimensions();
        if ([] !== $data) {
            // $data = explode(',', $data);

            return (int) $data[0];
        }

        return 0;
    }

    public function getDimensions(): ?array
    {
        return $this->dimensions;
    }

    public function setDimensions(?array $dimensions): self
    {
        $this->dimensions = $dimensions;

        return $this;
    }

    public function getHeight(): int
    {
        $data = $this->getDimensions();

        if ([] !== $data) {
            // $data = explode(',', $data);

            return (int) $data[1];
        }

        return 0;
    }

    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    public function setMetadata(array $metadata): self
    {
        $this->metadata = $metadata;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function getFile(): ?File
    {
        return $this->file;
    }

    public function setFile(File|UploadedFile|null $file = null): self
    {
        $this->file = $file;

        // It is required that at least one field changes if you are using doctrine
        // otherwise the event listeners won't be called and the file is lost.
        // Only for a new file: VichUploader also calls this method with the stored file (a plain File)
        // each time the entity is loaded.
        if ($file instanceof UploadedFile || $file instanceof ReplacingFile) {
            // Not a DateTimeImmutable: this column type would save it without converting it to UTC.
            $updatedAt = new DateTime();
            // Doctrine ignores a date that is the same to the second, and the file would be lost.
            if ($this->updatedAt?->getTimestamp() === $updatedAt->getTimestamp()) {
                $updatedAt->modify('+1 second');
            }
            $this->updatedAt = $updatedAt;
        }

        return $this;
    }

    public function hasFile(): bool
    {
        return null !== $this->file;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    public function setCategory(string $category): self
    {
        $this->category = $category;

        return $this;
    }

    public function getCompressed(): bool
    {
        return $this->compressed;
    }

    public function setCompressed(bool $compressed): self
    {
        $this->compressed = $compressed;

        return $this;
    }
}
