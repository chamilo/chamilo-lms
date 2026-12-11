<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\OpenBadge3IssuedCredential;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3IssuerService;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3OperationService;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

use const JSON_THROW_ON_ERROR;

final class OpenBadge3AcademicScopeTest extends TestCase
{
    private const string UUID = '00000000-0000-4000-8000-000000000001';
    private const string OPERATION = '0123456789abcdef0123456789abcdef';

    public function testHistoricalCredentialBlocksSameSkillEvenAfterRevocationAndContextChange(): void
    {
        $record = $this->record();
        $record->revoke(new DateTimeImmutable());
        self::assertTrue($record->matchesAcademicScope(166, 86, 0));
        self::assertTrue($record->matchesAcademicScope(166, 99, 2));
        self::assertFalse($record->matchesAcademicScope(163, 86, 0));
        self::assertSame('abc.def.ghi', $record->getJwt());
    }

    public function testNewCredentialUsesImmutableAcademicContextRatherThanAssignmentId(): void
    {
        $record = $this->record(166, 86, 0);
        $record->revoke(new DateTimeImmutable());
        self::assertTrue($record->matchesAcademicScope(166, 86, 0));
        self::assertFalse($record->matchesAcademicScope(166, 86, 1));
        self::assertFalse($record->matchesAcademicScope(166, 87, 0));
        self::assertFalse($record->matchesAcademicScope(163, 86, 0));
    }

    public function testIssuerRejectsHistoricalDuplicateBeforeSigning(): void
    {
        $record = $this->record();
        $record->revoke(new DateTimeImmutable());
        $issuer = $this->createStub(OpenBadge3Issuer::class);
        $skill = $this->createStub(Skill::class);
        $skill->method('getId')->willReturn(166);
        $assignment = $this->createStub(SkillRelUser::class);
        $assignment->method('getSkill')->willReturn($skill);
        $assignment->method('getUser')->willReturn($this->actor());
        $repo = $this->createMock(EntityRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $repo->expects(self::once())->method('findBy')->with(['issuer' => $issuer, 'ownerUuid' => self::UUID, 'sourceSkillId' => null])->willReturn([$record]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $em->expects(self::never())->method('createQuery');
        $service = new OpenBadge3IssuerService($em, $this->createStub(AssetRepository::class), '/tmp/project');
        $this->expectException(RuntimeException::class);
        $service->assertNewAcademicAward($issuer, $assignment);
    }

    public function testIncompleteScopeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->record(166, 86);
    }

    public function testCancellationIsScopedAndAudited(): void
    {
        $service = $this->cancellationService(1);
        $service->cancel(1, $this->actor(), self::OPERATION);
    }

    public function testCancellationCannotOverwriteCompletedOrForeignOperation(): void
    {
        $service = $this->cancellationService(0);
        $this->expectException(RuntimeException::class);
        $service->cancel(1, $this->actor(), self::OPERATION);
    }

    private function record(?int $skill = null, ?int $course = null, ?int $session = null): OpenBadge3IssuedCredential
    {
        $snapshot = ['name' => 'QA', 'description' => 'Description', 'criteria' => ['narrative' => 'Criteria']];
        $image = 'fixture';
        $hash = hash('sha256', json_encode([166, 'QA', 'Description', 'Criteria', hash('sha256', $image)], JSON_THROW_ON_ERROR));

        return new OpenBadge3IssuedCredential(str_repeat('a', 64), $this->createStub(OpenBadge3Issuer::class), 7, 17, self::UUID, 42, 'abc.def.ghi', $hash, $snapshot, $image, new DateTimeImmutable(), $skill, $course, $session);
    }

    private function actor(): User
    {
        $actor = $this->createStub(User::class);
        $actor->method('getId')->willReturn(1);
        $actor->method('getUuid')->willReturn(Uuid::fromString(self::UUID));
        $actor->method('isAdmin')->willReturn(true);
        $actor->method('isActive')->willReturn(true);
        $actor->method('getStatus')->willReturn(1);

        return $actor;
    }

    private function cancellationService(int $affectedRows): OpenBadge3OperationService
    {
        $portal = $this->createStub(AccessUrl::class);
        $portal->method('getId')->willReturn(1);
        $portal->method('getUrl')->willReturn('https://portal.example/');
        $portal->method('getActive')->willReturn(1);
        $portal->method('isLoginOnly')->willReturn(false);
        $issuer = $this->createStub(OpenBadge3Issuer::class);
        $issuer->method('getOrigin')->willReturn('https://portal.example');
        $member = $this->createStub(AccessUrlRelUser::class);
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturn($member);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('executeStatement')->with(
            'UPDATE open_badge3_operation SET state = ?, completed_at = UTC_TIMESTAMP(), cancelled_by_id = ?, cancelled_by_uuid = ? WHERE id = ? AND portal_id = ? AND state = ?',
            ['cancelled', 1, self::UUID, self::OPERATION, 1, 'pending'],
        )->willReturn($affectedRows);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('wrapInTransaction')->willReturnCallback(static fn ($work) => $work());
        $em->method('find')->willReturnCallback(static fn ($class, $id, $lock = null) => match (true) {
            AccessUrl::class === $class && 1 === $id => $portal,
            OpenBadge3Issuer::class === $class && 1 === $id && LockMode::PESSIMISTIC_WRITE === $lock => $issuer,
            default => null,
        });
        $em->method('getRepository')->willReturn($repo);
        $em->method('getConnection')->willReturn($connection);

        return new OpenBadge3OperationService($em, new OpenBadge3IssuerService($em, $this->createStub(AssetRepository::class), '/tmp/project'));
    }
}
