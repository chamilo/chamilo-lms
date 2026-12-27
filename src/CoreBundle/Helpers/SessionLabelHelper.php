<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Session;
use DateTimeInterface;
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

    /**
     * The dates of the session in words, in the time zone of the current user.
     *
     * @return array{access: string, display: string, coach: string}
     */
    public function getDates(Session $session, bool $showTime = false): array
    {
        return [
            'access' => $this->getPeriod($session->getAccessStartDate(), $session->getAccessEndDate(), $showTime),
            'display' => $this->getPeriod($session->getDisplayStartDate(), $session->getDisplayEndDate(), $showTime),
            'coach' => $this->getPeriod($session->getCoachAccessStartDate(), $session->getCoachAccessEndDate(), $showTime),
        ];
    }

    private function getPeriod(?DateTimeInterface $start, ?DateTimeInterface $end, bool $showTime): string
    {
        $format = $showTime ? DATE_TIME_FORMAT_LONG_24H : DATE_FORMAT_LONG_NO_DAY;
        [$from, $until] = array_map(
            static function (?DateTimeInterface $date) use ($showTime, $format): string {
                $local = DateTimeHelper::localTime($date, null, null, true, $showTime);

                return empty($local) ? '' : (string) api_format_date($local, $format);
            },
            [$start, $end]
        );

        return match (true) {
            '' !== $from && '' !== $until => \sprintf($this->translator->trans('From %s to %s'), $from, $until),
            '' !== $from => $this->translator->trans('From').' '.$from,
            '' !== $until => $this->translator->trans('Until').' '.$until,
            default => $this->translator->trans('No time limits'),
        };
    }
}
