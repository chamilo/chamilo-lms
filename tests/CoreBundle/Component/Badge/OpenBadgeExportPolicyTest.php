<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Entity\OpenBadge3IssuedCredential;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\Badge\OpenBadgeExportPolicy;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class OpenBadgeExportPolicyTest extends TestCase
{
    public function testUnconfiguredIssuerRetainsExplicitV1AndV2Links(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn(null);
        $em->expects(self::never())->method('getRepository');
        $policy = new OpenBadgeExportPolicy($em);
        self::assertSame([
            'v1' => '/download?version=1',
            'v2' => '/download?version=2',
        ], $policy->links($this->issue(), 1, true, '/download'));
    }

    public function testCurrentOwnerReceivesVersionThreeAndNoOpaqueCredentialIdentifier(): void
    {
        $record = $this->record(false);
        $policy = $this->policy($record, $record);
        $links = $policy->links($this->issue(), 1, true, '/download?issue=42');
        self::assertSame('/open-badges/exports/42.png?version=3', $links['v3']);
        self::assertSame('/open-badges/exports/42.jwt?version=3', $links['jwt']);
        self::assertSame('/download?issue=42&version=1', $links['v1']);
        self::assertSame('/download?issue=42&version=2', $links['v2']);
        self::assertArrayNotHasKey('v3', $policy->links($this->issue(), 1, false, '/download'));
    }

    public function testRevokedVersionThreeCannotBeExportedInEarlierFormats(): void
    {
        $record = $this->record(true);
        $policy = $this->policy($record, $record);
        $issue = $this->issue();
        self::assertFalse($policy->legacyAllowed($issue, 1));
        self::assertSame([], $policy->links($issue, 1, true, '/download'));
        self::assertSame(['revoked' => true], $policy->legacyAssertion($issue, 1, 1));
    }

    public function testReassignedAcademicScopeCannotBypassRevocation(): void
    {
        $policy = $this->policy(null, $this->record(true));
        $issue = $this->issue();
        self::assertFalse($policy->legacyAllowed($issue, 1));
        self::assertSame(['revoked' => true], $policy->legacyAssertion($issue, 1, 1));
    }

    public function testAnActiveRecordForAnotherAssignmentDoesNotAuthorizeASecondExport(): void
    {
        $policy = $this->policy(null, $this->record(false));
        self::assertFalse($policy->legacyAllowed($this->issue(), 1));
    }

    public function testCrossPortalAndRemovedAssignmentsAreDeniedBeforeLedgerLookup(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('find');
        $policy = new OpenBadgeExportPolicy($em);
        self::assertFalse($policy->legacyAllowed($this->issue(), 3));
        self::assertFalse($policy->legacyAllowed($this->issue(false), 1));
    }

    private function issue(bool $acquired = true): SkillRelUser
    {
        $skill = $this->createStub(Skill::class);
        $skill->method('getId')->willReturn(7);
        $skill->method('getAccessUrlId')->willReturn(1);
        $user = $this->createStub(User::class);
        $user->method('getUuid')->willReturn(Uuid::fromString('12345678-1234-4321-8123-123456789abc'));
        $issue = $this->createStub(SkillRelUser::class);
        $issue->method('getId')->willReturn(42);
        $issue->method('getSkill')->willReturn($skill);
        $issue->method('getUser')->willReturn($user);
        $issue->method('isAcquired')->willReturn($acquired);
        $issue->method('getCourse')->willReturn(null);
        $issue->method('getSession')->willReturn(null);

        return $issue;
    }

    private function record(bool $revoked): OpenBadge3IssuedCredential
    {
        $record = $this->createStub(OpenBadge3IssuedCredential::class);
        $record->method('getRevokedAt')->willReturn($revoked ? new DateTimeImmutable() : null);
        $record->method('belongsTo')->willReturn(true);
        $record->method('matchesAcademicScope')->willReturn(true);

        return $record;
    }

    private function policy(?OpenBadge3IssuedCredential $exact, ?OpenBadge3IssuedCredential $scoped): OpenBadgeExportPolicy
    {
        $issuer = $this->createStub(OpenBadge3Issuer::class);
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?OpenBadge3IssuedCredential => isset($criteria['assignmentId']) ? $exact : $scoped);
        $repo->method('findBy')->willReturn([]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('find')->willReturn($issuer);
        $em->method('getRepository')->willReturn($repo);

        return new OpenBadgeExportPolicy($em);
    }
}
