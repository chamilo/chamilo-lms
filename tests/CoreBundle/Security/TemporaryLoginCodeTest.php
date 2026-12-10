<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Security;

use Chamilo\CoreBundle\Entity\TrackEDefault;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\ValidationToken;
use Chamilo\CoreBundle\EventListener\TemporaryLoginCodeListener;
use Chamilo\CoreBundle\Helpers\ValidationTokenHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Security\TemporaryLoginCodeService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * registration.user_temp_password: a session admin gives a learner who cannot log in a short code
 * from the registration page, and the learner logs in once with it instead of their password.
 * Whoever generates a code can log in as that user, so codes are limited to learners the session
 * admin can find, expire, work only once, never replace the user's password, and each use is logged.
 */
final class TemporaryLoginCodeTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testCodesAreEightCharactersThatAreEasyToTellApart(): void
    {
        $service = self::getContainer()->get(TemporaryLoginCodeService::class);
        $learner = $this->createLearner('tlc_format');

        for ($i = 0; $i < 30; $i++) {
            $this->assertMatchesRegularExpression('/^[2-9A-HKMNP-Z]{8}$/', $service->generate($learner)->getHash());
        }

        $this->assertCount(1, $this->findCodes($learner), 'A new code replaces the previous one.');
    }

    public function testTheSessionAdminGeneratesACodeThatTheRegistrationSearchThenShows(): void
    {
        $this->setSetting('user_temp_password', 'true');
        $this->setSetting('user_temp_password_limit', '600');
        $learner = $this->createLearner('tlc_generated');
        $this->client->loginUser($this->createUser('tlc_session_admin', '', '', 'ROLE_SESSION_MANAGER'));

        $this->client->jsonRequest('POST', '/admin/sessionadmin/users/'.$learner->getId().'/temp-password', [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true);

        $codes = $this->findCodes($learner);
        $this->assertCount(1, $codes);
        $this->assertSame($codes[0]->getHash(), $response['code']);
        $this->assertEqualsWithDelta(time() + 600, strtotime($response['expiresAt']), 5, 'The lifetime comes from user_temp_password_limit.');

        $row = $this->searchOnRegistrationPage('tlc_generated');
        $this->assertSame('tlc_generated', $row['username'], 'The learner logs in with this username, which the page shows instead of the email.');
        $this->assertTrue($row['tempPasswordAllowed']);
        $this->assertSame($response['code'], $row['tempPasswordCode'], 'The page shows the valid code instead of the button.');
    }

    public function testAnExpiredCodeGivesTheButtonBack(): void
    {
        $this->setSetting('user_temp_password', 'true');
        $this->setSetting('user_temp_password_limit', '');
        $learner = $this->createLearner('tlc_expired');
        $token = self::getContainer()->get(TemporaryLoginCodeService::class)->generate($learner);
        $token->setCreatedAt(new DateTime('-1801 seconds'));
        $this->getEntityManager()->flush();
        $this->client->loginUser($this->createUser('tlc_session_admin2', '', '', 'ROLE_SESSION_MANAGER'));

        $row = $this->searchOnRegistrationPage('tlc_expired');

        $this->assertNull($row['tempPasswordCode'], 'Without a lifetime, a code expires after 1800 seconds.');
    }

    public function testNoCodeForAnAccountWithMoreRightsThanALearner(): void
    {
        $this->setSetting('user_temp_password', 'true');
        $admin = $this->createUser('tlc_admin_target', '', '', 'ROLE_ADMIN');
        $this->client->loginUser($this->createUser('tlc_session_admin3', '', '', 'ROLE_SESSION_MANAGER'));

        $this->client->jsonRequest('POST', '/admin/sessionadmin/users/'.$admin->getId().'/temp-password', [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame([], $this->findCodes($admin));
        $this->assertFalse($this->searchOnRegistrationPage('tlc_admin_target')['tempPasswordAllowed']);
    }

    public function testNothingChangesWhileTheSettingIsOff(): void
    {
        $this->setSetting('user_temp_password', 'false');
        $learner = $this->createLearner('tlc_off');
        $this->client->loginUser($this->createUser('tlc_session_admin4', '', '', 'ROLE_SESSION_MANAGER'));

        $this->client->jsonRequest('POST', '/admin/sessionadmin/users/'.$learner->getId().'/temp-password', [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/admin/sessionadmin/users', ['lastname' => 'tlc_off']);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertFalse($response['tempPasswordEnabled']);
        $this->assertArrayNotHasKey('tempPasswordCode', $response['items'][0]);
    }

    public function testTheLearnerLogsInOnceWithTheCodeAndKeepsTheirPassword(): void
    {
        $this->setSetting('user_temp_password', 'true');
        $learner = $this->createLearner('tlc_login');
        $code = self::getContainer()->get(TemporaryLoginCodeService::class)->generate($learner)->getHash();

        $this->login('tlc_login', strtolower($code));
        $this->assertResponseIsSuccessful();
        $this->assertArrayNotHasKey('error', json_decode((string) $this->client->getResponse()->getContent(), true));

        $this->assertSame([], $this->findCodes($learner), 'The code is deleted once used.');
        $events = $this->getEntityManager()->getRepository(TrackEDefault::class)->findBy([
            'defaultEventType' => TemporaryLoginCodeListener::EVENT_TYPE,
            'defaultUserId' => $learner->getId(),
        ]);
        $this->assertCount(1, $events);
        $this->assertSame('tlc_login', json_decode($events[0]->getDefaultValue(), true)['username']);

        $this->client->restart();
        $this->login('tlc_login', $code);
        $this->assertResponseStatusCodeSame(401, 'A code works only once.');

        $this->login('tlc_login', 'tlc_login');
        $this->assertResponseIsSuccessful();
        $this->getEntityManager()->clear();
        $reloaded = self::getContainer()->get(UserRepository::class)->find($learner->getId());
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->assertTrue($hasher->isPasswordValid($reloaded, 'tlc_login'));
        $this->assertFalse($hasher->isPasswordValid($reloaded, $code), 'The code never becomes the password.');
    }

    /**
     * Accounts migrated from 1.11 keep an md5 or sha1 hash, which Symfony replaces with a hash of
     * the password typed at login: it must not hash the code in its place.
     */
    public function testAnOutdatedPasswordHashIsNotReplacedByTheCode(): void
    {
        $this->setSetting('user_temp_password', 'true');
        $learner = $this->createLearner('tlc_legacy');
        $legacyHash = self::getContainer()->get(PasswordHasherFactoryInterface::class)
            ->getPasswordHasher('legacy_md5')
            ->hash('tlc_legacy', $learner->getSalt())
        ;
        $learner->setPassword($legacyHash);
        $this->getEntityManager()->flush();
        $code = self::getContainer()->get(TemporaryLoginCodeService::class)->generate($learner)->getHash();

        $this->login('tlc_legacy', $code);
        $this->assertResponseIsSuccessful();

        $this->getEntityManager()->clear();
        $reloaded = self::getContainer()->get(UserRepository::class)->find($learner->getId());
        $this->assertSame($legacyHash, $reloaded->getPassword());
    }

    public function testTheUsualPasswordStillWorksAndLeavesTheCode(): void
    {
        $this->setSetting('user_temp_password', 'true');
        $learner = $this->createLearner('tlc_usual');
        self::getContainer()->get(TemporaryLoginCodeService::class)->generate($learner);

        $this->login('tlc_usual', 'tlc_usual');

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $this->findCodes($learner));
    }

    public function testTheCodeIsRefusedWhenExpiredOrWhenTheSettingIsOff(): void
    {
        $service = self::getContainer()->get(TemporaryLoginCodeService::class);
        $learner = $this->createLearner('tlc_refused');
        $code = $service->generate($learner)->getHash();
        $this->setSetting('user_temp_password', 'false');

        $this->login('tlc_refused', $code);
        $this->assertResponseStatusCodeSame(401, 'Setting off.');

        $this->setSetting('user_temp_password', 'true');
        $this->setSetting('user_temp_password_limit', '60');
        $this->findCodes($learner)[0]->setCreatedAt(new DateTime('-61 seconds'));
        $this->getEntityManager()->flush();

        $this->client->restart();
        $this->login('tlc_refused', $code);
        $this->assertResponseStatusCodeSame(401, 'Expired.');
    }

    public function testTheLoginAttemptsPageListsTheLoginsMadeWithACode(): void
    {
        $this->setSetting('user_temp_password', 'true');
        $learner = $this->createLearner('tlc_listed');
        $code = self::getContainer()->get(TemporaryLoginCodeService::class)->generate($learner)->getHash();
        $this->login('tlc_listed', $code);
        $this->assertResponseIsSuccessful();

        $this->client->restart();
        $this->client->loginUser($this->getUser('admin'));
        $crawler = $this->client->request('GET', '/admin/security/login-attempts');

        $this->assertResponseIsSuccessful();
        $heading = $crawler->filter('h2')->reduce(fn ($node): bool => 'Logins with a temporary password' === trim($node->text()));
        $this->assertCount(1, $heading);
        $this->assertStringContainsString('tlc_listed', $heading->nextAll()->filter('table')->first()->text());
    }

    private function createLearner(string $username): User
    {
        $learner = $this->createUser($username);
        $learner->setStatus(STUDENT)->setRoleFromStatus(STUDENT);
        self::getContainer()->get(UserRepository::class)->updateUser($learner);

        return $learner;
    }

    private function setSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('registration.'.$name, $value);
    }

    private function login(string $username, string $password): void
    {
        $this->client->jsonRequest('POST', '/login_json', ['username' => $username, 'password' => $password], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }

    /**
     * @return array<string, mixed>
     */
    private function searchOnRegistrationPage(string $lastname): array
    {
        $this->client->request('GET', '/admin/sessionadmin/users', ['lastname' => $lastname]);
        $this->assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertTrue($response['tempPasswordEnabled']);
        $this->assertCount(1, $response['items']);

        return $response['items'][0];
    }

    /**
     * @return ValidationToken[]
     */
    private function findCodes(User $user): array
    {
        return $this->getEntityManager()->getRepository(ValidationToken::class)->findBy([
            'type' => ValidationTokenHelper::TYPE_USER_TEMP_PASSWORD,
            'resourceId' => $user->getId(),
        ]);
    }
}
