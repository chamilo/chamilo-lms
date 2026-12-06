<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\TwoFactor;

use Chamilo\CoreBundle\Security\TwoFactor\TotpSecretCipher;
use PHPUnit\Framework\TestCase;

use const OPENSSL_RAW_DATA;

final class TotpSecretCipherTest extends TestCase
{
    private const string KEY = 'test-only-app-secret';
    private const string SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    public function testNewSecretsKeepTheExistingV2Format(): void
    {
        $cipher = new TotpSecretCipher(self::KEY);
        $first = $cipher->encrypt(self::SECRET);
        $second = $cipher->encrypt(self::SECRET);
        self::assertStringStartsWith('v2:', $first);
        self::assertNotSame($first, $second);
        self::assertSame(self::SECRET, $cipher->decrypt($first));
        self::assertSame(self::SECRET, $cipher->decrypt($second));

        // An independent reader of the previous v2 format must still read new secrets.
        $payload = base64_decode(substr($first, 3), true);
        $key = hash_hkdf('sha256', self::KEY, 32, 'chamilo:mfa:totp-secret:v1');
        self::assertSame(self::SECRET, openssl_decrypt(substr($payload, 16), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, substr($payload, 0, 16)));
    }

    public function testPreviouslyStoredV2SecretCanBeRead(): void
    {
        $iv = str_repeat('a', 16);
        $key = hash_hkdf('sha256', self::KEY, 32, 'chamilo:mfa:totp-secret:v1');
        $encrypted = openssl_encrypt(self::SECRET, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        $stored = 'v2:'.base64_encode($iv.$encrypted);
        self::assertSame(self::SECRET, (new TotpSecretCipher(self::KEY))->decrypt($stored));
    }

    public function testLegacySecretCanBeReadEvenWhenIvContainsDelimiter(): void
    {
        $cipher = new TotpSecretCipher(self::KEY);
        foreach (['0123456789abcdef', '0123::6789abcdef'] as $iv) {
            $encrypted = openssl_encrypt(self::SECRET, 'aes-256-cbc', self::KEY, 0, $iv);
            self::assertSame(self::SECRET, $cipher->decrypt(base64_encode($iv.'::'.$encrypted)));
        }
    }

    public function testMissingKeyAndMalformedPayloadsAreRejected(): void
    {
        $cipher = new TotpSecretCipher(self::KEY);
        foreach ([null, '', 'v2:!', 'v2:'.base64_encode(str_repeat('x', 17)), base64_encode('short::invalid'), base64_encode(str_repeat('x', 16).'::!')] as $stored) {
            self::assertSame('', $cipher->decrypt($stored));
        }
        self::assertSame('', $cipher->encrypt(''));
        $withoutKey = new TotpSecretCipher('');
        self::assertSame('', $withoutKey->encrypt(self::SECRET));
        self::assertSame('', $withoutKey->decrypt($cipher->encrypt(self::SECRET)));
    }
}
