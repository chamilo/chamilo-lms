<?php

/* For licensing terms, see /license.txt */
declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Component\Badge\OpenBadge3Jwt;
use Chamilo\CoreBundle\Controller\Admin\OpenBadge3AdminController;
use Chamilo\CoreBundle\Controller\OpenBadge3Controller;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Entity\OpenBadge3Operation;
use Chamilo\CoreBundle\Entity\OpenBadge3SigningKey;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3IssuerService;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3OperationService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

use const JSON_THROW_ON_ERROR;
use const OPENSSL_KEYTYPE_RSA;

final class OpenBadge3AdministrationTest extends TestCase
{
    public function testRoutineRotationPreservesIssuerAndHistoricalPublicKey(): void
    {
        $issuer = $this->issuer(1, 'https://portal.example');
        $old = $issuer->getPublicJwk();
        $history = new OpenBadge3SigningKey($issuer, new DateTimeImmutable());
        $new = $this->issuer(1, 'https://portal.example')->getPublicJwk();
        $issuer->rotatePublicKey($new);
        self::assertSame('https://portal.example/.well-known/open-badges/issuer', $issuer->getIssuerId());
        self::assertSame($new, $issuer->getPublicJwk());
        self::assertSame($old, $history->getPublicJwk());
        self::assertNotSame($old['kid'], $new['kid']);
        $this->expectException(InvalidArgumentException::class);
        $issuer->rotatePublicKey($this->issuer(3, 'https://other.example')->getPublicJwk());
    }

    public function testHistoricalKeyEndpointRemainsScopedToIssuer(): void
    {
        $issuer = $this->issuer(1, 'https://portal.example');
        $historical = new OpenBadge3SigningKey($issuer, new DateTimeImmutable());
        $old = $issuer->getPublicJwk();
        $issuer->rotatePublicKey($this->issuer(1, 'https://portal.example')->getPublicJwk());
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturn($issuer);
        $portal = $this->portal();
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $em->method('find')->willReturnCallback(static fn ($class) => AccessUrl::class === $class ? $portal : $historical);
        $controller = new OpenBadge3Controller($em, $this->createStub(Security::class));
        $request = Request::create('https://portal.example/.well-known/open-badges/keys/'.OpenBadge3Issuer::fingerprint($old));
        $response = $controller->key($request, OpenBadge3Issuer::fingerprint($old));
        self::assertSame($old + ['iss' => $issuer->getIssuerId()], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testOtherPortalHistoricalKeyIsRejected(): void
    {
        $issuer = $this->issuer(1, 'https://portal.example');
        $other = $this->issuer(3, 'https://other.example');
        $history = new OpenBadge3SigningKey($other, new DateTimeImmutable());
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturn($issuer);
        $portal = $this->portal();
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $em->method('find')->willReturnCallback(static fn ($class) => AccessUrl::class === $class ? $portal : $history);
        $controller = new OpenBadge3Controller($em, $this->createStub(Security::class));
        $this->expectException(NotFoundHttpException::class);
        $controller->key(Request::create('https://portal.example/.well-known/open-badges/keys/other'), OpenBadge3Issuer::fingerprint($other->getPublicJwk()));
    }

    public function testImpersonationCannotReadOrQueueAdministrativeOperations(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $security = $this->security(true);
        $this->expectException(AccessDeniedHttpException::class);
        $this->admin($em, $security)->submit(Request::create('https://portal.example/admin/open-badges3-request', 'POST'));
    }

    public function testUnknownOriginDoesNotFallbackToDefaultPortal(): void
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects(self::once())->method('findBy')->with(['url' => ['https://unknown.example', 'https://unknown.example/']])->willReturn([]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $em->expects(self::never())->method('find');
        $this->expectException(AccessDeniedHttpException::class);
        $this->admin($em, $this->security())->list(Request::create('https://unknown.example/admin/open-badges3-data'));
    }

    public function testAdministratorMustBelongToExactPortal(): void
    {
        $portalRepo = $this->createStub(EntityRepository::class);
        $portalRepo->method('findBy')->willReturn([$this->portal()]);
        $memberRepo = $this->createStub(EntityRepository::class);
        $memberRepo->method('findOneBy')->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnMap([[AccessUrl::class, $portalRepo], [AccessUrlRelUser::class, $memberRepo]]);
        $em->expects(self::never())->method('find');
        $this->expectException(AccessDeniedHttpException::class);
        $this->admin($em, $this->security())->list(Request::create('https://portal.example/admin/open-badges3-data'));
    }

    public function testAuditRequestBindsActorUuidAndRequiresApproval(): void
    {
        $user = $this->actor();
        $operation = new OpenBadge3Operation(1, $user, 'issue', '7', str_repeat('a', 64), new DateTimeImmutable());
        self::assertSame('issue', $operation->getAction());
        self::assertSame('7', $operation->getTarget());
        self::assertSame(str_repeat('a', 64), $operation->getApprovalHash());
        self::assertTrue($operation->belongsToActor($user));
        self::assertFalse($operation->belongsToActor($this->actor('00000000-0000-4000-8000-000000000002')));
        $this->expectException(InvalidArgumentException::class);
        new OpenBadge3Operation(1, $user, 'issue', '7', null, new DateTimeImmutable());
    }

    public function testReconciliationFlagsInvalidAcademicSourcesForReview(): void
    {
        $uuid = '00000000-0000-4000-8000-000000000001';
        $row = ['sourceId' => 7, 'sourceStatus' => 1, 'ownerId' => 17, 'userId' => 17, 'ownerUuid' => $uuid, 'userUuid' => $uuid, 'courseId' => null, 'sessionId' => null, 'validationStatus' => 0];
        self::assertFalse(OpenBadge3IssuerService::sourceRequiresReview($row));
        self::assertTrue(OpenBadge3IssuerService::sourceRequiresReview(array_replace($row, ['sourceStatus' => 0])));
        self::assertTrue(OpenBadge3IssuerService::sourceRequiresReview(array_replace($row, ['sourceId' => null, 'userId' => null, 'userUuid' => null])));
        self::assertTrue(OpenBadge3IssuerService::sourceRequiresReview(array_replace($row, ['userUuid' => '00000000-0000-4000-8000-000000000002'])));
        self::assertTrue(OpenBadge3IssuerService::sourceRequiresReview(array_replace($row, ['courseId' => 86])));
        self::assertFalse(OpenBadge3IssuerService::sourceRequiresReview(array_replace($row, ['courseId' => 86, 'validationStatus' => 1])));
        $this->expectException(RuntimeException::class);
        OpenBadge3IssuerService::sourceRequiresReview(array_replace($row, ['userUuid' => 'unreadable']));
    }

    private function issuer(int $id, string $origin): OpenBadge3Issuer
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $jwk = OpenBadge3Jwt::publicJwk($key, $origin.'/key');
        $jwk['kid'] = OpenBadge3Issuer::keyIdFor($origin, $jwk);

        return new OpenBadge3Issuer($id, $origin, 'QA institution', $jwk);
    }

    private function portal(): AccessUrl
    {
        $portal = $this->createStub(AccessUrl::class);
        $portal->method('getId')->willReturn(1);
        $portal->method('getActive')->willReturn(1);
        $portal->method('getUrl')->willReturn('https://portal.example/');
        $portal->method('isLoginOnly')->willReturn(false);

        return $portal;
    }

    private function actor(string $uuid = '00000000-0000-4000-8000-000000000001'): User
    {
        $actor = $this->createStub(User::class);
        $actor->method('getId')->willReturn(17);
        $actor->method('getUuid')->willReturn(Uuid::fromString($uuid));
        $actor->method('isAdmin')->willReturn(true);
        $actor->method('isActive')->willReturn(true);
        $actor->method('getStatus')->willReturn(5);

        return $actor;
    }

    private function security(bool $impersonator = false): Security
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($this->actor());
        $security->method('isGranted')->willReturnCallback(static fn ($role) => 'IS_IMPERSONATOR' === $role ? $impersonator : true);

        return $security;
    }

    private function admin(EntityManagerInterface $em, Security $security): OpenBadge3AdminController
    {
        $issuer = new OpenBadge3IssuerService($em, $this->createStub(AssetRepository::class), '/tmp/project');

        return new OpenBadge3AdminController($em, $security, $issuer, new OpenBadge3OperationService($em, $issuer));
    }
}
