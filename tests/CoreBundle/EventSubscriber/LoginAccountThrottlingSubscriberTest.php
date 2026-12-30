<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\EventSubscriber;

use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Guesses spread over many addresses must still be bounded per account, without locking out an owner
 * who signs in between a few typing mistakes.
 */
class LoginAccountThrottlingSubscriberTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const int LIMIT = 20;
    private const string BLOCKED = 'Too many failed login attempts';

    private int $address = 0;

    protected function setUp(): void
    {
        self::createClient();
        static::getContainer()->get('cache.rate_limiter')->clear();
        self::ensureKernelShutdown();
    }

    public function testAccountIsBlockedAcrossAddressesAndLoginPaths(): void
    {
        $client = self::createClient();
        $this->createUser('guessed_account');

        for ($i = 0; $i < self::LIMIT; $i++) {
            $this->logIn($client, '/login_json', 'guessed_account', 'wrong');
            self::assertStringNotContainsString(self::BLOCKED, $this->content($client));
        }

        $this->logIn($client, '/login_json', 'guessed_account', 'guessed_account');
        self::assertStringContainsString(self::BLOCKED, $this->content($client));

        $this->logIn($client, '/api/authentication_token', 'guessed_account@example.com', 'guessed_account');
        self::assertResponseStatusCodeSame(401);
    }

    public function testSuccessfulLoginResetsTheCount(): void
    {
        $client = self::createClient();
        $this->createUser('forgetful_owner');

        foreach ([1, 2] as $round) {
            for ($i = 0; $i < self::LIMIT - 1; $i++) {
                $this->logIn($client, '/api/authentication_token', 'forgetful_owner', 'wrong');
            }

            $this->logIn($client, '/api/authentication_token', 'forgetful_owner', 'forgetful_owner');
            self::assertResponseIsSuccessful();
        }
    }

    private function logIn(KernelBrowser $client, string $path, string $username, string $password): void
    {
        $this->address++;
        $client->getCookieJar()->clear();
        $client->request(
            'POST',
            $path,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '10.20.'.intdiv($this->address, 250).'.'.($this->address % 250 + 1)],
            json_encode(['username' => $username, 'password' => $password])
        );
    }

    private function content(KernelBrowser $client): string
    {
        return (string) $client->getResponse()->getContent();
    }
}
