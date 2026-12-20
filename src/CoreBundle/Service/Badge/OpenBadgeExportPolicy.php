<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Badge;

use Chamilo\CoreBundle\Component\Badge\OpenBadge1;
use Chamilo\CoreBundle\Component\Badge\OpenBadge2;
use Chamilo\CoreBundle\Component\Badge\OpenBadgePng;
use Chamilo\CoreBundle\Entity\OpenBadge3IssuedCredential;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Entity\OpenBadge3Operation;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final readonly class OpenBadgeExportPolicy
{
    public function __construct(
        private EntityManagerInterface $em
    ) {}

    public function legacyAllowed(SkillRelUser $issue, int $portalId): bool
    {
        return 'available' === $this->legacyState($issue, $portalId);
    }

    public function legacyAssertion(SkillRelUser $issue, int $portalId, int $version): array
    {
        if (!\in_array($version, [1, 2], true) || null === $issue->getSkill() || $portalId !== $issue->getSkill()->getAccessUrlId()) {
            throw new RuntimeException('Invalid badge export scope or version.');
        }
        $state = $this->legacyState($issue, $portalId);
        if ('unavailable' === $state) {
            throw new RuntimeException('The badge requires academic scope review.');
        }
        if ('revoked' === $state) {
            return 1 === $version ? ['revoked' => true] : [
                '@context' => 'https://w3id.org/openbadges/v2',
                'id' => OpenBadge2::assertionUrl($issue),
                'type' => 'Assertion',
                'revoked' => true,
            ];
        }

        return 1 === $version ? OpenBadge1::assertion($issue) : OpenBadge2::assertion($issue);
    }

    public function bakeLegacy(SkillRelUser $issue, int $portalId, int $version): string
    {
        $assertion = $this->legacyAssertion($issue, $portalId, $version);
        if (!empty($assertion['revoked'])) {
            throw new RuntimeException('The badge is no longer available for legacy export.');
        }

        return OpenBadgePng::bake(OpenBadge2::image($issue->getSkill()), $assertion);
    }

    /**
     * The caller must authorize access to the issue. Only the owner receives OB3 links.
     * The original signed credential is never reconstructed from legacy data.
     */
    public function links(SkillRelUser $issue, int $portalId, bool $owner, string $legacyUrl): array
    {
        if (!$this->legacyAllowed($issue, $portalId)) {
            return [];
        }
        $separator = str_contains($legacyUrl, '?') ? '&' : '?';
        $links = ['v1' => $legacyUrl.$separator.'version=1', 'v2' => $legacyUrl.$separator.'version=2'];
        if (!$owner) {
            return $links;
        }
        $issuer = $this->em->find(OpenBadge3Issuer::class, $portalId);
        if (!$issuer instanceof OpenBadge3Issuer) {
            return $links;
        }
        $record = $this->em->getRepository(OpenBadge3IssuedCredential::class)->findOneBy(['issuer' => $issuer, 'assignmentId' => $issue->getId()]);
        if ($record instanceof OpenBadge3IssuedCredential && null === $record->getRevokedAt() && $record->belongsTo($issue->getUser())) {
            // The assignment URL avoids exposing an opaque credential identifier in
            // legacy pages or Gradebook. The download action checks the real owner.
            $base = '/open-badges/exports/'.$issue->getId();
            $links['v3'] = $base.'.png?version=3';
            $links['jwt'] = $base.'.jwt?version=3';
        } elseif (null === $record && (new OpenBadge3SelfServicePolicy($this->em))->enabled($portalId)
            && Skill::STATUS_ENABLED === $issue->getSkill()?->getStatus() && $issue->getSkill()->isAcquirable()
            && ($issue->isManualAssignment() || 1 === $issue->getValidationStatus())) {
            $pending = $this->em->getRepository(OpenBadge3Operation::class)->findOneBy(['portalId' => $portalId, 'action' => ['issue', 'self_issue'], 'target' => (string) $issue->getId(), 'state' => 'pending']);
            if ($pending instanceof OpenBadge3Operation) {
                $links['pendingV3'] = true;
            } else {
                $links['requestV3'] = '/open-badges/requests/'.$issue->getId();
            }
        }

        return $links;
    }

    private function legacyState(SkillRelUser $issue, int $portalId): string
    {
        $skill = $issue->getSkill();
        if (null === $issue->getId() || null === $skill || $portalId !== $skill->getAccessUrlId()) {
            return 'unavailable';
        }
        if (!$issue->isAcquired()) {
            return 'revoked';
        }
        $issuer = $this->em->find(OpenBadge3Issuer::class, $portalId);
        if (!$issuer instanceof OpenBadge3Issuer) {
            return 'available';
        }
        $repo = $this->em->getRepository(OpenBadge3IssuedCredential::class);
        $user = $issue->getUser();
        $skillId = (int) $skill->getId();
        $courseId = $issue->getCourse()?->getId() ?? 0;
        $sessionId = $issue->getSession()?->getId() ?? 0;
        $exact = $repo->findOneBy(['issuer' => $issuer, 'assignmentId' => $issue->getId()]);
        if ($exact instanceof OpenBadge3IssuedCredential) {
            if (null !== $exact->getRevokedAt()) {
                return 'revoked';
            }
            if (!$exact->belongsTo($user) || !$exact->matchesAcademicScope($skillId, $courseId, $sessionId)) {
                return 'unavailable';
            }
        }
        $owner = ['issuer' => $issuer, 'ownerUuid' => (string) $user->getUuid()];
        $scoped = $repo->findOneBy($owner + ['sourceSkillId' => $skillId, 'sourceCourseId' => $courseId, 'sourceSessionId' => $sessionId]);
        if ($scoped instanceof OpenBadge3IssuedCredential && $scoped !== $exact) {
            return null !== $scoped->getRevokedAt() ? 'revoked' : 'unavailable';
        }
        foreach ($repo->findBy($owner + ['sourceSkillId' => null]) as $historical) {
            if ($historical === $exact) {
                continue;
            }
            // Old pilot records lack the immutable academic scope. Do not make a
            // second valid legacy assertion when the historical award matches.
            if ($historical->matchesAcademicScope($skillId, $courseId, $sessionId)) {
                return null !== $historical->getRevokedAt() ? 'revoked' : 'unavailable';
            }
            $oldIssue = $this->em->find(SkillRelUser::class, $historical->getAssignmentId());
            if ($oldIssue instanceof SkillRelUser && $oldIssue->getSkill()?->getId() === $skillId) {
                return null !== $historical->getRevokedAt() ? 'revoked' : 'unavailable';
            }
        }

        return 'available';
    }
}
