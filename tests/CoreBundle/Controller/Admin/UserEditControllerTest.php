<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class UserEditControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    #[DataProvider('requiredProfileFields')]
    public function testEmailIsRequiredOnlyWhenTheSettingListsIt(array $fields, bool $required): void
    {
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        static::getContainer()->get(SettingsManager::class)->updateSetting('registration.required_profile_fields', $fields);
        $target = $this->createUser('user_edit_no_email');

        $client->request('GET', '/admin/user-edit-data', ['user_id' => $target->getId()], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertSame($required, $data['emailRequired']);

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => 'No',
                'lastname' => 'Email',
                'email' => '',
                'username' => 'user_edit_no_email',
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '0',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );
        $this->assertResponseStatusCodeSame($required ? 400 : 200);
    }

    public static function requiredProfileFields(): iterable
    {
        yield 'email listed' => [['officialcode', 'email'], true];

        yield 'email not listed' => [['officialcode'], false];

        yield 'nothing listed' => [[], false];
    }

    public function testDataEndpointAsAdmin(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        $target = $this->createUser('user_edit_ctrl_target_data');

        $client->request('GET', '/admin/user-edit-data', ['user_id' => $target->getId()], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertSame($target->getId(), $data['user']['id']);
        $this->assertArrayHasKey('roleOptions', $data);
        $this->assertArrayHasKey('studentBossOptions', $data);
    }

    public function testDataEndpointDeniedForStudent(): void
    {
        $client = static::createClient();
        $student = $this->createUser('user_edit_ctrl_student');
        $client->loginUser($student);
        $target = $this->createUser('user_edit_ctrl_target_denied');

        $client->request('GET', '/admin/user-edit-data', ['user_id' => $target->getId()], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testEditNonExistentUserReturns404(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));

        $client->request('GET', '/admin/user-edit-data', ['user_id' => 999999999], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testAdminEditingOwnAccountSucceeds(): void
    {
        // admin/user_edit.php is an admin-only tool (api_protect_admin_script(true) never
        // exempts self-edits) -- the "self" bypass only affects the escalation check inside
        // it, once an already-admitted admin/session-admin edits their own row.
        $client = static::createClient();
        $self = $this->createUser('user_edit_ctrl_self', '', '', 'ROLE_ADMIN');
        $client->loginUser($self);

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $self->getId(),
                'firstname' => 'SelfEdited',
                'lastname' => $self->getLastname(),
                'email' => $self->getEmail(),
                'username' => $self->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'resetPassword' => '0',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertTrue($data['success']);
    }

    public function testTheAuthenticationMethodsAreSavedWithoutANewPassword(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        $target = $this->createUser('user_edit_auth_sources');
        $url = static::getContainer()->get(AccessUrlHelper::class)->getCurrent();
        $target->removeAuthSources()->addAuthSourceByAuthentication(UserAuthSource::LDAP, $url);
        $this->getEntityManager()->flush();
        $password = $target->getPassword();
        $payload = [
            'user_id' => $target->getId(),
            'firstname' => 'Auth',
            'lastname' => 'Source',
            'email' => $target->getEmail(),
            'username' => 'user_edit_auth_sources',
            'authSource' => ['platform'],
            'roles' => ['ROLE_STUDENT'],
            'locale' => 'en_US',
            'sendMail' => '0',
            'active' => '1',
            'resetPassword' => '0',
        ];

        $client->request('POST', '/admin/user-edit-action', $payload, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->assertResponseIsSuccessful();
        $saved = $this->getEntityManager()->getConnection();
        // LDAP is not enabled here: the form does not show it, so nobody has removed it.
        $this->assertEqualsCanonicalizing([UserAuthSource::LDAP, UserAuthSource::PLATFORM], $saved->fetchFirstColumn(
            'SELECT authentication FROM user_auth_source WHERE user_id = ?',
            [$target->getId()]
        ));
        $this->assertSame($password, $saved->fetchOne('SELECT password FROM user WHERE id = ?', [$target->getId()]));
    }

    public function testUpdateAsAdminSucceeds(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        $target = $this->createUser('user_edit_ctrl_target_update');

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => 'UpdatedFirst',
                'lastname' => 'UpdatedLast',
                'email' => $target->getEmail(),
                'username' => $target->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '0',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();

        $em = $this->getEntityManager();
        $em->clear();
        $refreshed = $em->getRepository(User::class)->find($target->getId());
        $this->assertSame('UpdatedFirst', $refreshed->getFirstname());
        $this->assertSame('UpdatedLast', $refreshed->getLastname());
    }

    public function testSingleCheckboxExtraFieldIsShownAndKept(): void
    {
        // A checkbox without options is a switch: the form posts "1" or "0". Reading it as an array threw a 400,
        // and a stored 1 was shown as unchecked and lost on the next save.
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        $target = $this->createUser('user_edit_ctrl_switch');
        $em = $this->getEntityManager();
        $em->persist(
            (new ExtraField())
                ->setItemType(ExtraField::USER_FIELD_TYPE)
                ->setValueType(ExtraField::FIELD_TYPE_CHECKBOX)
                ->setVariable('edit_switch_x')
                ->setDisplayText('Edit switch X')
                ->setVisibleToSelf(true)
                ->setChangeable(true)
                ->setFilter(false)
        );
        $em->flush();

        foreach (['1', '0', '1'] as $value) {
            $client->request(
                'POST',
                '/admin/user-edit-action',
                [
                    'user_id' => $target->getId(),
                    'firstname' => 'Switch',
                    'lastname' => 'User',
                    'email' => $target->getEmail(),
                    'username' => $target->getUsername(),
                    'authSource' => ['platform'],
                    'roles' => ['ROLE_STUDENT'],
                    'locale' => 'en_US',
                    'sendMail' => '0',
                    'active' => '1',
                    'resetPassword' => '0',
                    'extra_edit_switch_x' => $value,
                ],
                [],
                ['HTTP_SEC_FETCH_SITE' => 'same-origin']
            );
            $this->assertResponseIsSuccessful();

            $client->request('GET', '/admin/user-edit-data?user_id='.$target->getId());
            $data = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertSame($value, $data['extraValues']['edit_switch_x']);
        }
    }

    public function testUpdateSanitizesPlainTextFieldsAgainstXss(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        $target = $this->createUser('user_edit_ctrl_xss');

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => '<script>alert(1)</script>SafeFirst',
                'lastname' => '<img src=x onerror=alert(2)>SafeLast',
                'officialCode' => '<b>CODE-456</b>',
                'phone' => '<svg onload=alert(3)>555456</svg>',
                'email' => $target->getEmail(),
                'username' => $target->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '0',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();

        $em = $this->getEntityManager();
        $em->clear();
        $refreshed = $em->getRepository(User::class)->find($target->getId());

        $this->assertSame('SafeFirst', $refreshed->getFirstname());
        $this->assertSame('SafeLast', $refreshed->getLastname());
        $this->assertSame('CODE-456', $refreshed->getOfficialCode());
        $this->assertSame('555456', $refreshed->getPhone());
    }

    public function testResubmittingOwnUsernameDoesNotTriggerDuplicateCheck(): void
    {
        // Regression: excluding the target's own current username from the
        // availability check must not be confused with skipping the check
        // entirely -- see the equivalent fix in UserAddController's history.
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        $target = $this->createUser('user_edit_ctrl_same_username');

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => $target->getFirstname(),
                'lastname' => $target->getLastname(),
                'email' => $target->getEmail(),
                'username' => $target->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '0',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();
    }

    public function testChangingUsernameToAnotherExistingOneFails(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        $other = $this->createUser('user_edit_ctrl_other_username');
        $target = $this->createUser('user_edit_ctrl_wants_dup_username');

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => $target->getFirstname(),
                'lastname' => $target->getLastname(),
                'email' => $target->getEmail(),
                'username' => $other->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '0',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(409);
    }

    public function testHideNeverExpireOptionForcesExpirationForSessionAdminEvenIfClientSaysOtherwise(): void
    {
        $client = static::createClient();
        static::getContainer()->get(SettingsManager::class)
            ->updateSetting('registration.user_hide_never_expire_option', 'true')
        ;

        $sessionAdmin = $this->createUser('user_edit_ctrl_session_admin_expiry', '', '', 'ROLE_SESSION_MANAGER');
        $client->loginUser($sessionAdmin);
        $target = $this->createUser('user_edit_ctrl_target_expiry', '', '', 'ROLE_STUDENT');

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => $target->getFirstname(),
                'lastname' => $target->getLastname(),
                'email' => $target->getEmail(),
                'username' => $target->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                // A malicious/naive client claims "never expires" -- must be ignored server-side.
                'hasExpirationDate' => '0',
                'resetPassword' => '0',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();

        $em = $this->getEntityManager();
        $em->clear();
        $refreshed = $em->getRepository(User::class)->find($target->getId());
        $this->assertNotNull($refreshed->getExpirationDate());
    }

    public function testManualPasswordResetIgnoredWhenAdminsCanSetUsersPassIsDisabled(): void
    {
        $client = static::createClient();
        static::getContainer()->get(SettingsManager::class)
            ->updateSetting('security.admins_can_set_users_pass', 'false')
        ;

        $client->loginUser($this->getUser('admin'));
        $target = $this->createUser('user_edit_ctrl_pass_disabled');

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => $target->getFirstname(),
                'lastname' => $target->getLastname(),
                'email' => $target->getEmail(),
                'username' => $target->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '2',
                'password' => 'AttackerChosen123!',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->assertFalse($hasher->isPasswordValid($target, 'AttackerChosen123!'));
    }

    public function testManualPasswordTooWeakFailsWhenCheckPasswordEnabled(): void
    {
        $client = static::createClient();
        $settingsManager = static::getContainer()->get(SettingsManager::class);
        $settingsManager->updateSetting('security.admins_can_set_users_pass', 'true');
        $settingsManager->updateSetting('security.check_password', 'true');

        $client->loginUser($this->getUser('admin'));
        $target = $this->createUser('user_edit_ctrl_pass_weak');

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => $target->getFirstname(),
                'lastname' => $target->getLastname(),
                'email' => $target->getEmail(),
                'username' => $target->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '2',
                'password' => '123',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(400);
    }

    public function testManualPasswordStrongEnoughIsUsable(): void
    {
        $client = static::createClient();
        $settingsManager = static::getContainer()->get(SettingsManager::class);
        $settingsManager->updateSetting('security.admins_can_set_users_pass', 'true');
        $settingsManager->updateSetting('security.check_password', 'true');

        $client->loginUser($this->getUser('admin'));
        $target = $this->createUser('user_edit_ctrl_pass_strong');

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => $target->getFirstname(),
                'lastname' => $target->getLastname(),
                'email' => $target->getEmail(),
                'username' => $target->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '2',
                'password' => 'Str0ng#Passw0rd!',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();

        $em = $this->getEntityManager();
        $em->clear();
        $refreshed = $em->getRepository(User::class)->find($target->getId());
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->assertTrue($hasher->isPasswordValid($refreshed, 'Str0ng#Passw0rd!'));
    }

    public function testDrhConflictRejectedWhenUserIsSubscribedInCourse(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        $target = $this->createUser('user_edit_ctrl_drh_conflict');
        $course = $this->createCourse('User edit DRH conflict course');

        $em = $this->getEntityManager();
        $subscription = (new CourseRelUser())
            ->setCourse($course)
            ->setUser($target)
            ->setStatus(CourseRelUser::STUDENT)
            ->setRelationType(0)
        ;
        $em->persist($subscription);
        $em->flush();

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => $target->getFirstname(),
                'lastname' => $target->getLastname(),
                'email' => $target->getEmail(),
                'username' => $target->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_HR'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '0',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(409);
    }

    public function testRoleDowngradeToStudentRejectedWhenUserTeachesACourse(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        $target = $this->createUser('user_edit_ctrl_teacher_conflict', '', '', 'ROLE_TEACHER');
        $course = $this->createCourse('User edit role downgrade conflict course');

        $em = $this->getEntityManager();
        $subscription = (new CourseRelUser())
            ->setCourse($course)
            ->setUser($target)
            ->setStatus(CourseRelUser::TEACHER)
            ->setRelationType(0)
        ;
        $em->persist($subscription);
        $em->flush();

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => $target->getFirstname(),
                'lastname' => $target->getLastname(),
                'email' => $target->getEmail(),
                'username' => $target->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '0',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(409);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertNotEmpty($data['conflicts']);
    }

    public function testSessionAdminCannotEditGlobalAdminEvenWithinSameAccessUrlScope(): void
    {
        // "Combine both" access model: AccessUrlScopeHelper::canEditUser() alone would allow
        // this (same access URL), but the legacy role-escalation check must still block it.
        $client = static::createClient();
        $sessionAdmin = $this->createUser('user_edit_ctrl_escalation_actor', '', '', 'ROLE_SESSION_MANAGER');
        $client->loginUser($sessionAdmin);
        $globalAdminTarget = $this->createUser('user_edit_ctrl_escalation_target', '', '', 'ROLE_GLOBAL_ADMIN');

        $client->request('GET', '/admin/user-edit-data', ['user_id' => $globalAdminTarget->getId()], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * Editing your own account is allowed, so the role list must not let a session manager
     * promote themselves to administrator.
     */
    public function testSessionManagerCannotGrantThemselvesTheAdministratorRole(): void
    {
        $client = static::createClient();
        $sessionManager = $this->createUser('user_edit_ctrl_sm_self', '', '', 'ROLE_SESSION_MANAGER');
        $client->loginUser($sessionManager);

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $sessionManager->getId(),
                'firstname' => $sessionManager->getFirstname(),
                'lastname' => $sessionManager->getLastname(),
                'email' => $sessionManager->getEmail(),
                'username' => $sessionManager->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_SESSION_MANAGER', 'ROLE_ADMIN'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '0',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(403);
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $this->assertNotContains('ROLE_ADMIN', $em->getRepository(User::class)->find($sessionManager->getId())->getRoles());
    }

    public function testSessionAdminCannotOpenAnAdministratorAccount(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('user_edit_ctrl_sm_open_admin', '', '', 'ROLE_SESSION_MANAGER'));
        $adminTarget = $this->createUser('user_edit_ctrl_admin_open_target', '', '', 'ROLE_ADMIN');

        $client->request('GET', '/admin/user-edit-data', ['user_id' => $adminTarget->getId()], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testSessionAdminCannotUpdateAnAdministratorAccount(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('user_edit_ctrl_sm_update_admin', '', '', 'ROLE_SESSION_MANAGER'));
        $adminTarget = $this->createUser('user_edit_ctrl_admin_update_target', '', '', 'ROLE_ADMIN');
        $passwordBefore = $adminTarget->getPassword();

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $adminTarget->getId(),
                'firstname' => $adminTarget->getFirstname(),
                'lastname' => $adminTarget->getLastname(),
                'email' => $adminTarget->getEmail(),
                'username' => $adminTarget->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_TEACHER'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '1',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(403);
        $em = $this->getEntityManager();
        $em->clear();
        $refreshed = $em->getRepository(User::class)->find($adminTarget->getId());
        $this->assertContains('ROLE_ADMIN', $refreshed->getRoles());
        $this->assertSame($passwordBefore, $refreshed->getPassword());
    }

    public function testSessionAdminCanStillUpdateARegularUser(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('user_edit_ctrl_sm_update_regular', '', '', 'ROLE_SESSION_MANAGER'));
        $target = $this->createUser('user_edit_ctrl_regular_update_target', '', '', 'ROLE_STUDENT');

        $client->request(
            'POST',
            '/admin/user-edit-action',
            [
                'user_id' => $target->getId(),
                'firstname' => 'EditedBySessionAdmin',
                'lastname' => $target->getLastname(),
                'email' => $target->getEmail(),
                'username' => $target->getUsername(),
                'authSource' => ['platform'],
                'roles' => ['ROLE_STUDENT'],
                'locale' => 'en_US',
                'sendMail' => '0',
                'active' => '1',
                'resetPassword' => '0',
            ],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();
        $em = $this->getEntityManager();
        $em->clear();
        $this->assertSame('EditedBySessionAdmin', $em->getRepository(User::class)->find($target->getId())->getFirstname());
    }

    /**
     * An account that the session administrator may not log in as stays out of reach through its
     * password, through the e-mail that receives a password reset, and through a temporary change of role.
     *
     * @param array<string, mixed> $changes
     */
    #[DataProvider('credentialChanges')]
    public function testSessionAdminCannotTakeOverAnAccountTheyMayNotLogInAs(string $targetRole, array $changes): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('user_edit_credentials_actor', '', '', 'ROLE_SESSION_MANAGER'));
        $target = $this->createAccount('user_edit_credentials_target', $targetRole);
        $before = $this->readCredentials($target);

        $client->request('POST', '/admin/user-edit-action', $changes + $this->unchangedAccount($target, $targetRole), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame($before, $this->readCredentials($target));
    }

    public static function credentialChanges(): iterable
    {
        foreach (['ROLE_HR', 'ROLE_SESSION_MANAGER', 'ROLE_TEACHER'] as $role) {
            yield $role.', new password' => [$role, ['resetPassword' => '2', 'password' => 'Str0ng-Passw0rd!']];

            yield $role.', generated password' => [$role, ['resetPassword' => '1']];

            yield $role.', e-mail' => [$role, ['email' => 'somebody.else@example.com']];

            yield $role.', role' => [$role, ['roles' => ['ROLE_STUDENT']]];
        }
    }

    public function testSessionAdminCannotAddAnAuthenticationSourceToAnAccountTheyMayNotLogInAs(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('user_edit_source_actor', '', '', 'ROLE_SESSION_MANAGER'));
        $target = $this->createAccount('user_edit_source_target', 'ROLE_HR');
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM user_auth_source WHERE user_id = ?', [$target->getId()]);
        $this->getEntityManager()->clear();

        $client->request('POST', '/admin/user-edit-action', $this->unchangedAccount($target, 'ROLE_HR'), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM user_auth_source WHERE user_id = ?', [$target->getId()]));
    }

    public function testSessionAdminStillEditsTheProfileOfAnAccountTheyMayNotLogInAs(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('user_edit_profile_actor', '', '', 'ROLE_SESSION_MANAGER'));
        $target = $this->createAccount('user_edit_profile_target', 'ROLE_HR');
        $before = $this->readCredentials($target);

        $client->request('GET', '/admin/user-edit-data', ['user_id' => $target->getId()], [], ['HTTP_ACCEPT' => 'application/json']);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertFalse($data['canManageCredentials']);
        $this->assertFalse($data['canLoginAs']);

        $client->request('POST', '/admin/user-edit-action', ['phone' => '555-0100'] + $this->unchangedAccount($target, 'ROLE_HR'), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->assertResponseIsSuccessful();
        $this->assertSame($before, $this->readCredentials($target));
        $this->assertSame('555-0100', $this->getEntityManager()->getConnection()->fetchOne('SELECT phone FROM user WHERE id = ?', [$target->getId()]));
    }

    /**
     * The credentials follow the login as: a learner always, a teacher when the setting allows it.
     */
    #[DataProvider('accountsOpenToSessionAdmins')]
    public function testSessionAdminChangesThePasswordOfAnAccountTheyMayLogInAs(string $targetRole, string $loginAsTeacher): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('user_edit_open_actor', '', '', 'ROLE_SESSION_MANAGER'));
        static::getContainer()->get(SettingsManager::class)->updateSetting('session.allow_session_admin_login_as_teacher', $loginAsTeacher);
        $target = $this->createAccount('user_edit_open_target', $targetRole);
        $before = $this->readCredentials($target);

        $client->request('POST', '/admin/user-edit-action', ['resetPassword' => '1'] + $this->unchangedAccount($target, $targetRole), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->assertResponseIsSuccessful();
        $this->assertNotSame($before['password'], $this->readCredentials($target)['password']);
    }

    public static function accountsOpenToSessionAdmins(): iterable
    {
        yield 'learner' => ['ROLE_STUDENT', 'false'];

        yield 'teacher, with the setting' => ['ROLE_TEACHER', 'true'];
    }

    public function testAdminChangesThePasswordOfAnHrManager(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getUser('admin'));
        $target = $this->createAccount('user_edit_admin_hr_target', 'ROLE_HR');
        $before = $this->readCredentials($target);

        $client->request('POST', '/admin/user-edit-action', ['resetPassword' => '1'] + $this->unchangedAccount($target, 'ROLE_HR'), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->assertResponseIsSuccessful();
        $this->assertNotSame($before['password'], $this->readCredentials($target)['password']);
    }

    /**
     * createUser() gives every account the status of a teacher, whatever its role.
     */
    private function createAccount(string $username, string $role): User
    {
        $user = $this->createUser($username, '', '', $role)->setStatus(api_status_from_roles([$role]));
        $this->getEntityManager()->flush();

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function unchangedAccount(User $user, string $role): array
    {
        return [
            'user_id' => $user->getId(),
            'firstname' => $user->getFirstname(),
            'lastname' => $user->getLastname(),
            'email' => $user->getEmail(),
            'username' => $user->getUsername(),
            'authSource' => ['platform'],
            'roles' => [$role],
            'locale' => 'en_US',
            'sendMail' => '0',
            'active' => '1',
            'resetPassword' => '0',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function readCredentials(User $user): array
    {
        $credentials = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT password, email, status, roles FROM user WHERE id = ?',
            [$user->getId()]
        );
        $this->assertIsArray($credentials);

        return $credentials;
    }
}
