<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Chamilo\CoreBundle\Repository\BranchRepository;
use Chamilo\CoreBundle\State\BranchStateProcessor;
use DateTime;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Branch.
 */
#[ApiResource(
    shortName: 'Branch',
    operations: [
        new GetCollection(
            security: "is_granted('IS_AUTHENTICATED_FULLY')",
            normalizationContext: ['groups' => ['branch:list']],
        ),
        new Get(
            normalizationContext: ['groups' => ['branch:read']],
            security: "is_granted('IS_AUTHENTICATED_FULLY') and is_granted('VIEW', object)",
        ),
        new Post(
            denormalizationContext: ['groups' => ['branch:write']],
            security: "is_granted('ROLE_ADMIN')",
            processor: BranchStateProcessor::class,
        ),
        new Put(
            denormalizationContext: ['groups' => ['branch:write']],
            security: "is_granted('ROLE_ADMIN') and is_granted('EDIT', object)",
            processor: BranchStateProcessor::class,
        ),
        new Patch(
            denormalizationContext: ['groups' => ['branch:write']],
            security: "is_granted('ROLE_ADMIN') and is_granted('EDIT', object)",
            processor: BranchStateProcessor::class,
        ),
        new Delete(
            security: "is_granted('ROLE_ADMIN') and is_granted('DELETE', object)",
        ),
    ],
)]
#[ApiFilter(SearchFilter::class, properties: ['title' => 'partial'])]
#[ORM\Table(name: 'branch')]
#[ORM\Entity(repositoryClass: BranchRepository::class)]
#[Gedmo\Tree(type: 'nested')]
class Branch
{
    /**
     * Any logged-in user reads a branch (title and floor plan) to pick a room. The contact,
     * network and synchronisation data are for administrators only.
     */
    private const string ADMIN_ONLY = "is_granted('ROLE_ADMIN')";

    #[Groups(['branch:list', 'branch:read', 'room:list', 'room:read'])]
    #[ORM\Column(name: 'id', type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AccessUrl::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'access_url_id', referencedColumnName: 'id')]
    protected ?AccessUrl $url = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read'])]
    #[ORM\Column(name: 'unique_id', type: 'string', length: 50, nullable: false, unique: true)]
    protected string $uniqueId;

    #[Groups(['branch:list', 'branch:read', 'branch:write', 'room:list', 'room:read'])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 250)]
    #[ORM\Column(name: 'title', type: 'text')]
    protected string $title;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read', 'branch:write'])]
    #[Assert\Length(max: 2000)]
    #[ORM\Column(name: 'description', type: 'text', nullable: true)]
    protected ?string $description = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read', 'branch:write'])]
    #[Assert\Length(max: 40)]
    #[ORM\Column(name: 'branch_ip', type: 'string', length: 40, nullable: true, unique: false)]
    protected ?string $branchIp = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read', 'branch:write'])]
    #[Assert\Length(max: 255)]
    #[ORM\Column(name: 'coordinates', type: 'string', length: 255, nullable: true)]
    protected ?string $coordinates = null;

    // Uploaded image is associated by the dedicated floor-plan workflow (stage 3).
    // Do not expose this relation for generic branch writes: resource ownership and
    // image type must be verified before attaching it.
    #[ORM\ManyToOne(targetEntity: ResourceNode::class)]
    #[ORM\JoinColumn(name: 'floor_plan_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    protected ?ResourceNode $floorPlan = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read', 'branch:write'])]
    #[ORM\Column(name: 'dwn_speed', type: 'integer', nullable: true, unique: false)]
    protected ?int $dwnSpeed = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read', 'branch:write'])]
    #[ORM\Column(name: 'up_speed', type: 'integer', nullable: true, unique: false)]
    protected ?int $upSpeed = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read', 'branch:write'])]
    #[ORM\Column(name: 'delay', type: 'integer', nullable: true, unique: false)]
    protected ?int $delay = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read', 'branch:write'])]
    #[Assert\Email]
    #[Assert\Length(max: 250)]
    #[ORM\Column(name: 'admin_mail', type: 'string', length: 255, nullable: true, unique: false)]
    protected ?string $adminMail = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read', 'branch:write'])]
    #[Assert\Length(max: 250)]
    #[ORM\Column(name: 'admin_name', type: 'string', length: 255, nullable: true, unique: false)]
    protected ?string $adminName = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read', 'branch:write'])]
    #[Assert\Length(max: 40)]
    #[Assert\Regex(pattern: '/^[\d\s\+\-\(\)\.]*$/', message: 'Only digits, spaces, +, -, (, ), and . are allowed.')]
    #[ORM\Column(name: 'admin_phone', type: 'string', length: 255, nullable: true, unique: false)]
    protected ?string $adminPhone = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read'])]
    #[ORM\Column(name: 'last_sync_trans_id', type: 'integer', nullable: true, unique: false)]
    protected ?int $lastSyncTransId = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read'])]
    #[ORM\Column(name: 'last_sync_trans_date', type: 'datetime', nullable: true, unique: false)]
    protected ?DateTime $lastSyncTransDate = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read'])]
    #[ORM\Column(name: 'last_sync_type', type: 'string', length: 20, nullable: true, unique: false)]
    protected ?string $lastSyncType = null;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read'])]
    #[ORM\Column(name: 'ssl_pub_key', type: 'string', length: 255, nullable: true, unique: false)]
    protected ?string $sslPubKey;

    #[ApiProperty(security: self::ADMIN_ONLY)]
    #[Groups(['branch:read'])]
    #[ORM\Column(name: 'branch_type', type: 'string', length: 255, nullable: true, unique: false)]
    protected ?string $branchType = null;

    #[Gedmo\TreeLeft]
    #[ORM\Column(name: 'lft', type: 'integer', nullable: true, unique: false)]
    protected ?int $lft = null;

    #[Gedmo\TreeRight]
    #[ORM\Column(name: 'rgt', type: 'integer', nullable: true, unique: false)]
    protected ?int $rgt = null;

    #[Gedmo\TreeLevel]
    #[ORM\Column(name: 'lvl', type: 'integer', nullable: true, unique: false)]
    protected ?int $lvl = null;

    #[Gedmo\TreeRoot]
    #[ORM\Column(name: 'root', type: 'integer', nullable: true, unique: false)]
    protected ?int $root = null;

    #[Groups(['branch:read', 'branch:write'])]
    #[Gedmo\TreeParent]
    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'children')]
    #[ORM\JoinColumn(name: 'parent_id', referencedColumnName: 'id', onDelete: 'SET NULL')]
    protected ?Branch $parent = null;

    /**
     * @var Branch[]|Collection
     */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent')]
    #[ORM\OrderBy(['lft' => 'ASC'])]
    protected Collection $children;

    public function __construct()
    {
        $this->children = new ArrayCollection();
        $this->uniqueId = sha1(uniqid());
        $this->sslPubKey = sha1(uniqid());
        $this->description = '';
        // $this->lastSyncTransDate = new \DateTime();
    }

    /**
     * Get id.
     *
     * @return int
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     * Get title.
     *
     * @return string
     */
    public function getTitle()
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getBranchIp(): ?string
    {
        return $this->branchIp;
    }

    public function setBranchIp(?string $branchIp): self
    {
        $this->branchIp = $branchIp;

        return $this;
    }

    #[Assert\Callback]
    public function validateCoordinates(ExecutionContextInterface $context): void
    {
        if (null === $this->coordinates || '' === trim($this->coordinates)) {
            return;
        }

        if (1 !== preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/', $this->coordinates, $matches)
            || (float) $matches[1] < -90 || (float) $matches[1] > 90
            || (float) $matches[2] < -180 || (float) $matches[2] > 180) {
            $context->buildViolation('Coordinates must be a valid latitude and longitude pair.')
                ->atPath('coordinates')
                ->addViolation()
            ;
        }
    }

    public function getCoordinates(): ?string
    {
        return $this->coordinates;
    }

    public function setCoordinates(?string $coordinates): self
    {
        $this->coordinates = $coordinates;

        return $this;
    }

    #[Groups(['branch:read'])]
    public function getFloorPlanId(): ?int
    {
        return $this->floorPlan?->getId();
    }

    public function getFloorPlan(): ?ResourceNode
    {
        return $this->floorPlan;
    }

    public function setFloorPlan(?ResourceNode $floorPlan): self
    {
        $this->floorPlan = $floorPlan;

        return $this;
    }

    public function getDwnSpeed(): ?int
    {
        return $this->dwnSpeed;
    }

    public function setDwnSpeed(?int $dwnSpeed): self
    {
        $this->dwnSpeed = $dwnSpeed;

        return $this;
    }

    public function getUpSpeed(): ?int
    {
        return $this->upSpeed;
    }

    public function setUpSpeed(?int $upSpeed): self
    {
        $this->upSpeed = $upSpeed;

        return $this;
    }

    public function getDelay(): ?int
    {
        return $this->delay;
    }

    public function setDelay(?int $delay): self
    {
        $this->delay = $delay;

        return $this;
    }

    public function getAdminMail(): ?string
    {
        return $this->adminMail;
    }

    public function setAdminMail(?string $adminMail): self
    {
        $this->adminMail = $adminMail;

        return $this;
    }

    public function getAdminName(): ?string
    {
        return $this->adminName;
    }

    public function setAdminName(?string $adminName): self
    {
        $this->adminName = $adminName;

        return $this;
    }

    public function getAdminPhone(): ?string
    {
        return $this->adminPhone;
    }

    public function setAdminPhone(?string $adminPhone): self
    {
        $this->adminPhone = $adminPhone;

        return $this;
    }

    /**
     * Get lastSyncTransId.
     *
     * @return int
     */
    public function getLastSyncTransId()
    {
        return $this->lastSyncTransId;
    }

    /**
     * Set lastSyncTransId.
     *
     * @return Branch
     */
    public function setLastSyncTransId(?int $lastSyncTransId)
    {
        $this->lastSyncTransId = $lastSyncTransId;

        return $this;
    }

    /**
     * Get sslPubKey.
     *
     * @return string
     */
    public function getSslPubKey()
    {
        return $this->sslPubKey;
    }

    /**
     * Set sslPubKey.
     *
     * @return Branch
     */
    public function setSslPubKey(?string $sslPubKey)
    {
        $this->sslPubKey = $sslPubKey;

        return $this;
    }

    /**
     * Get sslPubKey.
     *
     * @return string
     */
    public function getBranchType()
    {
        return $this->branchType;
    }

    /**
     * Set sslPubKey.
     *
     * @return Branch
     */
    public function setBranchType(?string $branchType)
    {
        $this->branchType = $branchType;

        return $this;
    }

    /**
     * Get lastSyncTransDate.
     *
     * @return DateTime
     */
    public function getLastSyncTransDate()
    {
        return $this->lastSyncTransDate;
    }

    /**
     * Set lastSyncTransDate.
     *
     * @return Branch
     */
    public function setLastSyncTransDate(?DateTime $lastSyncTransDate)
    {
        $this->lastSyncTransDate = $lastSyncTransDate;

        return $this;
    }

    /**
     * Get lastSyncType.
     *
     * @return string
     */
    public function getLastSyncType()
    {
        return $this->lastSyncType;
    }

    /**
     * Set lastSyncType.
     *
     * @return Branch
     */
    public function setLastSyncType(?string $lastSyncType)
    {
        $this->lastSyncType = $lastSyncType;

        return $this;
    }

    /**
     * Get lft.
     *
     * @return int
     */
    public function getLft()
    {
        return $this->lft;
    }

    /**
     * Set lft.
     *
     * @return Branch
     */
    public function setLft(int $lft)
    {
        $this->lft = $lft;

        return $this;
    }

    /**
     * Get rgt.
     *
     * @return int
     */
    public function getRgt()
    {
        return $this->rgt;
    }

    /**
     * Set rgt.
     *
     * @return Branch
     */
    public function setRgt(int $rgt)
    {
        $this->rgt = $rgt;

        return $this;
    }

    /**
     * Get lvl.
     *
     * @return int
     */
    public function getLvl()
    {
        return $this->lvl;
    }

    /**
     * Set lvl.
     *
     * @return Branch
     */
    public function setLvl(int $lvl)
    {
        $this->lvl = $lvl;

        return $this;
    }

    /**
     * Get root.
     *
     * @return int
     */
    public function getRoot()
    {
        return $this->root;
    }

    /**
     * Set root.
     *
     * @return Branch
     */
    public function setRoot(int $root)
    {
        $this->root = $root;

        return $this;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function setParent(?self $parent = null): self
    {
        $this->parent = $parent;

        return $this;
    }

    public function getUniqueId(): string
    {
        return $this->uniqueId;
    }

    public function setUniqueId(string $uniqueId): self
    {
        $this->uniqueId = $uniqueId;

        return $this;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setDescription(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function getUrl(): ?AccessUrl
    {
        return $this->url;
    }

    public function setUrl(?AccessUrl $url): self
    {
        $this->url = $url;

        return $this;
    }

    /**
     * @return Branch[]|Collection
     */
    public function getChildren(): array|Collection
    {
        return $this->children;
    }
}
