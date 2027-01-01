<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Controller\Admin\SessionListController;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Service\Session\SessionListSearch;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The session list is limited to the sessions a session admin manages, unless the platform setting
 * allow_session_admins_to_manage_all_sessions lets session admins manage them all (the voter that guards
 * the edit pages already reads that setting).
 */
final class SessionListControllerTest extends TestCase
{
    public function testSessionAdminOnlyListsTheSessionsTheyManageByDefault(): void
    {
        $dql = $this->dqlOfTheList(isPlatformAdmin: false, allSessionsSetting: 'false');

        $this->assertStringContainsString('sru.relationType = :sessionAdminType', $dql);
    }

    public function testSessionAdminListsAllSessionsWhenThePlatformAllowsIt(): void
    {
        $dql = $this->dqlOfTheList(isPlatformAdmin: false, allSessionsSetting: 'true');

        $this->assertStringNotContainsString('sru', $dql);
    }

    public function testPlatformAdminIsNeverLimited(): void
    {
        $dql = $this->dqlOfTheList(isPlatformAdmin: true, allSessionsSetting: 'false');

        $this->assertStringNotContainsString('sru', $dql);
    }

    /**
     * Runs the list as the given user and returns the DQL built before the first query, which the entity manager
     * refuses to create.
     */
    private function dqlOfTheList(bool $isPlatformAdmin, string $allSessionsSetting): string
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $queryBuilder = new QueryBuilder($entityManager);
        $entityManager->method('createQueryBuilder')->willReturn($queryBuilder);
        $entityManager->method('createQuery')->willThrowException(new LogicException('no query'));

        $settings = $this->createMock(SettingsManager::class);
        $settings->method('getSetting')->willReturnCallback(
            static fn (string $name): string => match ($name) {
                'session.allow_session_admins_to_manage_all_sessions' => $allSessionsSetting,
                default => 'false',
            }
        );

        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('getRoles')->willReturn(['ROLE_SESSION_MANAGER']);

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => $isPlatformAdmin && 'ROLE_ADMIN' === $attribute
        );

        $container = new Container();
        $container->set('security.authorization_checker', $checker);
        $container->set('security.token_storage', $tokenStorage);

        $controller = new SessionListController(
            $entityManager,
            $settings,
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(AccessUrlHelper::class),
            new SessionListSearch($entityManager)
        );
        $controller->setContainer($container);

        try {
            $controller->list(new Request());
        } catch (LogicException) {
            // The query is the first thing the entity manager is asked for once the restriction is decided.
        }

        return $queryBuilder->getDQL();
    }
}
