<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity;

use Chamilo\CoreBundle\Repository\CommonFileRepository;
use DateTime;
use Doctrine\ORM\Mapping as ORM;

/**
 * A common file: a public file of one access URL, stored in var/upload/assets/common/<URL id>/ and
 * served without any access check at /assets/common/<URL id>/<file name>, so that any content of
 * this URL (templates, announcements, course content, PDF exports) can use it.
 */
#[ORM\Table(name: 'common_file')]
#[ORM\UniqueConstraint(name: 'UNIQ_COMMON_FILE_URL_NAME', columns: ['access_url_id', 'file_name'])]
#[ORM\Entity(repositoryClass: CommonFileRepository::class)]
class CommonFile
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AccessUrl::class)]
    #[ORM\JoinColumn(name: 'access_url_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private AccessUrl $url;

    #[ORM\Column(name: 'title', type: 'string', length: 255)]
    private string $title;

    /**
     * Name of the file in the folder of the URL: also the end of its public address, so it never changes.
     */
    #[ORM\Column(name: 'file_name', type: 'string', length: 190)]
    private string $fileName;

    #[ORM\Column(name: 'mime_type', type: 'string', length: 255)]
    private string $mimeType;

    #[ORM\Column(name: 'size', type: 'integer')]
    private int $size = 0;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'created_by', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $creator = null;

    #[ORM\Column(name: 'created_at', type: 'datetime')]
    private DateTime $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime')]
    private DateTime $updatedAt;

    public function __construct()
    {
        $this->createdAt = new DateTime();
        $this->updatedAt = new DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUrl(): AccessUrl
    {
        return $this->url;
    }

    public function setUrl(AccessUrl $url): static
    {
        $this->url = $url;

        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getFileName(): string
    {
        return $this->fileName;
    }

    public function setFileName(string $fileName): static
    {
        $this->fileName = $fileName;

        return $this;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function setMimeType(string $mimeType): static
    {
        $this->mimeType = $mimeType;

        return $this;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function setSize(int $size): static
    {
        $this->size = $size;

        return $this;
    }

    public function getCreator(): ?User
    {
        return $this->creator;
    }

    public function setCreator(?User $creator): static
    {
        $this->creator = $creator;

        return $this;
    }

    public function getCreatedAt(): DateTime
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(DateTime $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }
}
