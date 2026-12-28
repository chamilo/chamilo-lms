<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Login;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

use const JSON_THROW_ON_ERROR;

final class LostPasswordControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setting('registration.allow_lostpassword', 'true');
        $this->setting('profile.pass_reminder_custom_link', '');
        $this->setting('security.allow_captcha', 'false');
    }

    public function testVuePageIsServedWhenRecoveryIsEnabled(): void
    {
        $client = $this->anonymousClient();
        $client->request('GET', '/lost-password?normal=1');

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('text/html', (string) $client->getResponse()->headers->get('Content-Type'));
    }

    public function testVuePageAndDataAreForbiddenWhenRecoveryIsDisabled(): void
    {
        $this->setting('registration.allow_lostpassword', 'false');
        $client = $this->anonymousClient();

        $client->request('GET', '/lost-password?normal=1');
        $this->assertResponseStatusCodeSame(403);

        $client->request('GET', '/lost-password-data', [], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->assertResponseStatusCodeSame(403);
        self::assertArrayHasKey('error', json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));

        $response = $this->submit($client, ['user' => 'someone']);
        $this->assertResponseStatusCodeSame(403);
        self::assertArrayHasKey('error', $response);
    }

    public function testDataContainsOnlyPresentationData(): void
    {
        $client = $this->anonymousClient();
        $data = $this->getJson($client, '/lost-password-data');

        self::assertFalse($data['captcha']);
        self::assertNotEmpty($data['labels']['title']);
        self::assertNotEmpty($data['labels']['identifier']);
        self::assertNotEmpty($data['labels']['identifierHelp']);
        self::assertNotEmpty($data['labels']['submit']);
        self::assertArrayNotHasKey('passwordEncryption', $data);
        self::assertArrayNotHasKey('userResetPassword', $data);
    }

    public function testSafeCustomReminderLinkIsHonouredByPageAndDataEndpoints(): void
    {
        $customUrl = 'https://accounts.example.org/recover';
        $this->setting('profile.pass_reminder_custom_link', $customUrl);
        $client = $this->anonymousClient();

        $client->request('GET', '/lost-password?normal=1');
        $this->assertResponseRedirects($customUrl);

        self::ensureKernelShutdown();
        $client = self::createClient();
        $data = $this->getJson($client, '/lost-password-data');
        self::assertSame($customUrl, $data['redirectUrl']);

        $response = $this->submit($client, ['user' => 'someone']);
        $this->assertResponseIsSuccessful();
        self::assertSame($customUrl, $response['redirectUrl']);
    }

    public function testUnsafeCustomReminderLinkIsIgnored(): void
    {
        $this->setting('profile.pass_reminder_custom_link', '//evil.example.org/recover');
        $client = $this->anonymousClient();

        $client->request('GET', '/lost-password?normal=1');
        $this->assertResponseIsSuccessful();

        $data = $this->getJson($client, '/lost-password-data');
        self::assertArrayNotHasKey('redirectUrl', $data);
    }

    public function testSubmitRejectsAnEmptyIdentifier(): void
    {
        $client = $this->anonymousClient();
        $this->getJson($client, '/lost-password-data');

        $response = $this->submit($client, ['user' => '']);

        $this->assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('user', $response['fieldErrors']);
    }

    public function testCaptchaIsRequiredAndValidatedWhenLegacySettingIsEnabled(): void
    {
        $this->setting('security.allow_captcha', 'true');
        $client = $this->anonymousClient();

        $data = $this->getJson($client, '/lost-password-data');
        self::assertTrue($data['captcha']);

        $client->request('GET', '/login/captcha/image');
        $this->assertResponseIsSuccessful();

        $response = $this->submit($client, [
            'user' => 'someone',
            'captcha' => 'wrong-value',
        ]);

        $this->assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('captcha', $response['fieldErrors']);
    }

    public function testUnknownIdentifierGetsTheSameGenericSuccessShape(): void
    {
        $client = $this->anonymousClient();
        $this->getJson($client, '/lost-password-data');

        $response = $this->submit($client, ['user' => 'does-not-exist-'.uniqid()]);

        $this->assertResponseIsSuccessful();
        self::assertTrue($response['success']);
        self::assertNotEmpty($response['message']);
        self::assertArrayNotHasKey('user', $response);
        self::assertArrayNotHasKey('exists', $response);
    }

    public function testKnownAndUnknownIdentifiersAreNotToldApartByResponseTime(): void
    {
        self::bootKernel();
        $user = $this->createUser('lost_password_timing_'.uniqid());
        self::assertNotNull($user);
        $client = $this->anonymousClient();
        $this->getJson($client, '/lost-password-data');

        foreach ([$user->getUsername(), 'does-not-exist-'.uniqid()] as $identifier) {
            $startedAt = microtime(true);
            $response = $this->submit($client, ['user' => $identifier]);

            $this->assertResponseIsSuccessful();
            self::assertTrue($response['success']);
            self::assertGreaterThanOrEqual(1.5, microtime(true) - $startedAt);
        }
    }

    public function testLegacyLookupCanBeRestrictedToTheCurrentAccessUrl(): void
    {
        self::bootKernel();
        $mainUrl = $this->getAccessUrl();
        self::assertInstanceOf(AccessUrl::class, $mainUrl);

        $otherUrl = (new AccessUrl())
            ->setUrl('https://lost-password-scope-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($mainUrl)
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($otherUrl);

        $user = $this->createUser('lost_password_foreign_'.uniqid());
        self::assertNotNull($user);
        $username = $user->getUsername();
        $user->getPortals()->clear();
        $otherUrl->addUser($user);
        $this->getEntityManager()->flush();

        self::assertFalse(Login::get_user_accounts_by_username($username, (int) $mainUrl->getId()));
        self::assertIsArray(Login::get_user_accounts_by_username($username, (int) $otherUrl->getId()));
    }

    public function testAPasswordSentByMailMustBeChangedAtTheNextLogin(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
        $user = $this->createUser('lost_password_mailed_'.uniqid());
        self::assertNotNull($user);
        $token = bin2hex(random_bytes(32));
        $user->setConfirmationToken($token);
        $user->setPasswordRequestedAt(new DateTime());
        $this->getEntityManager()->flush();
        $request = Request::create('/main/auth/lostPassword.php');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);

        Login::reset_password('wrong-token', $user->getId(), true);
        self::assertFalse($user->mustChangePassword());

        Login::reset_password($token, $user->getId(), true);
        self::assertTrue($user->mustChangePassword());
        self::assertNull($user->getPasswordTemporaryExpiresAt());
    }

    private function setting(string $name, array|string $value): void
    {
        self::bootKernel();
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    private function anonymousClient(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return self::createClient();
    }

    /**
     * @return array<string, mixed>
     */
    private function getJson(KernelBrowser $client, string $url): array
    {
        $client->request('GET', $url, [], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $payload
     *
     * @return array<string, mixed>
     */
    private function submit(KernelBrowser $client, array $payload): array
    {
        $client->request('POST', '/lost-password-submit', $payload, [], [
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_ACCEPT' => 'application/json',
        ]);

        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
