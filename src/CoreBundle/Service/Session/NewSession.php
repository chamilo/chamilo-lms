<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Session;

use Chamilo\CoreBundle\Entity\Session;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The session to create.
 */
#[Exclude]
final readonly class NewSession
{
    /**
     * The dates are texts like "2030-01-31 08:00", with or without seconds, in the time zone of the current user. Those
     * that are empty are not set, except the ones of the coaches: they depend on the settings of the platform.
     *
     * @param int|null             $duration    days that each user has from his first access, in place of the dates
     * @param bool                 $renumber    true to add a number to the title when another session has it
     * @param array<int, int>      $coachIds    general coaches
     * @param int                  $adminId     administrator of the session; 0 for the current user
     * @param int                  $visibility  Session::READ_ONLY, VISIBLE or INVISIBLE, after the end of the session
     * @param array<string, mixed> $extraFields values of the extra fields, by "extra_" and their variable
     */
    public function __construct(
        public string $title,
        public ?string $startDate = null,
        public ?string $endDate = null,
        public ?string $displayStartDate = null,
        public ?string $displayEndDate = null,
        public ?string $coachStartDate = null,
        public ?string $coachEndDate = null,
        public ?int $duration = null,
        public bool $renumber = false,
        public array $coachIds = [],
        public int $adminId = 0,
        public int $categoryId = 0,
        public int $visibility = Session::READ_ONLY,
        public int $status = Session::STATUS_UNKNOWN,
        public ?string $description = null,
        public bool $showDescription = false,
        public bool $sendSubscriptionNotification = false,
        public bool $notifyBoss = false,
        public ?int $parentId = null,
        public int $daysToReinscription = 0,
        public bool $lastRepetition = false,
        public int $daysToNewRepetition = 0,
        public int $validityInDays = 0,
        public array $extraFields = [],
    ) {}
}
