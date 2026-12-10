<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\NativeClock;

use const JSON_THROW_ON_ERROR;

final class LoginJsonTwoFactorValidationTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    public function testLegacyStoredSecretStillAllowsLoginAfterTheSecondFactor(): void
    {
        $client = self::createClient();
        // Produce the original legacy storage format independently of the new service.
        $iv = random_bytes(16);
        $encrypted = openssl_encrypt(self::SECRET, 'aes-256-cbc', (string) $_ENV['APP_SECRET'], 0, $iv);
        $username = $this->createEnrolledUser(base64_encode($iv.'::'.$encrypted));

        $client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $username], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        self::assertTrue(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['requires2FA']);

        $totp = TOTP::create(self::SECRET, clock: new NativeClock());
        $remaining = $totp->getPeriod() - (time() % $totp->getPeriod());
        if ($remaining < 5) {
            sleep($remaining);
        }
        $this->submitCode($client, $username, $totp->now());
        self::assertResponseIsSuccessful();
        self::assertSame($username, json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['username']);
    }

    #[DataProvider('corruptSecrets')]
    public function testCorruptOrMissingSecretRejectsAuthentication(?string $storedSecret): void
    {
        $client = self::createClient();
        $username = $this->createEnrolledUser($storedSecret);
        $this->submitCode($client, $username, '123456');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Invalid 2FA code.', json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error']);
    }

    public static function corruptSecrets(): iterable
    {
        yield 'missing' => [null];

        yield 'malformed' => ['v2:!'];
    }

    public function testNonScalarCodeRejectsAuthentication(): void
    {
        $client = self::createClient();
        $iv = random_bytes(16);
        $encrypted = openssl_encrypt(self::SECRET, 'aes-256-cbc', (string) $_ENV['APP_SECRET'], 0, $iv);
        $username = $this->createEnrolledUser(base64_encode($iv.'::'.$encrypted));
        $this->submitCode($client, $username, ['123456']);
        self::assertResponseStatusCodeSame(401);
    }

    private function createEnrolledUser(?string $storedSecret): string
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('security.2fa_enable', 'true');
        $username = 'qa_mfa_cipher_'.uniqid();
        $user = $this->createUser($username);
        self::assertNotNull($user);
        $user->setMfaEnabled(true)->setMfaService('TOTP')->setMfaSecret($storedSecret);
        self::getContainer()->get(UserRepository::class)->updateUser($user);

        return $username;
    }

    private function submitCode(KernelBrowser $client, string $username, mixed $code): void
    {
        $client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $username, 'totp' => $code], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }
}
