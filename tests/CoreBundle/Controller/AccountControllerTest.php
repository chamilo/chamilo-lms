<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\UserUpdatedEvent;
use Chamilo\CoreBundle\Repository\TagRepository;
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
            'profile[current_password]' => 'admin',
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

    public function testEmailChangeRequiresTheCurrentPassword(): void
    {
        $client = static::createClient();
        $user = $this->createUser('email_no_password');
        $client->loginUser($user);

        $this->submitProfile($client, ['email' => 'new_address@example.com']);

        $this->assertFalse($client->getResponse()->isRedirection());
        $this->assertStringContainsString('Required field', (string) $client->getResponse()->getContent());
        $this->assertSame('email_no_password@example.com', $this->storedColumn($user, 'email'));
    }

    public function testEmailChangeIsRefusedWithAWrongPassword(): void
    {
        $client = static::createClient();
        $user = $this->createUser('email_wrong_password');
        $client->loginUser($user);

        $this->submitProfile($client, ['email' => 'new_address@example.com', 'current_password' => 'not-the-password']);
        $this->assertStringContainsString('The current password is incorrect', (string) $client->getResponse()->getContent());
        $this->assertSame('email_wrong_password@example.com', $this->storedColumn($user, 'email'));

        $this->submitProfile($client, ['email' => 'new_address@example.com', 'current_password' => 'email_wrong_password']);
        $this->assertResponseRedirects('/account/home');
        $this->assertSame('new_address@example.com', $this->storedColumn($user, 'email'));
    }

    /**
     * The form must not help to guess the password of an open session.
     */
    public function testPasswordAttemptsAreLimited(): void
    {
        $client = static::createClient();
        $user = $this->createUser('email_guess');
        $client->loginUser($user);

        for ($i = 0; $i < 5; $i++) {
            $this->submitProfile($client, ['email' => 'new_address@example.com', 'current_password' => 'guess'.$i]);
        }
        $this->submitProfile($client, ['email' => 'new_address@example.com', 'current_password' => 'email_guess']);

        $this->assertStringContainsString('Too many authentication attempts', (string) $client->getResponse()->getContent());
        $this->assertSame('email_guess@example.com', $this->storedColumn($user, 'email'));
    }

    public function testEmailChangeNeedsNoPasswordWhenTheSettingAllowsIt(): void
    {
        $client = static::createClient();
        $this->saveProfileSettings(['allow_users_to_change_email_with_no_password' => 'true']);
        $user = $this->createUser('email_free');
        $client->loginUser($user);

        $client->request('GET', '/account/edit');
        $this->assertSelectorNotExists('[name="profile[current_password]"]');

        $this->submitProfile($client, ['email' => 'new_address@example.com']);
        $this->assertResponseRedirects('/account/home');
        $this->assertSame('new_address@example.com', $this->storedColumn($user, 'email'));
    }

    public function testOtherFieldsAreSavedWithoutThePassword(): void
    {
        $client = static::createClient();
        $user = $this->createUser('phone_only');
        $client->loginUser($user);

        $this->submitProfile($client, ['phone' => '555-0100']);

        $this->assertResponseRedirects('/account/home');
        $this->assertSame('555-0100', $this->storedColumn($user, 'phone'));
    }

    public function testInvalidOrTakenUsernameIsRefused(): void
    {
        $client = static::createClient();
        $this->createUser('username_taken');
        $user = $this->createUser('username_mine');
        $client->loginUser($user);

        $refused = [
            'not valid!' => 'Your login can only contain letters, numbers and _.-',
            '' => 'Your login can only contain letters, numbers and _.-',
            str_repeat('a', User::USERNAME_MAX_LENGTH + 1) => 'The login needs to be maximum 100 characters long',
            'username_taken' => 'This value is already used.',
        ];
        foreach ($refused as $username => $message) {
            $this->submitProfile($client, ['login' => $username]);
            // The next request also proves that a refused username does not close the session.
            $this->assertResponseIsSuccessful();
            $this->assertStringContainsString($message, (string) $client->getResponse()->getContent());
            $this->assertSame('username_mine', $this->storedColumn($user, 'username'));
        }

        $this->submitProfile($client, ['login' => 'username_new']);
        $this->assertResponseRedirects('/account/home');
        $this->assertSame('username_new', $this->storedColumn($user, 'username'));
    }

    public function testUsernameFollowsTheEmailWhenLoginIsEmail(): void
    {
        $client = static::createClient();
        $this->saveProfileSettings(['login_is_email' => 'true', 'allow_users_to_change_email_with_no_password' => 'true']);
        $this->createUser('taken@example.com', '', 'someone_else@example.com');
        $user = $this->createUser('mine@example.com', '', 'mine@example.com');
        $client->loginUser($user);

        $client->request('GET', '/account/edit');
        $this->assertSelectorExists('[name="profile[login]"][disabled]');

        $this->submitProfile($client, ['email' => 'taken@example.com']);
        $this->assertStringContainsString('This login is already in use', (string) $client->getResponse()->getContent());
        $this->assertSame('mine@example.com', $this->storedColumn($user, 'email'));

        $this->submitProfile($client, ['email' => 'renamed@example.com', 'login' => 'ignored']);
        $this->assertResponseRedirects('/account/home');
        $this->assertSame('renamed@example.com', $this->storedColumn($user, 'email'));
        $this->assertSame('renamed@example.com', $this->storedColumn($user, 'username'));
    }

    public function testReadOnlyExtraFieldKeepsItsValue(): void
    {
        $client = static::createClient();
        $user = $this->createUser('extra_readonly');
        $editable = $this->createExtraField('profile_editable', ExtraField::FIELD_TYPE_TEXT, $user, 'before');
        $readOnly = $this->createExtraField('profile_readonly', ExtraField::FIELD_TYPE_TEXT, $user, 'before');
        $hidden = $this->createExtraField('profile_hidden', ExtraField::FIELD_TYPE_TEXT, $user, 'before');
        $this->saveProfileSettings([
            'profile_fields_visibility' => '{"options":{"firstname":true,"profile_editable":true,"profile_readonly":false}}',
        ]);
        $client->loginUser($user);

        $this->submitProfile($client, ['extra_fields' => [
            'profile_editable' => 'after',
            'profile_readonly' => 'after',
        ]]);
        $this->assertResponseRedirects('/account/home');
        $this->assertSame(['after'], $this->storedExtraValues($editable, $user));
        $this->assertSame(['before'], $this->storedExtraValues($readOnly, $user));

        // The form does not have this field, so it refuses the whole request.
        $this->submitProfile($client, ['extra_fields' => ['profile_editable' => 'again', 'profile_hidden' => 'after']]);
        $this->assertSame(['after'], $this->storedExtraValues($editable, $user));
        $this->assertSame(['before'], $this->storedExtraValues($hidden, $user));
    }

    public function testAcceptedConditionKeepsItsValue(): void
    {
        $client = static::createClient();
        $user = $this->createUser('extra_condition');
        $condition = $this->createExtraField('profile_gdpr', ExtraField::FIELD_TYPE_CHECKBOX, $user, '1');
        $this->saveProfileSettings([
            'profile_fields_visibility' => '{"options":{"firstname":true,"profile_gdpr":true}}',
            'show_conditions_to_user' => '{"conditions":[{"variable":"profile_gdpr","display_text":"Terms","text_area":"Text"}]}',
        ]);
        $client->loginUser($user);

        $client->request('GET', '/account/edit');
        $this->assertSelectorExists('[name="profile[extra_fields][profile_gdpr]"][disabled]');

        $this->submitProfile($client, ['extra_fields' => ['profile_gdpr' => '0']]);
        $this->assertResponseRedirects('/account/home');
        $this->assertSame(['1'], $this->storedExtraValues($condition, $user));
    }

    public function testInvalidFormSavesNoExtraField(): void
    {
        $client = static::createClient();
        $user = $this->createUser('extra_invalid');
        $field = $this->createExtraField('profile_text', ExtraField::FIELD_TYPE_TEXT, $user, 'before');
        $this->saveProfileSettings([
            'profile_fields_visibility' => '{"options":{"firstname":true,"email":true,"profile_text":true}}',
        ]);
        $client->loginUser($user);

        $this->submitProfile($client, ['email' => 'not an address', 'extra_fields' => ['profile_text' => 'after']]);

        $this->assertFalse($client->getResponse()->isRedirection());
        $this->assertSame(['before'], $this->storedExtraValues($field, $user));
    }

    /**
     * Each type keeps the format that the rest of the platform reads.
     */
    public function testExtraFieldsKeepTheirStorageFormat(): void
    {
        $client = static::createClient();
        $user = $this->createUser('extra_formats');
        $checkbox = $this->createExtraField('profile_check', ExtraField::FIELD_TYPE_CHECKBOX, $user, '1');
        $date = $this->createExtraField('profile_date', ExtraField::FIELD_TYPE_DATE, $user, '2020-01-01');
        $multiple = $this->createExtraField('profile_multiple', ExtraField::FIELD_TYPE_SELECT_MULTIPLE, $user, 'a', ['a', 'b', 'c']);
        $tags = $this->createExtraField('profile_tags', ExtraField::FIELD_TYPE_TAG);
        $this->saveProfileSettings([
            'profile_fields_visibility' => '{"options":{"profile_check":true,"profile_date":true,"profile_multiple":true,"profile_tags":true}}',
        ]);
        $client->loginUser($user);

        $this->submitProfile($client, ['extra_fields' => [
            'profile_date' => '2026-12-31',
            'profile_multiple' => ['a', 'c'],
            'profile_tags' => ['chess'],
        ]]);

        $this->assertResponseRedirects('/account/home');
        $this->assertSame(['0'], $this->storedExtraValues($checkbox, $user));
        $this->assertSame(['2026-12-31'], $this->storedExtraValues($date, $user));
        $this->assertSame(['a', 'c'], $this->storedExtraValues($multiple, $user));
        $this->assertSame('chess', $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT t.tag FROM tag t INNER JOIN user_rel_tag r ON r.tag_id = t.id WHERE t.field_id = ? AND r.user_id = ?',
            [$tags->getId(), $user->getId()]
        ));

        $client->request('GET', '/account/edit');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount(2, '[name="profile[extra_fields][profile_multiple][]"] option[selected]');
    }

    public function testPortfolioFieldsFollowTheSetting(): void
    {
        $client = static::createClient();
        $user = $this->createUser('portfolio_user');
        $client->loginUser($user);

        $this->saveProfileSettings(['extended_profile' => 'false']);
        $client->request('GET', '/account/edit');
        $this->assertResponseIsSuccessful();
        foreach (['competences', 'diplomas', 'teach', 'openarea'] as $field) {
            $this->assertSelectorNotExists('[name="profile['.$field.']"]');
        }

        $this->saveProfileSettings(['extended_profile' => 'true']);
        $texts = [
            'competences' => '<p>Chess</p>',
            'diplomas' => '<p>Master</p>',
            'teach' => '<p>Openings</p>',
            'openarea' => '<p>Hello</p>',
        ];
        $this->submitProfile($client, $texts);

        $this->assertResponseRedirects('/account/home');
        $this->assertSame($texts, $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT competences, diplomas, teach, openarea FROM user WHERE id = ?',
            [$user->getId()]
        ));

        $client->request('GET', '/account/edit');
        $this->assertSelectorTextContains('textarea[name="profile[teach]"]', '<p>Openings</p>');
    }

    /**
     * Other users read these texts, on the about page of a course for example.
     */
    public function testPortfolioHtmlIsCleaned(): void
    {
        $client = static::createClient();
        $this->saveProfileSettings(['extended_profile' => 'true']);
        $user = $this->createUser('portfolio_html');
        $client->loginUser($user);

        $this->submitProfile($client, [
            'openarea' => '<p>Hello <strong>you</strong></p><script>alert(1)</script><a href="#" onclick="alert(2)">x</a>',
        ]);

        $this->assertResponseRedirects('/account/home');
        $stored = (string) $this->storedColumn($user, 'openarea');
        $this->assertStringContainsString('<strong>you</strong>', $stored);
        $this->assertStringNotContainsString('<script', $stored);
        $this->assertStringNotContainsString('onclick', $stored);
    }

    public function testVisibleExtraFieldsAppearWithoutTheVisibilitySetting(): void
    {
        $client = static::createClient();
        $user = $this->createUser('extra_visible');
        $open = $this->createExtraField('profile_open', ExtraField::FIELD_TYPE_TEXT, $user, 'before');
        $frozen = $this->createExtraField('profile_frozen', ExtraField::FIELD_TYPE_TEXT, $user, 'before');
        $boxes = $this->createExtraField('profile_boxes', ExtraField::FIELD_TYPE_CHECKBOX, $user, 'a', ['a', 'b', 'c']);
        $frozen->setChangeable(false);
        $this->getEntityManager()->flush();
        $this->saveProfileSettings(['profile_fields_visibility' => '']);
        $client->loginUser($user);

        $client->request('GET', '/account/edit');
        $this->assertSelectorExists('[name="profile[extra_fields][profile_open]"]:not([disabled])');
        $this->assertSelectorExists('[name="profile[extra_fields][profile_frozen]"][disabled]');
        $this->assertSelectorCount(1, '[name="profile[extra_fields][profile_boxes][]"][checked]');

        $this->submitProfile($client, ['extra_fields' => [
            'profile_open' => 'after',
            'profile_frozen' => 'after',
            'profile_boxes' => ['b', 'c'],
        ]]);

        $this->assertResponseRedirects('/account/home');
        $this->assertSame(['after'], $this->storedExtraValues($open, $user));
        $this->assertSame(['before'], $this->storedExtraValues($frozen, $user));
        $this->assertSame(['b', 'c'], $this->storedExtraValues($boxes, $user));
    }

    /**
     * Internal data, such as the identifiers of other systems, is kept in fields that the user must not see or write.
     */
    public function testHiddenExtraFieldsDoNotAppear(): void
    {
        $client = static::createClient();
        $user = $this->createUser('extra_hidden');
        $hidden = $this->createExtraField('profile_hidden', ExtraField::FIELD_TYPE_TEXT, $user, 'before');
        $hidden->setVisibleToSelf(false);
        $this->getEntityManager()->flush();
        $this->saveProfileSettings(['profile_fields_visibility' => '']);
        $client->loginUser($user);

        $client->request('GET', '/account/edit');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[name="profile[extra_fields][profile_hidden]"]');

        $this->submitProfile($client, ['extra_fields' => ['profile_hidden' => 'after']]);
        $this->assertSame(['before'], $this->storedExtraValues($hidden, $user));
    }

    public function testTagsAreAddedAndRemovedOnSave(): void
    {
        $client = static::createClient();
        $user = $this->createUser('tag_user');
        $other = $this->createUser('tag_other');
        $field = $this->createExtraField('profile_tags', ExtraField::FIELD_TYPE_TAG);
        static::getContainer()->get(TagRepository::class)->addTagToUser($field, $other, 'chess');
        $this->saveProfileSettings(['profile_fields_visibility' => '']);
        $client->loginUser($user);

        $this->submitProfile($client, ['extra_fields' => ['profile_tags' => ['chess', 'café']]]);
        $this->assertResponseRedirects('/account/home');
        $this->assertSame(['café' => 1, 'chess' => 2], $this->storedTags($field, $user));

        // For the database "cafe" is the tag "café", so the user must keep it.
        $this->submitProfile($client, ['extra_fields' => ['profile_tags' => ['cafe', 'go']]]);
        $this->assertSame(['café' => 1, 'go' => 1], $this->storedTags($field, $user));
        $this->assertSame(['chess' => 1], $this->storedTags($field, $other));

        // A browser sends nothing for an empty list.
        $this->submitProfile($client, ['extra_fields' => []]);
        $this->assertResponseRedirects('/account/home');
        $this->assertSame([], $this->storedTags($field, $user));
    }

    public function testUnsubscribeLinkFollowsTheSetting(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('unsubscribe_user'));
        $settings = static::getContainer()->get(SettingsManager::class);
        $settings->setUrl($this->getAccessUrl());

        $settings->updateSetting('registration.platform_unsubscribe_allowed', 'false');
        $client->request('GET', '/account/edit');
        $this->assertSelectorNotExists('a[href="/account/unsubscribe"]');

        $settings->updateSetting('registration.platform_unsubscribe_allowed', 'true');
        $client->request('GET', '/account/edit');
        $this->assertSelectorExists('a[href="/account/unsubscribe"]');
    }

    public function testTheUserDeletesTheirOwnAccountOnlyWhenTheSettingAllowsIt(): void
    {
        $client = static::createClient();
        $user = $this->createUser('unsubscribe_me');
        $teacher = $this->createUser('unsubscribe_teacher');
        $course = $this->createCourse('unsubscribe_course');
        $course->addUserAsTeacher($teacher);
        $this->getEntityManager()->persist($course);
        $this->getEntityManager()->flush();
        $settings = static::getContainer()->get(SettingsManager::class);
        $settings->setUrl($this->getAccessUrl());
        $active = fn (User $account): int => (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT active FROM user WHERE id = ?', [$account->getId()]);

        $client->request('GET', '/account/unsubscribe');
        $this->assertFalse($client->getResponse()->isSuccessful(), 'Nobody is logged in.');

        $client->loginUser($user);
        $settings->updateSetting('registration.platform_unsubscribe_allowed', 'false');
        $client->request('POST', '/account/unsubscribe');
        $this->assertResponseStatusCodeSame(403);

        $settings->updateSetting('registration.platform_unsubscribe_allowed', 'true');
        $client->request('POST', '/account/unsubscribe');
        $this->assertResponseStatusCodeSame(403, 'The token is required.');
        $this->assertSame(User::ACTIVE, $active($user));

        // The only teacher of a course cannot leave it alone.
        $client->loginUser($teacher);
        $client->submit($client->request('GET', '/account/unsubscribe')->filter('button[name="submit"]')->form());
        $this->assertResponseRedirects('/account/unsubscribe');
        $this->assertSame(User::ACTIVE, $active($teacher));

        $client->loginUser($user);
        $client->submit($client->request('GET', '/account/unsubscribe')->filter('button[name="submit"]')->form());
        $this->assertResponseRedirects('/login');
        $this->assertSame(User::SOFT_DELETED, $active($user));
        $client->request('GET', '/account/edit');
        $this->assertFalse($client->getResponse()->isSuccessful(), 'The session is closed.');
    }

    public function testNameIsEscaped(): void
    {
        $client = static::createClient();
        $user = $this->createUser('escaped_name');
        $user->setFirstname('<b id="injected">x</b>');
        $this->getEntityManager()->flush();
        $client->loginUser($user);

        $client->request('GET', '/account/edit');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#injected');
    }

    public function testUpdateDispatchesTheUserUpdatedEvent(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $user = $this->createUser('event_user');
        $client->loginUser($user);

        $events = [];
        $connection = $this->getEntityManager()->getConnection();
        static::getContainer()->get('event_dispatcher')->addListener(
            Events::USER_UPDATED,
            static function (UserUpdatedEvent $event) use (&$events, $connection, $user): void {
                $events[] = [
                    $event->getType(),
                    $event->getUser()?->getId(),
                    $connection->fetchOne('SELECT phone FROM user WHERE id = ?', [$user->getId()]),
                ];
            }
        );

        $phoneBefore = $this->storedColumn($user, 'phone');
        $this->submitProfile($client, ['email' => 'not an address', 'phone' => '555-0199']);
        $this->assertSame([], $events, 'A refused form is not an update.');

        $this->submitProfile($client, ['phone' => '555-0199']);
        $this->assertSame([
            [AbstractEvent::TYPE_PRE, null, $phoneBefore],
            [AbstractEvent::TYPE_POST, $user->getId(), '555-0199'],
        ], $events);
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

    private function submitTheme(KernelBrowser $client, string $theme): void
    {
        $this->submitProfile($client, ['theme' => $theme]);
    }

    /**
     * Posts the raw values, so that a value the form does not offer reaches the server too.
     *
     * @param array<string, mixed> $changes
     */
    private function submitProfile(KernelBrowser $client, array $changes): void
    {
        $crawler = $client->request('GET', '/account/edit');
        $values = $crawler->selectButton('Update profile')->form()->getPhpValues();
        $values['profile'] = array_merge($values['profile'], $changes);
        $client->request('POST', '/account/edit', $values);
    }

    /**
     * @param list<string> $options
     */
    private function createExtraField(
        string $variable,
        int $type,
        ?User $user = null,
        string $value = '',
        array $options = [],
    ): ExtraField {
        $em = $this->getEntityManager();
        $field = (new ExtraField())
            ->setItemType(ExtraField::USER_FIELD_TYPE)
            ->setValueType($type)
            ->setVariable($variable)
            ->setDisplayText($variable)
            ->setVisibleToSelf(true)
            ->setChangeable(true)
        ;
        $em->persist($field);
        foreach ($options as $option) {
            $em->persist((new ExtraFieldOptions())->setField($field)->setDisplayText($option)->setValue($option));
        }
        if (null !== $user) {
            $em->persist((new ExtraFieldValues())->setField($field)->setItemId((int) $user->getId())->setFieldValue($value));
        }
        $em->flush();
        // Loads the options, which were not added from the side of the field.
        $em->refresh($field);

        return $field;
    }

    /**
     * @return list<string|null>
     */
    private function storedExtraValues(ExtraField $field, User $user): array
    {
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT field_value FROM extra_field_values WHERE field_id = ? AND item_id = ? ORDER BY id',
            [$field->getId(), $user->getId()]
        );
    }

    /**
     * @return array<string, int> tag => number of users that have it
     */
    private function storedTags(ExtraField $field, User $user): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            'SELECT t.tag, t.count FROM tag t INNER JOIN user_rel_tag r ON r.tag_id = t.id WHERE t.field_id = ? AND r.user_id = ? ORDER BY t.tag',
            [$field->getId(), $user->getId()]
        );
    }

    private function storedTheme(User $user): ?string
    {
        return $this->storedColumn($user, 'theme');
    }

    /**
     * @param 'email'|'openarea'|'phone'|'theme'|'username' $column
     */
    private function storedColumn(User $user, string $column): ?string
    {
        return $this->getEntityManager()->getConnection()->fetchOne("SELECT $column FROM user WHERE id = ?", [$user->getId()]);
    }
}
