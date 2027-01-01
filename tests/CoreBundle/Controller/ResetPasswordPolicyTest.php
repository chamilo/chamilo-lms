<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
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

    private const REQUIREMENTS = '{"min":{"length":8,"lowercase":2,"uppercase":2,"numeric":3,"specials":2}}';

    /**
     * @dataProvider passwords
     */
    public function testTheNewPasswordFollowsThePolicy(string $password, bool $check, bool $accepted): void
    {
        $client = self::createClient();
        $this->requirements($check);
        $user = $this->createUser('reset_policy_'.uniqid());
        self::assertNotNull($user);
        $token = self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user)->getToken();

        $client->request('GET', '/reset-password/reset/'.$token);
        self::assertResponseRedirects('/reset-password/reset');
        // On 2.0 the form has a session CSRF token, so it is read from the page.
        $token = $client->followRedirect()->filter('input[name="change_password_form[_token]"]')->attr('value');
        $client->request('POST', '/reset-password/reset', ['change_password_form' => [
            'plainPassword' => ['first' => $password, 'second' => $password],
            '_token' => $token,
        ]], [], ['HTTP_ORIGIN' => 'http://localhost']);

        $accepted ? self::assertResponseRedirects() : self::assertSelectorTextContains('form', 'Password must');
        $this->getEntityManager()->clear();
        $user = $this->getEntityManager()->find(User::class, $user->getId());
        self::assertSame($accepted, self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $password));
    }

    /**
     * @dataProvider passwords
     */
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
