<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Security\Authenticator;

use Chamilo\CoreBundle\Entity\TrackELogin;
use Chamilo\CoreBundle\Entity\TrackELoginRecord;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\AbstractAuthenticator;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\KeycloakAuthenticator;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use League\OAuth2\Client\Token\AccessToken;
use OTPHP\TOTP;
use ReflectionProperty;
use Stevenmaguire\OAuth2\Client\Provider\KeycloakResourceOwner;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\NativeClock;

use const OPENSSL_RAW_DATA;

/**
 * The login history and the last login date must not depend on the login method. Only a complete
 * login counts: one that waits for the TOTP code is recorded after the code, not before.
 */
final class OAuth2LoginRecordTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string USERNAME = 'oauth2_recorded';
    private const string TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    public function testLoginIsRecorded(): void
    {
        $client = $this->createKeycloakClient();

        $this->logIn($client);

        self::assertResponseRedirects();
        self::assertSame([1, 1], $this->countRecords());
        self::assertNotNull($this->reloadUser()->getLastLogin());
    }

    public function testEachLoginIsRecorded(): void
    {
        $client = $this->createKeycloakClient();

        $this->logIn($client);
        $client->getCookieJar()->clear();
        $this->logIn($client);

        self::assertSame([2, 2], $this->countRecords());
    }

    /**
     * The provider vouches for the identity only: the platform decides whether the account is open.
     */
    public function testAClosedAccountIsRefused(): void
    {
        $client = $this->createKeycloakClient();
        $this->logIn($client);
        $user = $this->reloadUser();
        $user->setActive(User::INACTIVE);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->getCookieJar()->clear();

        $this->logIn($client);

        self::assertSame([1, 1], $this->countRecords());
        $client->request('GET', '/api/users/'.$user->getId());
        self::assertResponseStatusCodeSame(401);
    }

    public function testLoginWithTotpIsRecordedOnceAfterTheCode(): void
    {
        $client = $this->createKeycloakClient();
        $this->logIn($client);
        $this->enableMfa($this->reloadUser());
        $client->getCookieJar()->clear();

        $this->logIn($client);

        self::assertResponseRedirects('/login/2fa');
        self::assertSame([1, 1], $this->countRecords(), 'A login that waits for the TOTP code is not a login yet.');

        $crawler = $client->request('GET', '/login/2fa');
        $form = $crawler->filter('#login-2fa form')->form();
        $form['totp'] = TOTP::create(self::TOTP_SECRET, clock: new NativeClock())->now();
        $client->submit($form);

        self::assertResponseRedirects();
        self::assertSame([2, 2], $this->countRecords());
    }

    /**
     * The blocked user must learn why, and must reach a page that does not send them back to the
     * provider: its SSO session would log them in again, in a loop.
     */
    public function testSimultaneousLoginIsRejectedWithAMessage(): void
    {
        $client = $this->createKeycloakClient();
        $this->logIn($client);
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('security.prevent_multiple_simultaneous_login', 'true')
        ;
        $client->getCookieJar()->clear();

        $this->logIn($client);

        self::assertResponseRedirects('/login?skipForcedRedirect=1');
        self::assertSame([1, 1], $this->countRecords());
        self::assertNull(self::getContainer()->get('security.token_storage')->getToken());

        $crawler = $client->followRedirect();
        self::assertStringContainsString(
            'This user already has an active session.',
            (string) $crawler->filter('#app')->attr('data-flashes')
        );
    }

    /**
     * Drives the real callback route: only the calls to the provider are replaced.
     */
    private function createKeycloakClient(): KernelBrowser
    {
        $client = self::createClient();
        // The firewall must keep the authenticator that holds the stubbed provider client.
        $client->disableReboot();

        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('security.2fa_enable', 'true');
        $settings->updateSetting('security.prevent_multiple_simultaneous_login', 'false');

        $provider = $this->createStub(OAuth2ClientInterface::class);
        $provider->method('getAccessToken')->willReturn(new AccessToken(['access_token' => 'token']));
        $provider->method('fetchUserFromToken')->willReturn(new KeycloakResourceOwner([
            'sub' => 'subject-recorded',
            'preferred_username' => self::USERNAME,
            'email' => self::USERNAME.'@example.com',
            'given_name' => 'Some',
            'family_name' => 'One',
        ]));
        (new ReflectionProperty(AbstractAuthenticator::class, 'client'))
            ->setValue(self::getContainer()->get(KeycloakAuthenticator::class), $provider)
        ;

        return $client;
    }

    private function logIn(KernelBrowser $client): void
    {
        $client->request('GET', '/connect/keycloak/check');
    }

    private function reloadUser(): User
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['username' => self::USERNAME]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    /**
     * @return array{0: int, 1: int} the connections and the successful login attempts of the user
     */
    private function countRecords(): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        return [
            $em->getRepository(TrackELogin::class)->count(['user' => $this->reloadUser()->getId()]),
            $em->getRepository(TrackELoginRecord::class)->count(['username' => self::USERNAME, 'success' => true]),
        ];
    }

    private function enableMfa(User $user): void
    {
        // Same storage format as AccountController::encryptTOTPSecret().
        $key = hash_hkdf('sha256', (string) $_ENV['APP_SECRET'], 32, 'chamilo:mfa:totp-secret:v1');
        $iv = random_bytes(openssl_cipher_iv_length('aes-256-cbc'));
        $ciphertext = openssl_encrypt(self::TOTP_SECRET, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

        $user
            ->setMfaEnabled(true)
            ->setMfaService('TOTP')
            ->setMfaSecret('v2:'.base64_encode($iv.$ciphertext))
        ;
        self::getContainer()->get(UserRepository::class)->updateUser($user);
    }
}
