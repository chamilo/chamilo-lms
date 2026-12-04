<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'student_success_learner_notice')]
#[ORM\UniqueConstraint(name: 'uniq_ssln_context', columns: ['user_id', 'course_id', 'access_url_id'])]
#[ORM\Index(name: 'idx_ssln_course', columns: ['course_id'])]
#[ORM\Index(name: 'idx_ssln_url', columns: ['access_url_id'])]
class StudentSuccessLearnerNotice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: Course::class)]
    #[ORM\JoinColumn(name: 'course_id', nullable: false, onDelete: 'CASCADE')]
    private Course $course;

    #[ORM\ManyToOne(targetEntity: AccessUrl::class)]
    #[ORM\JoinColumn(name: 'access_url_id', nullable: false, onDelete: 'CASCADE')]
    private AccessUrl $accessUrl;

    #[ORM\Column(type: 'string', length: 64)]
    private string $noticeVersion;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $acceptedAt;

    public function getId(): ?int
    {
        return $this->id;
    }
}
