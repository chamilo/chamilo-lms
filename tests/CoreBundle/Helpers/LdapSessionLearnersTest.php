<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\LdapAuthenticatorHelper;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Ldap\Entry;

final class LdapSessionLearnersTest extends TestCase
{
    public function testOnlyActiveLearnersAreSelectedAndPasswordIsNotMapped(): void
    {
        $config = ['uid_key' => 'uid', 'data_correspondence' => ['firstname' => 'givenName', 'lastname' => 'sn', 'email' => 'mail', 'role' => 'role', 'active' => 'active']];
        $entries = [
            new Entry('uid=student,ou=2026,dc=example', ['uid' => ['student'], 'givenName' => ['Test'], 'sn' => ['Learner'], 'mail' => ['student@example.org'], 'role' => ['ROLE_STUDENT'], 'active' => ['1'], 'userPassword' => ['not-a-real-password']]),
            new Entry('uid=teacher,ou=2026,dc=example', ['uid' => ['teacher'], 'role' => ['ROLE_TEACHER'], 'active' => ['1']]),
            new Entry('uid=inactive,ou=2026,dc=example', ['uid' => ['inactive'], 'role' => ['ROLE_STUDENT'], 'active' => ['0']]),
        ];
        $rows = LdapAuthenticatorHelper::sessionLearnersFromEntries($entries, $config);
        self::assertCount(1, $rows);
        self::assertSame('student', $rows[0]['username']);
        self::assertSame('Test', $rows[0]['firstname']);
        self::assertSame('Learner', $rows[0]['lastname']);
        self::assertSame('student@example.org', $rows[0]['email']);
        self::assertArrayNotHasKey('password', $rows[0]);
        self::assertSame($entries[0], $rows[0]['entry']);
    }

    public function testDefaultLearnerAndConstantMapping(): void
    {
        $rows = LdapAuthenticatorHelper::sessionLearnersFromEntries([
            new Entry('uid=student,ou=2026,dc=example', ['uid' => ['student']]),
        ], ['uid_key' => 'uid', 'data_correspondence' => ['firstname' => '=Student']]);
        self::assertCount(1, $rows);
        self::assertSame('Student', $rows[0]['firstname']);
    }

    public function testAmbiguousIdentifiersAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LdapAuthenticatorHelper::sessionLearnersFromEntries([
            new Entry('uid=student,ou=2026,dc=example', ['uid' => ['student']]),
            new Entry('uid=STUDENT,ou=2026,dc=example', ['uid' => ['STUDENT']]),
        ], ['uid_key' => 'uid', 'data_correspondence' => []]);
    }

    public function testOversizedOrganizationalUnitIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LdapAuthenticatorHelper::sessionLearnersFromEntries(array_fill(0, 1001, new Entry('uid=student,dc=example', ['uid' => ['student']])), ['uid_key' => 'uid', 'data_correspondence' => []]);
    }
}
