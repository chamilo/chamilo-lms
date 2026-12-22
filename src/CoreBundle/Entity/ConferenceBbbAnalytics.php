<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'conference_bbb_analytics')]
#[ORM\UniqueConstraint(name: 'uniq_bbb_analytics_meeting', columns: ['meeting_id'])]
class ConferenceBbbAnalytics
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: ConferenceMeeting::class)]
    #[ORM\JoinColumn(name: 'meeting_id', referencedColumnName: 'id', nullable: false, unique: true, onDelete: 'CASCADE')]
    private ConferenceMeeting $meeting;

    #[ORM\Column(type: 'json')]
    private array $report;

    #[ORM\Column(name: 'imported_at', type: 'datetime_immutable')]
    private DateTimeImmutable $importedAt;

    public function __construct(ConferenceMeeting $meeting, array $report, DateTimeImmutable $importedAt)
    {
        $this->meeting = $meeting;
        $this->replaceReport($report, $importedAt);
    }

    public function replaceReport(array $report, DateTimeImmutable $importedAt): void
    {
        $this->report = $report;
        $this->importedAt = $importedAt;
    }

    public function getReport(): array
    {
        return $this->report;
    }

    public function getImportedAt(): DateTimeImmutable
    {
        return $this->importedAt;
    }
}
