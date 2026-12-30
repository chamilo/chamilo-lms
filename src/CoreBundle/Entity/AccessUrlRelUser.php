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
use Chamilo\CoreBundle\Traits\UserTrait;
use Doctrine\ORM\Mapping as ORM;
use Stringable;

/**
 * Who a user belongs to is tenant-sensitive data: every operation is confined to the caller's own
 * managed URL subtree by AccessUrlRelUserVoter / AccessUrlRelUserExtension (AccessUrlScopeHelper),
 * matching AccessUrlUsersController, the endpoint the admin UI actually uses to assign users to a URL.
 */
#[ORM\Table(name: 'access_url_rel_user')]
#[ORM\Index(name: 'idx_access_url_rel_user_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_access_url_rel_user_access_url', columns: ['access_url_id'])]
#[ORM\Index(name: 'idx_access_url_rel_user_access_url_user', columns: ['user_id', 'access_url_id'])]
#[ORM\Entity]
#[ApiResource(
    operations: [
        new Get(security: "is_granted('ROLE_GLOBAL_ADMIN') and is_granted('VIEW', object)"),
        new GetCollection(),
        new Post(
            security: "is_granted('ROLE_GLOBAL_ADMIN')",
            securityPostDenormalize: "is_granted('CREATE', object)"
        ),
        new Put(
            security: "is_granted('ROLE_GLOBAL_ADMIN') and is_granted('EDIT', object)",
            securityPostDenormalize: "is_granted('EDIT', object)"
        ),
        new Patch(
            security: "is_granted('ROLE_GLOBAL_ADMIN') and is_granted('EDIT', object)",
            securityPostDenormalize: "is_granted('EDIT', object)"
        ),
        new Delete(security: "is_granted('ROLE_GLOBAL_ADMIN') and is_granted('DELETE', object)"),
    ],
    security: "is_granted('ROLE_GLOBAL_ADMIN')"
)]
class AccessUrlRelUser implements EntityAccessUrlInterface, Stringable
{
    use UserTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'portals')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    protected User $user;

    #[ORM\ManyToOne(targetEntity: AccessUrl::class, cascade: ['persist'], inversedBy: 'users')]
    #[ORM\JoinColumn(name: 'access_url_id', referencedColumnName: 'id')]
    protected ?AccessUrl $url;

    public function __toString(): string
    {
        return (string) $this->id;
    }

    public function getId(): ?int
    {
        return $this->id;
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
}
