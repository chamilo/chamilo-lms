<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\LdapAuthenticatorHelper;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Ldap\Entry;

final class LdapAdministrativeDirectoryTest extends TestCase
{
    public function testAdministrativeSearchUsesMappedAttributesWithoutRequestingCredentials(): void
    {
        $config = [
            'uid_key' => 'sAMAccountName',
            'password_attribute' => 'customSecret',
            'data_correspondence' => ['firstname' => '=Example', 'lastname' => 'sn', 'email' => 'mail', 'role' => 'employeeType'],
        ];
        self::assertSame(['sAMAccountName', 'sn', 'mail', 'employeeType'], LdapAuthenticatorHelper::administrativeAttributes($config));
        $entry = new Entry('cn=demo,dc=example', [
            'sAMAccountName' => ['demo'], 'sn' => ['Learner'], 'mail' => ['demo@example.org'], 'customSecret' => ['not-a-real-secret'],
        ]);
        $rows = LdapAuthenticatorHelper::administrativeUsersFromEntries([$entry], $config);
        self::assertCount(1, $rows);
        self::assertSame(['username', 'firstname', 'lastname', 'email', 'entry'], array_keys($rows[0]));
        self::assertSame('demo', $rows[0]['username']);
        self::assertSame('Example', $rows[0]['firstname']);
        self::assertSame('Learner', $rows[0]['lastname']);
        self::assertSame($entry, $rows[0]['entry']);
    }

    public function testCustomPasswordAttributeCannotBeUsedAsAProfileMapping(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LdapAuthenticatorHelper::administrativeAttributes([
            'uid_key' => 'uid', 'password_attribute' => 'customSecret', 'data_correspondence' => ['email' => 'CUSTOMSECRET'],
        ]);
    }

    public function testWildcardAttributeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LdapAuthenticatorHelper::administrativeAttributes(['uid_key' => 'uid', 'data_correspondence' => ['firstname' => '*']]);
    }

    public function testDuplicateCaseInsensitiveIdentifierIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LdapAuthenticatorHelper::administrativeUsersFromEntries([
            new Entry('uid=demo,dc=example', ['uid' => ['demo']]),
            new Entry('uid=DEMO,dc=example', ['uid' => ['DEMO']]),
        ], ['uid_key' => 'uid', 'data_correspondence' => []]);
    }

    public function testOversizedSearchIsNotSilentlyTruncated(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LdapAuthenticatorHelper::administrativeUsersFromEntries(
            array_fill(0, 1001, new Entry('uid=demo,dc=example', ['uid' => ['demo']])),
            ['uid_key' => 'uid', 'data_correspondence' => []]
        );
    }
}
