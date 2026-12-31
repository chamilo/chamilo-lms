<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class AccountControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testEdit(): void
    {
        $client = static::createClient();

        $admin = $this->getUser('admin');

        $client->loginUser($admin);

        $client->request('GET', '/account/edit');
        $this->assertResponseIsSuccessful();

        $client->submitForm('Update profile', [
            'profile[firstname]' => 'admin firstname',
            'profile[email]' => 'test@example.com',
            'profile[locale]' => 'es',
            // 'profile[mail_notify_invitation]' => 1,
        ]);
        $this->assertResponseRedirects('/account/home');

        $client->request('GET', '/account/edit');
        $this->assertStringContainsString('admin firstname', $client->getResponse()->getContent());
    }

    public function testEditNoLogin(): void
    {
        $client = static::createClient();

        $client->request('GET', '/account/edit');
        $this->assertResponseStatusCodeSame(302);
    }

    public function testThemeIsHiddenWhenTheSettingIsOff(): void
    {
        $client = static::createClient();
        $this->saveProfileSettings(['user_selected_theme' => 'false']);
        $client->loginUser($this->createUser('theme_off'));

        $client->request('GET', '/account/edit');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[name="profile[theme]"]');
    }

    public function testUserSelectsAnInstalledThemeAndGoesBackToThePlatformTheme(): void
    {
        $client = static::createClient();
        $this->saveProfileSettings(['user_selected_theme' => 'true']);
        $user = $this->createUser('theme_on');
        $client->loginUser($user);

        $this->submitTheme($client, 'chamilo');
        $this->assertResponseRedirects('/account/home');
        $this->assertSame('chamilo', $this->storedTheme($user));

        $client->request('GET', '/account/edit');
        $this->assertSelectorExists('[name="profile[theme]"] option[value="chamilo"][selected]');

        $this->submitTheme($client, '');
        $this->assertResponseRedirects('/account/home');
        $this->assertNull($this->storedTheme($user));
    }

    /**
     * The value becomes a directory name of the themes storage: only an installed theme is accepted.
     */
    public function testUnknownThemeIsRefused(): void
    {
        $client = static::createClient();
        $this->saveProfileSettings(['user_selected_theme' => 'true']);
        $user = $this->createUser('theme_unknown');
        $client->loginUser($user);

        $this->submitTheme($client, '../chamilo');

        $this->assertFalse($client->getResponse()->isRedirection());
        $this->assertNull($this->storedTheme($user));
    }

    public function testThemeIsReadOnlyWhenItIsNotChangeable(): void
    {
        $client = static::createClient();
        $this->saveProfileSettings(['user_selected_theme' => 'true', 'changeable_options' => ['name', 'email', 'language']]);
        $user = $this->createUser('theme_frozen');
        $client->loginUser($user);

        $client->request('GET', '/account/edit');
        $this->assertSelectorExists('[name="profile[theme]"][disabled]');

        $this->submitTheme($client, 'chamilo');

        $this->assertNull($this->storedTheme($user));
    }

    /**
     * A theme can be removed, or belong to another access URL: the profile must still open and save.
     */
    public function testStoredThemeThatIsNotInstalledDoesNotBlockTheProfile(): void
    {
        $client = static::createClient();
        $this->saveProfileSettings(['user_selected_theme' => 'true']);
        $user = $this->createUser('theme_removed');
        $user->setTheme('removed-theme');
        $this->getEntityManager()->flush();
        $client->loginUser($user);

        $client->request('GET', '/account/edit');
        $this->assertResponseIsSuccessful();
        $client->submitForm('Update profile');

        $this->assertResponseRedirects('/account/home');
        $this->assertNull($this->storedTheme($user));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function saveProfileSettings(array $values): void
    {
        $settings = static::getContainer()->get(SettingsManager::class);
        $settings->setUrl($this->getAccessUrl());
        foreach ($values as $name => $value) {
            $settings->updateSetting('profile.'.$name, $value);
        }
    }

    /**
     * Posts the raw values, so that a value the list does not offer reaches the server too.
     */
    private function submitTheme(KernelBrowser $client, string $theme): void
    {
        $crawler = $client->request('GET', '/account/edit');
        $values = $crawler->selectButton('Update profile')->form()->getPhpValues();
        $values['profile']['theme'] = $theme;
        $client->request('POST', '/account/edit', $values);
    }

    private function storedTheme(User $user): ?string
    {
        return $this->getEntityManager()->getConnection()->fetchOne('SELECT theme FROM user WHERE id = ?', [$user->getId()]);
    }
}
