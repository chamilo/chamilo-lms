<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container as LegacyContainer;
use Chamilo\CoreBundle\Helpers\UserHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * UserHelper must give the same answers as the legacy functions still used in public/main.
 */
final class UserHelperRolesTest extends KernelTestCase
{
    #[DataProvider('roleSets')]
    public function testMatchesTheLegacyFunctions(?array $roles, bool $platformAdmin, bool $sessionAdminAllowed, bool $hrmAllowed): void
    {
        self::bootKernel();
        $container = self::getContainer();
        LegacyContainer::setContainer($container);
        if (null !== $roles) {
            $user = (new User())->setUsername('user_helper_roles')->setRoles($roles);
            $container->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        }
        $helper = $container->get(UserHelper::class);

        self::assertSame($platformAdmin, $helper->isPlatformAdmin());
        self::assertSame($sessionAdminAllowed, $helper->isPlatformAdmin(true));
        self::assertSame($hrmAllowed, $helper->isPlatformAdmin(false, true));
        self::assertSame(null === $roles, $helper->isAnonymous());

        self::assertSame(api_is_platform_admin(), $helper->isPlatformAdmin());
        self::assertSame(api_is_platform_admin(true), $helper->isPlatformAdmin(true));
        self::assertSame(api_is_platform_admin(false, true), $helper->isPlatformAdmin(false, true));
        self::assertSame(api_is_anonymous(), $helper->isAnonymous());
        self::assertSame(api_is_session_admin(), $helper->hasRole('ROLE_SESSION_MANAGER'));
        self::assertSame(api_is_teacher(), $helper->hasRole('ROLE_TEACHER'));
        self::assertSame(api_is_student_boss(), $helper->hasRole('ROLE_STUDENT_BOSS'));
        self::assertSame(api_is_hrm(), $helper->hasRole('ROLE_HR'));
        self::assertSame(\in_array('ROLE_GLOBAL_ADMIN', $roles ?? [], true), $helper->isGlobalAdmin());
    }

    public static function roleSets(): iterable
    {
        yield 'anonymous' => [null, false, false, false];

        yield 'global administrator' => [['ROLE_GLOBAL_ADMIN'], true, true, true];

        yield 'administrator' => [['ROLE_ADMIN'], true, true, true];

        yield 'session administrator' => [['ROLE_SESSION_MANAGER'], false, true, false];

        yield 'human resources manager' => [['ROLE_HR'], false, false, true];

        yield 'student boss' => [['ROLE_STUDENT_BOSS'], false, false, false];

        yield 'teacher' => [['ROLE_TEACHER'], false, false, false];

        yield 'teacher and session administrator' => [['ROLE_TEACHER', 'ROLE_SESSION_MANAGER'], false, true, false];

        yield 'student' => [['ROLE_STUDENT'], false, false, false];
    }
}
