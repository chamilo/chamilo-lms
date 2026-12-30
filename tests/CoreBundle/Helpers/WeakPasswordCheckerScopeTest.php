<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\WeakPasswordCheckerHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

final class WeakPasswordCheckerScopeTest extends TestCase
{
    public function testPlainAdminSeesOnlyDirectlyRegisteredUrls(): void
    {
        $admin = (new User())->setRoles(['ROLE_ADMIN']);
        $url = new AccessUrl();
        (new ReflectionProperty(AccessUrl::class, 'id'))->setValue($url, 17);
        $admin->setPortal((new AccessUrlRelUser())->setUrl($url));

        self::assertSame([17], $this->visibleUrls($admin));
    }

    public function testPlainAdminWithoutRegisteredUrlSeesNobody(): void
    {
        $admin = (new User())->setRoles(['ROLE_ADMIN']);

        self::assertSame([], $this->visibleUrls($admin));
    }

    public function testScopedGlobalAdminSeesItsSubtree(): void
    {
        $admin = (new User())->setRoles(['ROLE_GLOBAL_ADMIN']);
        (new ReflectionProperty(User::class, 'id'))->setValue($admin, 2);

        self::assertSame([17, 18], $this->visibleUrls($admin, false, [17, 18]));
    }

    public function testUnrestrictedGlobalAdminSeesAllUrls(): void
    {
        $admin = (new User())->setRoles(['ROLE_GLOBAL_ADMIN']);
        (new ReflectionProperty(User::class, 'id'))->setValue($admin, 2);

        self::assertNull($this->visibleUrls($admin, true));
    }

    private function visibleUrls(User $admin, bool $unrestricted = false, array $descendants = []): ?array
    {
        $urls = $this->createStub(AccessUrlRepository::class);
        $urls->method('isUserInRootUrl')->willReturn($unrestricted);
        $urls->method('findSubtreeIdsOfUserUrls')->willReturn($descendants);
        $scope = new AccessUrlScopeHelper($urls);
        $checker = new WeakPasswordCheckerHelper(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(UserRepository::class),
            $scope,
        );

        return (new ReflectionMethod(WeakPasswordCheckerHelper::class, 'getVisibleAccessUrlIds'))
            ->invoke($checker, $admin)
        ;
    }
}
