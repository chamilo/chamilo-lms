<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** One durable delivery claim for each announcement and enrollment. */
#[ORM\Entity]
#[ORM\Table(name: 'relative_scheduled_announcement_delivery')]
#[ORM\UniqueConstraint(name: 'uniq_relative_announcement_subscription', columns: ['announcement_id', 'subscription_id'])]
class RelativeScheduledAnnouncementDelivery
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: RelativeScheduledAnnouncement::class)]
    #[ORM\JoinColumn(name: 'announcement_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    protected RelativeScheduledAnnouncement $announcement;

    #[ORM\ManyToOne(targetEntity: SessionRelUser::class)]
    #[ORM\JoinColumn(name: 'subscription_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    protected SessionRelUser $subscription;

    #[ORM\Column(type: 'string', length: 16)]
    protected string $status;

    #[ORM\Column(name: 'attempted_at', type: 'datetime_immutable')]
    protected DateTimeImmutable $attemptedAt;
}
