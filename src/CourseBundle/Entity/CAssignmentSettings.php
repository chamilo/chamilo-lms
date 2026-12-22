<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CourseBundle\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Symfony\Action\NotFoundAction;
use Chamilo\CourseBundle\Repository\CAssignmentSettingsRepository;
use DateTime;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Stringable;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Table(name: 'c_student_publication_assignment')]
#[ORM\Entity(repositoryClass: CAssignmentSettingsRepository::class)]
#[ApiResource(
    shortName: 'CStudentPublicationAssignment',
    operations: [
        new Get(
            controller: NotFoundAction::class,
            output: false,
            read: false,
        ),
    ],
)]
class CAssignmentSettings implements Stringable
{
    #[ORM\Column(name: 'iid', type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue]
    protected ?int $iid = null;

    #[ORM\Column(name: 'expires_on', type: 'datetime', nullable: true)]
    #[Groups(['assignment:write', 'assignment:read'])]
    protected ?DateTime $expiresOn = null;

    #[ORM\Column(name: 'ends_on', type: 'datetime', nullable: true)]
    #[Groups(['assignment:write', 'assignment:read'])]
    #[Assert\GreaterThanOrEqual(propertyPath: 'expiresOn')]
    protected ?DateTime $endsOn = null;

    #[ORM\Column(name: 'add_to_calendar', type: 'integer', nullable: false)]
    #[Groups(['assignment:item:get'])]
    protected int $eventCalendarId = 0;

    #[ORM\Column(name: 'enable_qualification', type: 'boolean', nullable: false)]
    protected bool $enableQualification;

    #[ORM\OneToOne(inversedBy: 'assignment', targetEntity: CAssignment::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'publication_id', referencedColumnName: 'iid', onDelete: 'CASCADE')]
    protected CAssignment $publication;

    #[ORM\Column(name: 'allow_multiple_files', type: 'boolean', options: ['default' => false])]
    #[Groups(['assignment:read'])]
    private bool $allowMultipleFiles = false;

    #[ORM\Column(name: 'max_submissions', type: 'integer', options: ['default' => 0])]
    #[Groups(['assignment:read'])]
    #[Assert\Range(min: 0, max: 1000)]
    private int $maxSubmissions = 0;

    public function getAllowMultipleFiles(): bool
    {
        return $this->allowMultipleFiles;
    }

    public function setAllowMultipleFiles(bool $allowMultipleFiles): self
    {
        $this->allowMultipleFiles = $allowMultipleFiles;

        return $this;
    }

    public function getMaxSubmissions(): int
    {
        return $this->maxSubmissions;
    }

    public function setMaxSubmissions(int $maxSubmissions): self
    {
        if ($maxSubmissions < 0 || $maxSubmissions > 1000) {
            throw new InvalidArgumentException('The submission limit must be between 0 and 1000.');
        }
        $this->maxSubmissions = $maxSubmissions;

        return $this;
    }

    public function __toString(): string
    {
        return (string) $this->getIid();
    }

    public function getIid(): ?int
    {
        return $this->iid;
    }

    public function getExpiresOn(): ?DateTime
    {
        return $this->expiresOn;
    }

    public function setExpiresOn(?DateTime $expiresOn): self
    {
        $this->expiresOn = $expiresOn;

        return $this;
    }

    public function getEndsOn(): ?DateTime
    {
        return $this->endsOn;
    }

    public function setEndsOn(?DateTime $endsOn): self
    {
        $this->endsOn = $endsOn;

        return $this;
    }

    public function getEventCalendarId(): int
    {
        return $this->eventCalendarId;
    }

    public function setEventCalendarId(int $eventCalendarId): self
    {
        $this->eventCalendarId = $eventCalendarId;

        return $this;
    }

    public function getEnableQualification(): bool
    {
        return $this->enableQualification;
    }

    public function setEnableQualification(bool $enableQualification): self
    {
        $this->enableQualification = $enableQualification;

        return $this;
    }

    public function getPublication(): CAssignment
    {
        return $this->publication;
    }

    public function setPublication(CAssignment $publication): self
    {
        $this->publication = $publication;

        $qualification = $this->publication->getQualification();

        $this->enableQualification = !empty($qualification);

        return $this;
    }

    /*
     * public function getResourceIdentifier(): int
     * {
     * return $this->getIid();
     * }
     * public function getResourceName(): string
     * {
     * return (string) $this->getIid();
     * }
     * public function setResourceName(string $name): self
     * {
     * //return $this->setTitle($name);
     * }*/
}
