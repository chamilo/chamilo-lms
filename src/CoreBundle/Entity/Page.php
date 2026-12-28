<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity;

use ApiPlatform\Doctrine\Orm\Filter\BooleanFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Chamilo\CoreBundle\State\PageCreationProcessor;
use Chamilo\CoreBundle\Traits\TimestampableTypedEntity;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    operations: [
        new Get(security: "is_granted('PUBLIC_ACCESS')", cacheHeaders: ['max_age' => 60, 'shared_max_age' => 60]),
        new Put(security: 'is_granted(\'ROLE_ADMIN\')'),
        new Patch(security: 'is_granted(\'ROLE_ADMIN\')'), new Delete(security: 'is_granted(\'ROLE_ADMIN\')'),
        new GetCollection(security: "is_granted('PUBLIC_ACCESS')", cacheHeaders: ['max_age' => 60, 'shared_max_age' => 60]),
        new Post(security: 'is_granted(\'ROLE_ADMIN\')', processor: PageCreationProcessor::class),
    ],
    normalizationContext: [
        'groups' => ['page:read', 'timestampable_created:read', 'timestampable_updated:read', 'adminblock:read'],
    ],
    denormalizationContext: [
        'groups' => ['page:write'],
    ]
)]
#[ORM\Table(name: 'page')]
#[ORM\Entity]
#[ApiFilter(
    filterClass: SearchFilter::class,
    properties: [
        'locale' => 'exact',
        'url' => 'exact',
        'category' => 'exact',
        'category.title' => 'partial',
        'slug' => 'exact',
    ]
)]
#[ApiFilter(filterClass: OrderFilter::class, properties: ['title'])]
#[ApiFilter(BooleanFilter::class, properties: ['enabled'])]
class Page
{
    use TimestampableTypedEntity;

    #[ORM\Column(name: 'id', type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue]
    protected ?int $id = null;

    #[Assert\NotBlank]
    #[Groups(['page:read', 'page:write'])]
    #[ORM\Column(name: 'title', type: 'string', length: 255)]
    protected string $title;

    #[Groups(['page:read', 'page:write', 'adminblock:read'])]
    #[Assert\NotBlank]
    #[ORM\Column(name: 'content', type: 'text')]
    protected string $content;

    #[Groups(['page:read', 'page:write'])]
    #[Gedmo\Slug(fields: ['title'], updatable: true, unique: true)]
    #[ORM\Column(name: 'slug', type: 'string', length: 255)]
    protected string $slug;

    #[Groups(['page:read', 'page:write'])]
    #[ORM\Column(name: 'enabled', type: 'boolean', nullable: false)]
    protected bool $enabled;

    #[Groups(['page:read', 'page:write'])]
    #[Gedmo\SortablePosition]
    #[ORM\Column(name: 'position', type: 'integer')]
    protected int $position;

    #[Groups(['page:read', 'page:write'])]
    #[ORM\Column(name: 'locale', type: 'string', length: 10)]
    protected string $locale;

    /**
     * Never client-writable (not in page:write): PageCreationProcessor forces it to the caller's
     * current access URL on creation, and it cannot be changed afterward -- a client-supplied
     * value here would let an admin of one tenant plant content under another tenant's portal.
     * No NotNull assertion: API Platform validates before the processor sets the value.
     */
    #[Groups(['page:read'])]
    #[ORM\ManyToOne(targetEntity: AccessUrl::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'access_url_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    protected AccessUrl $url;

    /**
     * Never client-writable (not in page:write): PageCreationProcessor forces it to the current
     * user on creation. No NotNull assertion, as for $url.
     */
    #[Groups(['page:read'])]
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'creator_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    protected User $creator;

    #[Groups(['page:read', 'page:write', 'adminblock:read'])]
    #[Gedmo\SortableGroup]
    #[ORM\ManyToOne(targetEntity: PageCategory::class, inversedBy: 'pages')]
    #[ORM\JoinColumn(name: 'category_id', referencedColumnName: 'id', onDelete: 'SET NULL')]
    protected ?PageCategory $category = null;

    public function __construct()
    {
        $this->enabled = false;
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getContent(): string
    {
        return $this->content;
    }

    public function setContent(string $content): self
    {
        $this->content = $content;

        return $this;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): self
    {
        $this->slug = $slug;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): self
    {
        $this->locale = $locale;

        return $this;
    }

    public function getUrl(): AccessUrl
    {
        return $this->url;
    }

    public function setUrl(AccessUrl $url): self
    {
        $this->url = $url;

        return $this;
    }

    public function getCreator(): User
    {
        return $this->creator;
    }

    public function setCreator(User $creator): self
    {
        $this->creator = $creator;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): self
    {
        $this->position = $position;

        return $this;
    }

    public function getCategory(): ?PageCategory
    {
        return $this->category;
    }

    public function setCategory(PageCategory $category): self
    {
        $this->category = $category;

        return $this;
    }
}
