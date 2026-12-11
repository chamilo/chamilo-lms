<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Controller\OpenBadge3Controller;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use const JSON_THROW_ON_ERROR;

final class OpenBadge3OwnerListingTest extends TestCase
{
    public function testAnonymousCannotListCredentials(): void
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $this->expectException(NotFoundHttpException::class);
        (new OpenBadge3Controller($em, $security))->mine(Request::create('https://portal.example/open-badges/credentials'));
    }

    public function testImpersonatedOwnerCannotListCredentials(): void
    {
        $user = $this->createStub(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('getStatus')->willReturn(5);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->expects(self::once())->method('isGranted')->with('IS_IMPERSONATOR')->willReturn(true);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $this->expectException(NotFoundHttpException::class);
        (new OpenBadge3Controller($em, $security))->mine(Request::create('https://portal.example/open-badges/credentials'));
    }

    public function testInactiveAccountCannotListCredentials(): void
    {
        $user = $this->createStub(User::class);
        $user->method('isActive')->willReturn(false);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $this->expectException(NotFoundHttpException::class);
        (new OpenBadge3Controller($em, $security))->mine(Request::create('https://portal.example/open-badges/credentials'));
    }

    public function testUnconfiguredOriginReturnsNoRecordsAndNoFallback(): void
    {
        $security = $this->activeSecurity();
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects(self::once())->method('findOneBy')->with(['origin' => 'https://other.example'])->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('getRepository')->with(OpenBadge3Issuer::class)->willReturn($repo);
        $em->expects(self::never())->method('createQuery');
        $response = (new OpenBadge3Controller($em, $security))->mine(Request::create('https://other.example/open-badges/credentials'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['available' => false, 'items' => [], 'page' => 1, 'hasMore' => false], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testPortalMembershipIsRequiredBeforeReadingTheLedger(): void
    {
        $security = $this->activeSecurity();
        $user = $security->getUser();
        $jwk = ['kty' => 'RSA', 'alg' => 'RS256', 'n' => 'AQAB', 'e' => 'AQAB'];
        $jwk['kid'] = OpenBadge3Issuer::keyIdFor('https://portal.example', $jwk);
        $issuer = new OpenBadge3Issuer(1, 'https://portal.example', 'QA issuer', $jwk);
        $portal = $this->createStub(AccessUrl::class);
        $portal->method('getActive')->willReturn(1);
        $portal->method('isLoginOnly')->willReturn(false);
        $portal->method('getUrl')->willReturn('https://portal.example/');
        $issuerRepo = $this->createMock(EntityRepository::class);
        $issuerRepo->expects(self::once())->method('findOneBy')->with(['origin' => 'https://portal.example'])->willReturn($issuer);
        $membershipRepo = $this->createMock(EntityRepository::class);
        $membershipRepo->expects(self::once())->method('findOneBy')->with(['user' => $user, 'url' => 1])->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->with(AccessUrl::class, 1)->willReturn($portal);
        $em->method('getRepository')->willReturnMap([
            [OpenBadge3Issuer::class, $issuerRepo],
            [AccessUrlRelUser::class, $membershipRepo],
        ]);
        $em->expects(self::never())->method('createQuery');
        $this->expectException(NotFoundHttpException::class);
        (new OpenBadge3Controller($em, $security))->mine(Request::create('https://portal.example/open-badges/credentials'));
    }

    public function testInvalidPaginationIsRejectedBeforeDatabaseAccess(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $this->expectException(BadRequestHttpException::class);
        (new OpenBadge3Controller($em, $this->activeSecurity()))->mine(Request::create('https://portal.example/open-badges/credentials?page=6555'));
    }

    public function testSessionFilterRequiresCourse(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $this->expectException(BadRequestHttpException::class);
        (new OpenBadge3Controller($em, $this->activeSecurity()))->mine(Request::create('https://portal.example/open-badges/credentials?sessionId=1'));
    }

    private function activeSecurity(): Security
    {
        $user = $this->createStub(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('getStatus')->willReturn(5);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->expects(self::once())->method('isGranted')->with('IS_IMPERSONATOR')->willReturn(false);

        return $security;
    }
}
