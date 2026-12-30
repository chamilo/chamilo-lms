<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Chamilo\CoreBundle\Repository\SessionCategoryRepository;
use DateTime;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Stringable;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    operations: [
        new Get(security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_SESSION_MANAGER') or is_granted('VIEW', object)"),
        new Put(security: "is_granted('ROLE_ADMIN')"),
        new Patch(security: "is_granted('ROLE_ADMIN')"),
        new Delete(security: "is_granted('ROLE_ADMIN')"),
        new GetCollection(security: "is_granted('ROLE_ADMIN') or is_granted('ROLE_SESSION_MANAGER')"),
        new Post(security: "is_granted('ROLE_ADMIN')"),
    ],
    security: "is_granted('ROLE_USER')",
    denormalizationContext: ['groups' => ['session_category:write']],
    normalizationContext: ['groups' => ['session_category:read']],
)]
#[ORM\Table(name: 'session_category')]
#[ORM\Entity(repositoryClass: SessionCategoryRepository::class)]
class SessionCategory implements Stringable
{
    #[Groups(['session_category:read', 'session_rel_user:read', 'user_subscriptions:sessions'])]
    #[ORM\Column(name: 'id', type: 'integer', nullable: false)]
    #[ORM\Id]
    #[ORM\GeneratedValue]
    protected ?int $id = null;
    #[ORM\ManyToOne(targetEntity: AccessUrl::class, inversedBy: 'sessionCategories', cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'access_url_id', referencedColumnName: 'id')]
    protected AccessUrl $url;
    #[ORM\OneToMany(targetEntity: Session::class, mappedBy: 'category')]
    protected Collection $sessions;
    #[Groups([
        'session_category:read', 'session_category:write', 'session:read', 'session_rel_user:read',
        'user_subscriptions:sessions',
    ])]
    #[Assert\NotBlank]
    #[ORM\Column(name: 'title', type: 'text', nullable: false, unique: false)]
    protected string $title;
    #[ORM\Column(name: 'date_start', type: 'date', nullable: true, unique: false)]
    protected ?DateTime $dateStart = null;
    #[ORM\Column(name: 'date_end', type: 'date', nullable: true, unique: false)]
    protected ?DateTime $dateEnd = null;

    public function __construct()
    {
        $this->sessions = new ArrayCollection();
    }

    public function __toString(): string
    {
        return $this->title;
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

    /**
     * Get id.
     *
     * @return int
     */
    public function getId()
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

    /**
     * Get dateStart.
     *
     * @return DateTime
     */
    public function getDateStart()
    {
        return $this->dateStart;
    }

    public function setDateStart(DateTime $dateStart): self
    {
        $this->dateStart = $dateStart;

        return $this;
    }

    /**
     * Get dateEnd.
     *
     * @return DateTime
     */
    public function getDateEnd()
    {
        return $this->dateEnd;
    }

    public function setDateEnd(?DateTime $dateEnd): self
    {
        $this->dateEnd = $dateEnd;

        return $this;
    }
}
