<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Session;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Translated names of the statuses and visibilities of the sessions.
 */
final class SessionLabelHelper
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * @return array<int, string>
     */
    public function getStatuses(): array
    {
        return [
            Session::STATUS_PLANNED => $this->translator->trans('Planned'),
            Session::STATUS_PROGRESS => $this->translator->trans('In progress'),
            Session::STATUS_FINISHED => $this->translator->trans('Finished'),
            Session::STATUS_CANCELLED => $this->translator->trans('Cancelled'),
        ];
    }

    /**
     * Empty for the default visibility.
     */
    public function getVisibility(Session $session): string
    {
        return match ($session->getVisibility()) {
            Session::READ_ONLY => $this->translator->trans('Read only'),
            Session::VISIBLE => $this->translator->trans('Visible'),
            Session::INVISIBLE => ucfirst($this->translator->trans('invisible')),
            default => '',
        };
    }
}
