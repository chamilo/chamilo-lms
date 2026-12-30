<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Enrollment;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;

use const ENT_QUOTES;

/**
 * Whether a user has been subscribed to a course, and what to tell about it (nothing when empty).
 */
#[Exclude]
final readonly class CourseSubscriptionResult
{
    public function __construct(
        public bool $done,
        public string $message = '',
    ) {}

    /**
     * Shows the message in the next page.
     */
    public function addFlash(FlashBagInterface $flashBag): void
    {
        if ('' !== $this->message) {
            // The page shows the flash messages as HTML.
            $flashBag->add($this->done ? 'info' : 'warning', htmlentities($this->message, ENT_QUOTES));
        }
    }
}
