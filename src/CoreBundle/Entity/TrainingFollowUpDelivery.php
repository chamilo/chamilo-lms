<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** Last delivery claim for one portal and one session-course enrollment. */
#[ORM\Entity]
#[ORM\Table(name: 'training_follow_up_delivery')]
#[ORM\UniqueConstraint(name: 'uniq_training_follow_up_subscription', columns: ['access_url_id', 'subscription_id'])]
#[ORM\Index(name: 'idx_training_follow_up_subscription', columns: ['subscription_id'])]
class TrainingFollowUpDelivery
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AccessUrl::class)]
    #[ORM\JoinColumn(name: 'access_url_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private AccessUrl $portal;

    #[ORM\ManyToOne(targetEntity: SessionRelCourseRelUser::class)]
    #[ORM\JoinColumn(name: 'subscription_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private SessionRelCourseRelUser $subscription;

    #[ORM\Column(type: 'string', length: 16)]
    private string $status;

    #[ORM\Column(name: 'attempted_at', type: 'datetime_immutable')]
    private DateTimeImmutable $attemptedAt;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $attempts = 0;
}
