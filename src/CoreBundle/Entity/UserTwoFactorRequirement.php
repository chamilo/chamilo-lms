<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Maps the table that TwoFactorPolicy and TwoFactorCredentials use through DBAL, so that a schema built from
 * the entities (fresh install, CI) has it. Access URL 0 is an explicit global re-enrolment requirement, so the
 * column has no foreign key to access_url.
 */
#[ORM\Table(name: 'user_two_factor_requirement')]
#[ORM\Entity]
class UserTwoFactorRequirement
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Id]
    #[ORM\Column(name: 'access_url_id', type: 'integer')]
    private int $accessUrlId;

    #[ORM\Column(name: 'required_since', type: 'bigint')]
    private int|string $requiredSince;

    public function __construct(User $user, int $accessUrlId, int $requiredSince)
    {
        $this->user = $user;
        $this->accessUrlId = $accessUrlId;
        $this->requiredSince = $requiredSince;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getAccessUrlId(): int
    {
        return $this->accessUrlId;
    }

    public function getRequiredSince(): int
    {
        return (int) $this->requiredSince;
    }
}
