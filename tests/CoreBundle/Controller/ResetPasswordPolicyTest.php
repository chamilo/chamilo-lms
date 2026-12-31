<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * Who forgot the password chooses a new one that has every requirement of the platform, and in the amounts asked.
 */
final class ResetPasswordPolicyTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string REQUIREMENTS = '{"min":{"length":8,"lowercase":2,"uppercase":2,"numeric":3,"specials":2}}';

    #[DataProvider('passwords')]
    public function testTheNewPasswordFollowsThePolicy(string $password, bool $check, bool $accepted): void
    {
        $client = self::createClient();
        $this->requirements($check);
        $user = $this->createUser('reset_policy_'.uniqid());
        self::assertNotNull($user);
        $token = self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user)->getToken();

        $client->request('GET', '/reset-password/reset/'.$token);
        self::assertResponseRedirects('/reset-password/reset');
        // Stateless form CSRF: the placeholder token is accepted when the Origin matches the Host.
        $client->request('POST', '/reset-password/reset', ['change_password_form' => [
            'plainPassword' => ['first' => $password, 'second' => $password],
            '_token' => 'csrf-token',
        ]], [], ['HTTP_ORIGIN' => 'http://localhost']);

        $accepted ? self::assertResponseRedirects() : self::assertSelectorTextContains('form', 'Password must');
        $this->getEntityManager()->clear();
        $user = $this->getEntityManager()->find(User::class, $user->getId());
        self::assertSame($accepted, self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $password));
    }

    /**
     * A reset changes the password, so the date of the last change must be the date of the reset.
     */
    public function testAPasswordResetSavesItsDate(): void
    {
        $client = self::createClient();
        $this->requirements(false);
        $user = $this->createUser('reset_date');
        self::assertNotNull($user);
        $user->setPasswordUpdatedAt(new DateTime('2020-01-02 03:04:05'));
        $this->getEntityManager()->flush();
        $token = self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user)->getToken();

        $client->request('GET', '/reset-password/reset/'.$token);
        $client->request('POST', '/reset-password/reset', ['change_password_form' => [
            'plainPassword' => ['first' => 'abCD123#!', 'second' => 'abCD123#!'],
            '_token' => 'csrf-token',
        ]], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();

        $this->getEntityManager()->clear();
        $user = $this->getEntityManager()->find(User::class, $user->getId());
        self::assertEqualsWithDelta(time(), $user->getPasswordUpdatedAt()?->getTimestamp(), 60);
    }

    #[DataProvider('passwords')]
    public function testTheLegacyFormsFollowTheSamePolicy(string $password, bool $check, bool $accepted): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        $request = Request::create('/main/auth/reset.php', 'POST');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        $this->requirements(true);

        self::assertSame($accepted && $check, api_check_password($password));
    }

    public static function passwords(): iterable
    {
        yield 'everything' => ['abCD123#!', true, true];

        yield 'few digits' => ['abCDef12#!', true, false];

        yield 'few lowercase' => ['aBCDE123#!', true, false];

        yield 'few uppercase' => ['abcdE123#!', true, false];

        yield 'few special characters' => ['abCDE123#', true, false];

        yield 'short' => ['abCD12#', true, false];

        yield 'the platform does not check it' => ['abcdef', false, true];
    }

    private function requirements(bool $check): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('security.check_password', $check ? 'true' : 'false');
        $settings->updateSetting('security.password_requirements', self::REQUIREMENTS);
    }
}
