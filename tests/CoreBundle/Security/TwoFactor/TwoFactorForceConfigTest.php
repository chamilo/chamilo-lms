<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\TwoFactor;

use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorForceConfig;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TwoFactorForceConfigTest extends TestCase
{
    private const array ROLES = ['ADMIN', 'GLOBAL_ADMIN', 'TEACHER', 'HR', 'SESSION_MANAGER', 'STUDENT'];

    public function testDefaultsAndAliases(): void
    {
        self::assertSame([], TwoFactorForceConfig::parse('', self::ROLES)['roles']);
        $config = TwoFactorForceConfig::parse('["role_admin","COURSEMANAGER","drh","SESSIONADMIN"]', self::ROLES);
        self::assertSame(['ROLE_ADMIN', 'ROLE_TEACHER', 'ROLE_HR', 'ROLE_SESSION_MANAGER'], $config['roles']);
        self::assertTrue($config['include_inherited_roles']);
        self::assertFalse($config['enforce_for_sso']);
        self::assertSame(0, $config['grace_period_days']);
    }

    public function testFullConfiguration(): void
    {
        $config = TwoFactorForceConfig::parse('{"roles":["TEACHER"],"include_inherited_roles":false,"grace_period_days":7,"enforce_for_sso":true,"exempt_usernames":["service"]}', self::ROLES);
        self::assertSame(['ROLE_TEACHER'], $config['roles']);
        self::assertFalse($config['include_inherited_roles']);
        self::assertTrue($config['enforce_for_sso']);
        self::assertSame(7, $config['grace_period_days']);
        self::assertSame(['service'], $config['exempt_usernames']);
    }

    #[DataProvider('invalidConfigurations')]
    public function testRejectsInvalidConfiguration(string $raw): void
    {
        $this->expectException(InvalidArgumentException::class);
        TwoFactorForceConfig::parse($raw, self::ROLES);
    }

    public static function invalidConfigurations(): iterable
    {
        foreach (['{', 'true', '{}', '[]', '["ANONYMOUS"]', '["ROLE_USER"]', '["ROLE_CURRENT_COURSE_TEACHER"]', '["UNKNOWN"]', '["HR","DRH"]', '[1]', '{"roles":["ADMIN"],"extra":1}', '{"roles":["ADMIN"],"grace_period_days":91}', '{"roles":["ADMIN"],"enforce_for_sso":"true"}', '{"roles":["ADMIN"],"exempt_usernames":[1]}'] as $raw) {
            yield [$raw];
        }
    }
}
