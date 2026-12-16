<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Badge;

use Chamilo\CoreBundle\Component\Badge\OpenBadge3Credential;
use Chamilo\CoreBundle\Component\Badge\OpenBadge3Jwt;
use Chamilo\CoreBundle\Component\Badge\OpenBadge3StatusCredential;
use Chamilo\CoreBundle\Component\Badge\OpenBadge3StatusList;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\OpenBadge3IssuedCredential;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Entity\OpenBadge3SigningKey;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AssetRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use OpenSSLAsymmetricKey;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use const FILTER_VALIDATE_EMAIL;
use const IMAGETYPE_PNG;
use const JSON_THROW_ON_ERROR;
use const PHP_SAPI;

/** Explicit operator-only issuer pilot. Web requests cannot access the private key. */
final readonly class OpenBadge3IssuerService
{
    public function __construct(
        private EntityManagerInterface $em,
        private AssetRepository $assets,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {}

    public function portal(int $portalId): AccessUrl
    {
        $portal = $this->em->find(AccessUrl::class, $portalId);
        if (!$portal instanceof AccessUrl || 1 !== $portal->getActive() || $portal->isLoginOnly()) {
            throw new RuntimeException('An active, non-login-only access URL is required.');
        }
        OpenBadge3Issuer::assertOrigin(rtrim($portal->getUrl(), '/'));

        return $portal;
    }

    public function belongsToPortal(User $user, AccessUrl $portal): bool
    {
        return $user->isActive() && User::ANONYMOUS !== $user->getStatus()
            && null !== $this->em->getRepository(AccessUrlRelUser::class)->findOneBy(['user' => $user, 'url' => $portal]);
    }

    public function readKey(#[SensitiveParameter] string $path): OpenSSLAsymmetricKey
    {
        if ('cli' !== PHP_SAPI) {
            throw new RuntimeException('Signing is restricted to the command line.');
        }
        $resolved = realpath($path);
        $project = realpath($this->projectDir);
        if (false === $resolved || false === $project || !str_starts_with($path, '/') || is_link($path)
            || $resolved === $project || str_starts_with($resolved, $project.'/') || !is_file($resolved)
            || 0 !== (fileperms($resolved) & 0077) || filesize($resolved) > 16384) {
            throw new RuntimeException('Use a private regular key file outside the project, with mode 0600.');
        }
        $pem = file_get_contents($resolved);
        $key = false === $pem ? false : openssl_pkey_get_private($pem);
        if (!$key instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException('Unable to load the issuer private key.');
        }
        // Also validates RSA key type and minimum size.
        OpenBadge3Jwt::publicJwk($key, 'https://example.invalid/key');

        return $key;
    }

    public function initialize(int $portalId, string $name, #[SensitiveParameter] OpenSSLAsymmetricKey $key): void
    {
        $portal = $this->portal($portalId);
        $origin = rtrim($portal->getUrl(), '/');
        $jwk = OpenBadge3Jwt::publicJwk($key, $origin.'/key');
        $jwk['kid'] = OpenBadge3Issuer::keyIdFor($origin, $jwk);
        $this->em->wrapInTransaction(function () use ($portalId, $origin, $name, $key, $jwk): void {
            if (null !== $this->em->find(OpenBadge3Issuer::class, $portalId)) {
                throw new RuntimeException('The portal already has an issuer. Do not replace its signing identity.');
            }
            $issuer = new OpenBadge3Issuer($portalId, $origin, $name, $jwk);
            $this->updateStatus($issuer, $key, []);
            $this->em->persist($issuer);
            $this->registerKey($issuer);
        });
    }

    public function issue(int $portalId, int $assignmentId, #[SensitiveParameter] OpenSSLAsymmetricKey $key, ?string $approvalHash = null): OpenBadge3IssuedCredential
    {
        return $this->em->wrapInTransaction(function () use ($portalId, $assignmentId, $key, $approvalHash): OpenBadge3IssuedCredential {
            [$issuer, $portal] = $this->lockedIssuer($portalId, $key);
            $assignment = $this->eligibleAssignment($portal, $assignmentId, true);
            $user = $assignment->getUser();
            $skill = $assignment->getSkill();
            $repo = $this->em->getRepository(OpenBadge3IssuedCredential::class);
            $existing = $repo->findOneBy(['issuer' => $issuer, 'assignmentId' => $assignmentId]);
            if ($existing instanceof OpenBadge3IssuedCredential) {
                if (null !== $existing->getRevokedAt() || !$existing->belongsTo($user)
                    || !$existing->matchesAcademicScope((int) $skill->getId(), $assignment->getCourse()?->getId() ?? 0, $assignment->getSession()?->getId() ?? 0)) {
                    throw new RuntimeException('This assignment has an existing retired credential. Reissuance is not supported in the pilot.');
                }

                return $existing;
            }
            $this->assertNewAcademicAward($issuer, $assignment);
            if (!$issuer->hasFreshStatus(self::now())) {
                throw new RuntimeException('Refresh the signed status list before issuing credentials.');
            }
            if ($repo->count(['issuer' => $issuer]) >= OpenBadge3StatusList::SIZE) {
                throw new RuntimeException('This pilot status list is full. Additional lists are not implemented.');
            }
            // Random indices avoid exposing issuance order in public credentials. The issuer row lock
            // and unique index serialize allocation and prohibit reuse, including revoked credentials.
            $index = null;
            for ($attempt = 0; $attempt < 128; ++$attempt) {
                $candidate = random_int(0, OpenBadge3StatusList::SIZE - 1);
                if (null === $repo->findOneBy(['issuer' => $issuer, 'statusIndex' => $candidate])) {
                    $index = $candidate;

                    break;
                }
            }
            if (null === $index) {
                throw new RuntimeException('No free status index was found.');
            }
            $snapshot = $this->approval($assignment, true);
            if (null !== $approvalHash && !hash_equals($approvalHash, $snapshot['approvalHash'])) {
                throw new RuntimeException('The approved achievement or recipient has changed. Review it again.');
            }
            $png = $snapshot['png'];
            $title = $snapshot['title'];
            $description = $snapshot['description'];
            $criteria = $snapshot['criteria'];
            // Content-address the public achievement snapshot. No recipient identifiers are published.
            $achievementKey = hash('sha256', json_encode([(int) $skill->getId(), $title, $description, $criteria, hash('sha256', $png)], JSON_THROW_ON_ERROR));
            $achievementUrl = $issuer->getOrigin().'/.well-known/open-badges/achievements/'.$achievementKey;
            $token = bin2hex(random_bytes(32));
            $now = self::now();
            $credential = OpenBadge3Credential::build(
                $issuer->getOrigin().'/open-badges/credentials/'.$token.'.jwt',
                $issuer->getIssuerId(),
                $issuer->getName(),
                $issuer->getOrigin().'/open-badges/subjects/'.bin2hex(random_bytes(32)),
                trim($user->getEmail()),
                bin2hex(random_bytes(32)),
                $achievementUrl,
                $title,
                $description,
                $criteria,
                $achievementUrl.'.png',
                $now,
                $issuer->getStatusId(),
                $index,
            );
            $jwt = OpenBadge3Jwt::sign($credential, $key, $issuer->getKeyId());
            $record = new OpenBadge3IssuedCredential($token, $issuer, $assignmentId, (int) $user->getId(), (string) $user->getUuid(), $index, $jwt, $achievementKey, $credential['credentialSubject']['achievement'], $png, $now, (int) $skill->getId(), $assignment->getCourse()?->getId() ?? 0, $assignment->getSession()?->getId() ?? 0);
            $this->em->persist($record);

            return $record;
        });
    }

    /**
     * Called under the issuer lock when issuing or enqueuing; revoked records also count.
     */
    public function assertNewAcademicAward(OpenBadge3Issuer $issuer, SkillRelUser $assignment): void
    {
        $user = $assignment->getUser();
        $skillId = (int) $assignment->getSkill()?->getId();
        $courseId = $assignment->getCourse()?->getId() ?? 0;
        $sessionId = $assignment->getSession()?->getId() ?? 0;
        $repo = $this->em->getRepository(OpenBadge3IssuedCredential::class);
        $owner = ['issuer' => $issuer, 'ownerUuid' => (string) $user->getUuid()];
        if (null !== $repo->findOneBy($owner + ['sourceSkillId' => $skillId, 'sourceCourseId' => $courseId, 'sourceSessionId' => $sessionId])) {
            throw new RuntimeException('An issued or retired credential already exists for this academic award.');
        }
        foreach ($repo->findBy($owner + ['sourceSkillId' => null]) as $historical) {
            if ($historical->matchesAcademicScope($skillId, $courseId, $sessionId)) {
                throw new RuntimeException('A historical credential already exists for this skill.');
            }
        }
        // Also reject a matching live source of a historical record. This is deliberately
        // conservative if an administrator has changed an old assignment since issuance.
        $count = $this->em->createQuery('SELECT COUNT(c.token) FROM '.OpenBadge3IssuedCredential::class.' c JOIN '.SkillRelUser::class.' oldAward WITH oldAward.id = c.assignmentId WHERE c.issuer = :issuer AND c.ownerUuid = :owner AND c.sourceSkillId IS NULL AND IDENTITY(oldAward.skill) = :skill')
            ->setParameter('issuer', $issuer)->setParameter('owner', (string) $user->getUuid())->setParameter('skill', $skillId)->getSingleScalarResult()
        ;
        if ((int) $count > 0) {
            throw new RuntimeException('A historical credential already exists for this skill.');
        }
    }

    public function eligibleAssignment(AccessUrl $portal, int $assignmentId, bool $lock = false): SkillRelUser
    {
        $portalId = $portal->getId();
        $assignment = $this->em->find(SkillRelUser::class, $assignmentId, $lock ? LockMode::PESSIMISTIC_WRITE : null);
        if (!$assignment instanceof SkillRelUser || !$assignment->isAcquired()) {
            throw new RuntimeException('An acquired skill assignment is required.');
        }
        $user = $assignment->getUser();
        $skill = $assignment->getSkill();
        if (!$skill instanceof Skill || Skill::STATUS_ENABLED !== $skill->getStatus() || !$skill->isAcquirable()
            || $skill->getAccessUrlId() !== $portalId || !$this->belongsToPortal($user, $portal)
            || (!$assignment->isManualAssignment() && 1 !== $assignment->getValidationStatus())) {
            throw new RuntimeException('The assignment is not eligible in this portal.');
        }
        if (null !== $assignment->getCourse() && null === $this->em->getRepository(AccessUrlRelCourse::class)->findOneBy(['course' => $assignment->getCourse(), 'url' => $portal])) {
            throw new RuntimeException('The course is not assigned to this portal.');
        }
        if (null !== $assignment->getSession() && null === $this->em->getRepository(AccessUrlRelSession::class)->findOneBy(['session' => $assignment->getSession(), 'url' => $portal])) {
            throw new RuntimeException('The session is not assigned to this portal.');
        }

        return $assignment;
    }

    /**
     * Bind approval to the exact public metadata, image and recipient.
     */
    public function approval(SkillRelUser $assignment, bool $includeImage = false): array
    {
        $skill = $assignment->getSkill();
        $user = $assignment->getUser();
        if (!$skill instanceof Skill || !filter_var(trim($user->getEmail()), FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('A valid achievement and recipient email are required.');
        }
        $png = $this->readImage($skill);
        $snapshot = [
            'assignmentId' => $assignment->getId(),
            'ownerId' => $user->getId(),
            'username' => $user->getUsername(),
            'title' => trim(strip_tags($skill->getTitle())),
            'description' => trim(strip_tags($skill->getDescription())),
            'criteria' => trim(strip_tags((string) $skill->getCriteria())),
            'courseId' => $assignment->getCourse()?->getId(),
            'sessionId' => $assignment->getSession()?->getId(),
        ];
        foreach (['title', 'description', 'criteria'] as $field) {
            if ('' === $snapshot[$field] || \strlen($snapshot[$field]) > 32768 || !preg_match('//u', $snapshot[$field]) || str_contains($snapshot[$field], "\0")) {
                throw new RuntimeException('Required achievement text is missing or invalid.');
            }
        }
        $snapshot['approvalHash'] = hash('sha256', json_encode([$snapshot, (string) $user->getUuid(), trim($user->getEmail()), $skill->getId(), $assignment->getAcquiredSkillAt()->getTimestamp(), $assignment->getArgumentation(), hash('sha256', $png)], JSON_THROW_ON_ERROR));
        if ($includeImage) {
            $snapshot['png'] = $png;
        }

        return $snapshot;
    }

    public function rotate(int $portalId, #[SensitiveParameter] OpenSSLAsymmetricKey $current, #[SensitiveParameter] OpenSSLAsymmetricKey $replacement): void
    {
        $this->em->wrapInTransaction(function () use ($portalId, $current, $replacement): void {
            [$issuer] = $this->lockedIssuer($portalId, $current);
            $jwk = OpenBadge3Jwt::publicJwk($replacement, $issuer->getOrigin().'/key');
            $jwk['kid'] = OpenBadge3Issuer::keyIdFor($issuer->getOrigin(), $jwk);
            if (null !== $this->em->find(OpenBadge3SigningKey::class, OpenBadge3Issuer::fingerprint($jwk))) {
                throw new RuntimeException('This key has already been registered. Use a new dedicated key.');
            }
            $issuer->rotatePublicKey($jwk);
            $this->registerKey($issuer);
            $this->updateStatus($issuer, $replacement, $this->revokedIndices($issuer));
        });
    }

    /**
     * Refresh the signed list and count academic sources requiring human review.
     */
    public function maintain(int $portalId, #[SensitiveParameter] OpenSSLAsymmetricKey $key): int
    {
        return $this->em->wrapInTransaction(function () use ($portalId, $key): int {
            [$issuer] = $this->lockedIssuer($portalId, $key);
            $after = '';
            $total = 0;
            do {
                $rows = $this->em->createQuery('SELECT c.token AS token, c.ownerId AS ownerId, c.ownerUuid AS ownerUuid, c.sourceSkillId AS issuedSkillId, c.sourceCourseId AS issuedCourseId, c.sourceSessionId AS issuedSessionId, s.id AS sourceId, s.status AS sourceStatus, s.validationStatus AS validationStatus, IDENTITY(s.skill) AS skillId, IDENTITY(s.course) AS courseId, IDENTITY(s.session) AS sessionId, u.id AS userId, u.uuid AS userUuid FROM '.OpenBadge3IssuedCredential::class.' c LEFT JOIN '.SkillRelUser::class.' s WITH s.id = c.assignmentId LEFT JOIN s.user u WHERE c.issuer = :issuer AND c.revokedAt IS NULL AND c.token > :after ORDER BY c.token ASC')
                    ->setParameter('issuer', $issuer)->setParameter('after', $after)->setMaxResults(500)->getArrayResult()
                ;
                foreach ($rows as $row) {
                    $after = $row['token'];
                    if (self::sourceRequiresReview($row)) {
                        ++$total;
                    }
                }
            } while (500 === \count($rows));
            $this->updateStatus($issuer, $key, $this->revokedIndices($issuer));

            return $total;
        });
    }

    /**
     * A missing or changed source is evidence for review, not authorization to revoke.
     */
    public static function sourceRequiresReview(array $row): bool
    {
        if (null !== $row['userId'] && !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/iD', (string) $row['userUuid'])) {
            throw new RuntimeException('Unable to read recipient identity safely. Review could not be completed.');
        }

        if (null !== ($row['issuedSkillId'] ?? null)
            && ((int) $row['issuedSkillId'] !== (int) $row['skillId'] || (int) $row['issuedCourseId'] !== (int) $row['courseId'] || (int) $row['issuedSessionId'] !== (int) $row['sessionId'])) {
            return true;
        }

        return null === $row['sourceId'] || SkillRelUser::STATUS_ACQUIRED !== (int) $row['sourceStatus'] || (int) $row['ownerId'] !== (int) $row['userId'] || $row['ownerUuid'] !== (string) $row['userUuid']
            || ((null !== $row['courseId'] || null !== $row['sessionId']) && 1 !== (int) $row['validationStatus']);
    }

    private function registerKey(OpenBadge3Issuer $issuer): void
    {
        if (null !== $this->em->find(OpenBadge3SigningKey::class, OpenBadge3Issuer::fingerprint($issuer->getPublicJwk()))) {
            throw new RuntimeException('This public key already belongs to an issuer.');
        }
        $this->em->persist(new OpenBadge3SigningKey($issuer, self::now()));
    }

    private function revokedIndices(OpenBadge3Issuer $issuer): array
    {
        $indices = $this->em->createQuery('SELECT c.statusIndex FROM '.OpenBadge3IssuedCredential::class.' c WHERE c.issuer = :issuer AND c.revokedAt IS NOT NULL')
            ->setParameter('issuer', $issuer)->getSingleColumnResult()
        ;

        return array_map('intval', $indices);
    }

    public function refresh(int $portalId, #[SensitiveParameter] OpenSSLAsymmetricKey $key, ?string $revokeToken = null): void
    {
        $this->em->wrapInTransaction(function () use ($portalId, $key, $revokeToken): void {
            [$issuer] = $this->lockedIssuer($portalId, $key);
            if (null !== $revokeToken) {
                $record = $this->em->find(OpenBadge3IssuedCredential::class, $revokeToken, LockMode::PESSIMISTIC_WRITE);
                if (!$record instanceof OpenBadge3IssuedCredential || $record->getIssuer()->getPortalId() !== $portalId) {
                    throw new RuntimeException('The credential does not belong to this issuer.');
                }
                $record->revoke(self::now());
                $this->em->flush();
            }
            $this->updateStatus($issuer, $key, $this->revokedIndices($issuer));
        });
    }

    /**
     * @return array{OpenBadge3Issuer, AccessUrl}
     */
    private function lockedIssuer(int $portalId, #[SensitiveParameter] OpenSSLAsymmetricKey $key): array
    {
        $portal = $this->portal($portalId);
        $issuer = $this->em->find(OpenBadge3Issuer::class, $portalId, LockMode::PESSIMISTIC_WRITE);
        if (!$issuer instanceof OpenBadge3Issuer || $issuer->getOrigin() !== rtrim($portal->getUrl(), '/')) {
            throw new RuntimeException('No issuer for this exact registered portal origin.');
        }
        $jwk = OpenBadge3Jwt::publicJwk($key, $issuer->getKeyId());
        if (!hash_equals(OpenBadge3Issuer::fingerprint($issuer->getPublicJwk()), OpenBadge3Issuer::fingerprint($jwk))) {
            throw new RuntimeException('The private key does not match the published issuer key.');
        }

        return [$issuer, $portal];
    }

    private function updateStatus(OpenBadge3Issuer $issuer, #[SensitiveParameter] OpenSSLAsymmetricKey $key, array $revoked): void
    {
        $now = self::now();
        $until = $now->modify('+24 hours');
        $payload = OpenBadge3StatusCredential::build($issuer->getStatusId(), $issuer->getIssuerId(), $now, $until, $revoked);
        $jwt = OpenBadge3StatusCredential::sign($payload, $key, $issuer->getKeyId());
        $issuer->replaceStatus($jwt, $until);
    }

    private function readImage(Skill $skill): string
    {
        $png = $skill->hasAsset()
            ? $this->assets->getAssetContent($skill->getAsset())
            : file_get_contents($this->projectDir.'/public/img/icons/32/badges-default.png');
        if (!\is_string($png) || '' === $png) {
            throw new RuntimeException('The badge image is unavailable. Restore the skill image before issuing a credential.');
        }
        if (\strlen($png) > 4194304) {
            throw new RuntimeException('A valid badge PNG of at most 4 MiB is required.');
        }
        $info = @getimagesizefromstring($png);
        if (false === $info || IMAGETYPE_PNG !== $info[2] || $info[0] < 1 || $info[1] < 1 || $info[0] > 1024 || $info[1] > 1024) {
            throw new RuntimeException('The badge image must be a PNG up to 1024 by 1024 pixels.');
        }
        $image = @imagecreatefromstring($png);
        if (false === $image) {
            throw new RuntimeException('The badge image could not be decoded.');
        }
        // Re-encode pixels only; never publish preexisting badge credentials or other metadata.
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();

        try {
            $ok = imagepng($image);
            $clean = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$ok || !\is_string($clean) || \strlen($clean) > 4194304) {
            throw new RuntimeException('The badge image could not be safely normalized.');
        }

        return $clean;
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
