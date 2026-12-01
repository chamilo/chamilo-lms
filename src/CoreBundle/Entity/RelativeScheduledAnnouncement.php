<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** Enrollment-relative schedule metadata; the original announcement holds the content. */
#[ORM\Entity]
#[ORM\Table(name: 'relative_scheduled_announcement')]
class RelativeScheduledAnnouncement
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    protected ?int $id = null;

    #[ORM\OneToOne(targetEntity: ScheduledAnnouncement::class)]
    #[ORM\JoinColumn(name: 'announcement_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    protected ScheduledAnnouncement $announcement;

    #[ORM\ManyToOne(targetEntity: AccessUrl::class)]
    #[ORM\JoinColumn(name: 'access_url_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    protected ?AccessUrl $accessUrl = null;

    #[ORM\Column(name: 'delay_days', type: 'integer')]
    protected int $delayDays;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    protected DateTimeImmutable $createdAt;
}
