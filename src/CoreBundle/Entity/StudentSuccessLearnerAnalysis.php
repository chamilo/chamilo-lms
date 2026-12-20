<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'student_success_learner_analysis')]
#[ORM\Index(name: 'idx_ssla_user_ctx', columns: ['user_id', 'course_id', 'session_id', 'created_at'])]
#[ORM\Index(name: 'idx_ssla_url_created', columns: ['access_url_id', 'created_at'])]
#[ORM\Index(name: 'idx_ssla_course_ctx', columns: ['course_id', 'session_id', 'created_at'])]
#[ORM\Index(name: 'idx_ssla_status', columns: ['status'])]
#[ORM\Index(name: 'idx_ssla_session', columns: ['session_id'])]
class StudentSuccessLearnerAnalysis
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

    #[ORM\ManyToOne(targetEntity: Session::class)]
    #[ORM\JoinColumn(name: 'session_id', nullable: true, onDelete: 'CASCADE')]
    private ?Session $session = null;

    #[ORM\Column(type: 'string', length: 20)]
    private string $status;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $shareAllowed = false;

    #[ORM\Column(type: 'string', length: 50, nullable: true)]
    private ?string $errorCode = null;

    #[ORM\Column(type: 'string', length: 20)]
    private string $audience;

    #[ORM\Column(type: 'string', length: 20)]
    private string $language;

    #[ORM\Column(type: 'string', length: 40)]
    private string $promptVersion;

    #[ORM\Column(type: 'string', length: 50, nullable: true)]
    private ?string $aiProvider = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $aiModel = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $aiRequestId = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $promptTokens = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $completionTokens = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $totalTokens = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $usageEstimated = false;

    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    private ?string $payloadSha256 = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $payloadStats = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $result = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $completedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $deletedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }
}
