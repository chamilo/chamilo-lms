<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Controller\OpenBadge3SelfServiceController;
use Chamilo\CoreBundle\Entity\OpenBadge3Operation;
use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3IssuerService;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3OperationService;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3SelfServicePolicy;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

final class OpenBadge3SelfServiceTest extends TestCase
{
    private const string UUID = '12345678-1234-4321-8123-123456789abc';

    public function testMainPortalMustExplicitlyOptIn(): void
    {
        self::assertFalse($this->policy([])->enabled(1));
        self::assertFalse($this->policy([1 => [$this->row('false')]])->enabled(1));
        self::assertTrue($this->policy([1 => [$this->row('true')]])->enabled(1));
        self::assertFalse($this->policy([1 => [$this->row('true'), $this->row('true')]])->enabled(1));
    }

    public function testChildCannotInheritOptInAndMustRespectMainLock(): void
    {
        self::assertFalse($this->policy([1 => [$this->row('true')]])->enabled(3));
        self::assertTrue($this->policy([1 => [$this->row('false')], 3 => [$this->row('true')]])->enabled(3));
        self::assertFalse($this->policy([1 => [$this->row('true', 1, 1)], 3 => [$this->row('true')]])->enabled(3));
        self::assertFalse($this->policy([1 => [$this->row('true', 0)], 3 => [$this->row('true')]])->enabled(3));
        self::assertFalse($this->policy([3 => [$this->row('true')]])->enabled(3));
    }

    public function testOnlyActiveOwnerWithSameUuidCanRequestAward(): void
    {
        $issue = $this->createStub(SkillRelUser::class);
        $issue->method('getUser')->willReturn($this->user(75));
        self::assertTrue(OpenBadge3SelfServicePolicy::ownsAward($this->user(75), $issue));
        self::assertFalse(OpenBadge3SelfServicePolicy::ownsAward($this->user(17), $issue));
        self::assertFalse(OpenBadge3SelfServicePolicy::ownsAward($this->user(75, false), $issue));
        self::assertFalse(OpenBadge3SelfServicePolicy::ownsAward($this->user(75, true, '87654321-4321-4321-8123-123456789abc'), $issue));
    }

    public function testSelfServiceAuditOperationBindsActorAndApproval(): void
    {
        $owner = $this->user(75);
        $request = new OpenBadge3Operation(1, $owner, 'self_issue', '42', str_repeat('a', 64), new DateTimeImmutable());
        self::assertSame('self_issue', $request->getAction());
        self::assertTrue($request->belongsToActor($owner));
        self::assertFalse($request->belongsToActor($this->user(17)));
        self::assertSame(str_repeat('a', 64), $request->getApprovalHash());
        $this->expectException(InvalidArgumentException::class);
        new OpenBadge3Operation(1, $owner, 'self_issue', '42', null, new DateTimeImmutable());
    }

    public function testImpersonatedRequestIsRejectedBeforeIssuerLookup(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($this->user(75));
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => 'IS_IMPERSONATOR' === $attribute);
        $service = new OpenBadge3IssuerService($em, $this->createStub(AssetRepository::class), '/tmp/project');
        $controller = new OpenBadge3SelfServiceController($em, $security, new OpenBadge3OperationService($em, $service));
        $this->expectException(NotFoundHttpException::class);
        $controller->submit(Request::create('https://portal.example/open-badges/requests/42', 'POST', ['confirmed' => '1']), 42);
    }

    private function policy(array $rows): OpenBadge3SelfServicePolicy
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(static fn (array $criteria): array => $rows[$criteria['url']] ?? []);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        return new OpenBadge3SelfServicePolicy($em);
    }

    private function row(string $value, int $changeable = 1, int $locked = 0): SettingsCurrent
    {
        $row = $this->createStub(SettingsCurrent::class);
        $row->method('getSelectedValue')->willReturn($value);
        $row->method('getAccessUrlChangeable')->willReturn($changeable);
        $row->method('getAccessUrlLocked')->willReturn($locked);

        return $row;
    }

    private function user(int $id, bool $active = true, string $uuid = self::UUID): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getUuid')->willReturn(Uuid::fromString($uuid));
        $user->method('isActive')->willReturn($active);
        $user->method('getStatus')->willReturn(5);

        return $user;
    }
}
