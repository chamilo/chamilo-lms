<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\EventListener;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * When an administrator closes an account, its password and its tokens must stop opening the API.
 */
final class AccountStatusListenerTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    #[DataProvider('provideClosedAccounts')]
    public function testAClosedAccountCannotUseTheApi(int $active, ?string $expiration, string $message): void
    {
        $user = $this->createUser('closed_account');
        $token = $this->getUserTokenFromUser($user);
        self::assertSame(200, $this->read($token, '/api/users/'.$user->getId()));

        $this->getUser('closed_account')->setActive($active)->setExpirationDate($expiration ? new DateTime($expiration) : null);
        $this->getEntityManager()->flush();

        self::assertSame(401, $this->read($token, '/api/users/'.$user->getId()));
        self::assertSame(401, $this->read($token, '/platform-config/list'));

        $response = $this->login('closed_account', 'closed_account');
        self::assertSame(401, $response->getStatusCode());
        self::assertSame($message, $response->toArray(false)['message']);
        self::assertNotSame($message, $this->login('closed_account', 'wrong password')->toArray(false)['message']);
    }

    /**
     * @return iterable<string, array{int, ?string, string}>
     */
    public static function provideClosedAccounts(): iterable
    {
        yield 'inactive' => [User::INACTIVE, null, 'The account is not active.'];

        yield 'deactivated by the platform' => [User::INACTIVE_AUTOMATIC, null, 'The account is not active.'];

        yield 'deleted' => [User::SOFT_DELETED, null, 'The account is not active.'];

        yield 'expired' => [User::ACTIVE, '-1 day', 'The account has expired.'];
    }

    /**
     * The web login keeps its own message, which tells the user what to do.
     */
    public function testTheWebLoginKeepsItsMessage(): void
    {
        $this->createUser('expired_web')->setExpirationDate(new DateTime('-1 day'));
        $this->getEntityManager()->flush();

        $response = self::createClient()->request(
            'POST',
            '/login_json',
            ['json' => ['username' => 'expired_web', 'password' => 'expired_web']]
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('Your account has expired.', $response->toArray(false)['error']);
    }

    /**
     * The login token of a login-only URL becomes a web session, which lasts longer than the token.
     */
    #[DataProvider('provideClosedAccounts')]
    public function testAClosedAccountCannotOpenASessionWithALoginToken(int $active, ?string $expiration, string $message): void
    {
        $client = self::createClient();
        $user = $this->createUser('closed_login_token');
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
        $user->setActive($active)->setExpirationDate($expiration ? new DateTime($expiration) : null);
        $this->getEntityManager()->flush();

        $response = $client->request('POST', '/login/token/check', ['headers' => [
            'Authorization' => 'Bearer '.$token,
            'Sec-Fetch-Site' => 'same-origin',
        ]]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame($message, $response->getContent(false));
        self::assertSame(401, $client->request('GET', '/api/users/'.$user->getId())->getStatusCode());
    }

    /**
     * The API login also opens a session, so refusing the token is not enough.
     */
    public function testDeactivatingAnAccountEndsItsSession(): void
    {
        $client = self::createClient();
        $user = $this->createUser('closed_session');
        $client->request(
            'POST',
            '/api/authentication_token',
            ['json' => ['username' => 'closed_session', 'password' => 'closed_session']]
        );
        self::assertSame(200, $client->request('GET', '/api/users/'.$user->getId())->getStatusCode());

        $this->getUser('closed_session')->setActive(User::INACTIVE);
        $this->getEntityManager()->flush();

        self::assertSame(401, $client->request('GET', '/api/users/'.$user->getId())->getStatusCode());
    }

    private function read(string $token, string $url): int
    {
        return $this->createClientWithCredentials($token)->request('GET', $url)->getStatusCode();
    }

    private function login(string $username, string $password): ResponseInterface
    {
        return self::createClient()->request(
            'POST',
            '/api/authentication_token',
            ['json' => ['username' => $username, 'password' => $password]]
        );
    }
}
