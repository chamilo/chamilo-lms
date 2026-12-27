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

    /**
     * ctrl-m-z-03: a wrong TOTP code must be rate-limited independently of the password-based
     * login_throttling limiter, which resets on every correct password and so never counts these.
     */
    public function testRepeatedWrongTotpCodesAreRateLimited(): void
    {
        $client = self::createClient();
        $iv = random_bytes(16);
        $encrypted = openssl_encrypt(self::SECRET, 'aes-256-cbc', (string) $_ENV['APP_SECRET'], 0, $iv);
        $username = $this->createEnrolledUser(base64_encode($iv.'::'.$encrypted));

        // config/packages/framework.yaml: limiter.two_factor_challenge allows 5 attempts per minute.
        for ($i = 0; $i < 5; ++$i) {
            $this->submitCode($client, $username, '000000');
            self::assertResponseStatusCodeSame(401, \sprintf('Attempt %d should still be a plain invalid-code rejection.', $i + 1));
        }

        // A 6th attempt, even with the *correct* code, must be throttled: knowing the password alone
        // must never let an attacker brute-force the TOTP code without limit.
        $totp = TOTP::create(self::SECRET, clock: new NativeClock());
        $remaining = $totp->getPeriod() - (time() % $totp->getPeriod());
        if ($remaining < 5) {
            sleep($remaining);
        }
        $this->submitCode($client, $username, $totp->now());
        self::assertResponseStatusCodeSame(429);
        self::assertSame(
            'Too many authentication attempts. Try again later.',
            json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error']
        );
    }

    /**
     * A handful of mistyped codes (fewer than the limit) must not lock out the legitimate user.
     */
    public function testCorrectCodeStillWorksAfterAFewWrongAttempts(): void
    {
        $client = self::createClient();
        $iv = random_bytes(16);
        $encrypted = openssl_encrypt(self::SECRET, 'aes-256-cbc', (string) $_ENV['APP_SECRET'], 0, $iv);
        $username = $this->createEnrolledUser(base64_encode($iv.'::'.$encrypted));

        $this->submitCode($client, $username, '000000');
        self::assertResponseStatusCodeSame(401);
        $this->submitCode($client, $username, '111111');
        self::assertResponseStatusCodeSame(401);

        $totp = TOTP::create(self::SECRET, clock: new NativeClock());
        $remaining = $totp->getPeriod() - (time() % $totp->getPeriod());
        if ($remaining < 5) {
            sleep($remaining);
        }
        $this->submitCode($client, $username, $totp->now());
        self::assertResponseIsSuccessful();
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
