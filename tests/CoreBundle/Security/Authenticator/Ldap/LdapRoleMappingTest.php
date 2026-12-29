<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security\Authenticator\Ldap;

use Chamilo\CoreBundle\Security\Authenticator\Ldap\LdapAuthenticator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Ldap\Entry;

/**
 * The owner of a directory entry may be able to edit it, so what is read from it must never grant
 * an administrative role.
 */
final class LdapRoleMappingTest extends TestCase
{
    #[DataProvider('provideAttributeValues')]
    public function testRoleReadFromTheDirectory(string $value, ?string $expected): void
    {
        $entry = new Entry('uid=jdoe,dc=example,dc=com', ['employeeType' => [$value]]);

        self::assertSame($expected, LdapAuthenticator::resolveMappedRole('employeeType', $entry));
    }

    public static function provideAttributeValues(): iterable
    {
        yield 'learner' => ['ROLE_STUDENT', 'ROLE_STUDENT'];

        yield 'teacher' => [' role_teacher ', 'ROLE_TEACHER'];

        yield 'administrator' => ['ROLE_ADMIN', null];

        yield 'global administrator' => ['ROLE_GLOBAL_ADMIN', null];

        yield 'session administrator' => ['ROLE_SESSION_MANAGER', null];

        yield 'not a role' => ['staff', null];

        yield 'empty' => ['', null];
    }

    public function testRoleWrittenInTheConfigurationIsKept(): void
    {
        $entry = new Entry('uid=jdoe,dc=example,dc=com');

        self::assertSame('ROLE_ADMIN', LdapAuthenticator::resolveMappedRole('=ROLE_ADMIN', $entry));
    }
}
