<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security;

use PHPUnit\Framework\TestCase;

/**
 * The key pair once committed for the test environment is public: it must never sign tokens again.
 */
final class TestJwtKeyPairTest extends TestCase
{
    /**
     * SHA-256 of the DER form of the public key that was committed to the repository.
     */
    private const PUBLISHED_PUBLIC_KEY = '41be73ee9627ffcb4f2e03962c4faa0ea0e68cb316b5c523cf7195dd70c25106';

    public function testTheTestKeyPairIsAUsableOneGeneratedOnThisMachine(): void
    {
        $directory = __DIR__.'/../../../config/jwt-test';
        $private = openssl_pkey_get_private((string) file_get_contents($directory.'/private-test.pem'), 'test');
        $this->assertNotFalse($private);

        $publicPem = (string) file_get_contents($directory.'/public-test.pem');
        $this->assertSame(openssl_pkey_get_details($private)['key'], $publicPem);

        $der = (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', $publicPem), true);
        $this->assertNotSame(self::PUBLISHED_PUBLIC_KEY, hash('sha256', $der));
    }

    public function testTheKeyPairIsKeptOutOfTheRepository(): void
    {
        $this->assertStringContainsString(
            "\n/config/jwt-test/\n",
            (string) file_get_contents(__DIR__.'/../../../.gitignore')
        );
    }
}
