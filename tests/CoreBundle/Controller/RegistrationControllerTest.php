<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Page;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Security\LoginCaptchaManager;
use Chamilo\CoreBundle\Service\CourseInvitation\CourseInvitationTokenService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use ExtraField;
use ExtraFieldValue;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

/**
 * The public registration page (/register) replaces public/main/auth/registration.php. One test per platform
 * setting the legacy page honoured, on both sides of the setting, and for every setting that RESTRICTS what a
 * visitor may do a test that submits what the form would never offer (a tampered request): the restriction must
 * hold on the server, not only in the rendered form.
 */
final class RegistrationControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string STRONG_PASSWORD = 'Chamilo-2026!x9';

    protected function setUp(): void
    {
        parent::setUp();

        // The registration rate limiters keep their state in cache.rate_limiter: start every test with a full budget.
        self::bootKernel();
        self::getContainer()->get('cache.rate_limiter')->clear();
        self::getContainer()->get(LoginCaptchaManager::class)->resetCaptchaState('registration:127.0.0.1');
        self::ensureKernelShutdown();
    }

    public function testRegistrationIsClosedWhenAllowRegistrationIsFalse(): void
    {
        $this->setting('registration.allow_registration', 'false');
        $client = $this->anonymousClient();

        $this->assertTrue($this->getJson($client, '/register-data')['closed']);

        $this->submit($client, $this->payload('closed1'));
        $this->assertResponseStatusCodeSame(403);
        $this->assertNull($this->findUser('closed1'), 'A closed platform must not create the account.');
    }

    public function testOpenRegistrationCreatesAnActiveLearnerAndLogsHimIn(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();

        $this->assertSame('true', $this->getJson($client, '/register-data')['mode']);

        $response = $this->submit($client, $this->payload('open1'));
        $this->assertResponseIsSuccessful();
        $this->assertSame('created', $response['status']);

        $user = $this->findUser('open1');
        $this->assertNotNull($user);
        $this->assertSame(User::ACTIVE, $user->getActive());
        $this->assertSame(5, $user->getStatus(), 'A self-registered account is a learner by default.');
        $this->assertContains($response['after']['primary']['url'], ['/home', '/main/auth/courses.php?action=subscribe']);
        $this->assertNull($response['redirectUrl']);

        $this->assertContains(
            '_security_main',
            array_keys($client->getRequest()->getSession()->all()),
            'The new account is logged in right after registering.'
        );
    }

    public function testApprovalModeCreatesADisabledAccountWithoutLoggingIn(): void
    {
        $this->setting('registration.allow_registration', 'approval');
        $client = $this->anonymousClient();

        $this->assertNotNull($this->getJson($client, '/register-data')['approvalNotice']);

        $response = $this->submit($client, $this->payload('approval1'));
        $this->assertResponseIsSuccessful();
        $this->assertSame('approval', $response['status']);
        $this->assertNotSame(User::ACTIVE, $this->findUser('approval1')?->getActive(), 'The account waits for an administrator.');
        $this->assertFalse($client->getRequest()->getSession()->has('_security_main'));
    }

    public function testConfirmationModeCreatesADisabledAccountWithoutLoggingIn(): void
    {
        $this->setting('registration.allow_registration', 'confirmation');
        $client = $this->anonymousClient();

        $response = $this->submit($client, $this->payload('confirm1'));
        $this->assertResponseIsSuccessful();
        $this->assertSame('confirmation', $response['status']);
        $this->assertNotSame(User::ACTIVE, $this->findUser('confirm1')?->getActive());
        $this->assertFalse($client->getRequest()->getSession()->has('_security_main'));
    }

    public function testTeacherStatusIsRefusedWhenTeacherRegistrationIsOff(): void
    {
        $this->openRegistration();
        $this->setting('registration.allow_registration_as_teacher', 'false');
        $client = $this->anonymousClient();

        $this->assertFalse($this->getJson($client, '/register-data')['allowTeacher']);

        // The form offers no role then, but a client can still send one (CWE-915).
        foreach ([1 => 'tch_off', 4 => 'drh_off', 3 => 'adm_off', 11 => 'sadm_off'] as $status => $username) {
            $this->submit($client, $this->payload($username, ['status' => (string) $status]));
            $this->assertSame(5, $this->findUser($username)?->getStatus(), 'Status '.$status.' must be downgraded to learner.');
        }
    }

    public function testTeacherStatusIsAcceptedOnlyWhenTeacherRegistrationIsOn(): void
    {
        $this->openRegistration();
        $this->setting('registration.allow_registration_as_teacher', 'true');
        $client = $this->anonymousClient();

        $this->assertTrue($this->getJson($client, '/register-data')['allowTeacher']);

        $response = $this->submit($client, $this->payload('tch_on', ['status' => '1']));
        $this->assertSame(1, $this->findUser('tch_on')?->getStatus());
        $this->assertSame('/main/create_course/add_course.php', $response['after']['primary']['url']);

        // Still only learner/teacher: a human resources manager is never self-service.
        $this->submit($client, $this->payload('drh_on', ['status' => '4']));
        $this->assertSame(5, $this->findUser('drh_on')?->getStatus());
    }

    public function testFirstNameRequiredSetting(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();

        $this->assertTrue($this->getJson($client, '/register-data')['firstnameRequired']);
        $this->submit($client, $this->payload('fn_req', ['firstname' => '']));
        $this->assertResponseStatusCodeSame(400);
        $this->assertArrayHasKey('firstname', $this->lastErrors($client));

        $this->setting('registration.firstname_required', 'false');
        $client = $this->anonymousClient();
        $this->assertFalse($this->getJson($client, '/register-data')['firstnameRequired']);
        $this->submit($client, $this->payload('fn_opt', ['firstname' => '']));
        $this->assertResponseIsSuccessful();

        $this->submit($client, $this->payload('ln_req', ['lastname' => '']));
        $this->assertArrayHasKey('lastname', $this->lastErrors($client), 'The last name stays required either way.');
    }

    public function testLoginIsEmailUsesTheEmailAsUsernameWhateverTheClientSends(): void
    {
        $this->openRegistration();
        $this->setting('profile.login_is_email', 'true');
        $client = $this->anonymousClient();

        $this->assertTrue($this->getJson($client, '/register-data')['loginIsEmail']);

        $this->submit($client, $this->payload('ignored_name', ['email' => 'lie1@example.com']));
        $this->assertResponseIsSuccessful();
        $this->assertNotNull($this->findUser('lie1@example.com'), 'The e-mail is the login.');
        $this->assertNull($this->findUser('ignored_name'), 'A posted username must be ignored.');

        $this->submit($client, $this->payload('x', ['email' => '']));
        $this->assertArrayHasKey('email', $this->lastErrors($client), 'The e-mail is required when it is the login.');
    }

    public function testEmailRequiredFollowsRequiredProfileFields(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();

        $data = $this->getJson($client, '/register-data');
        $this->assertFalse($data['email']['required']);
        // No required_profile_fields configured: nothing is mandatory, phone and official code included.
        $this->assertTrue($data['phone']['visible']);
        $this->assertFalse($data['phone']['required']);
        $this->assertFalse($data['officialCode']['required']);
        $this->submit($client, $this->payload('em_opt', ['email' => '']));
        $this->assertResponseIsSuccessful();

        $this->setting('registration.required_profile_fields', ['email']);
        $client = $this->anonymousClient();
        $data = $this->getJson($client, '/register-data');
        $this->assertTrue($data['email']['required']);
        // Only what the list names is required.
        $this->assertFalse($data['phone']['required']);
        $this->assertFalse($data['officialCode']['required']);

        $this->submit($client, $this->payload('em_req', ['email' => '']));
        $this->assertArrayHasKey('email', $this->lastErrors($client));
    }

    public function testRequiredProfileFieldsForceTheFieldsVisibleAndRequired(): void
    {
        $this->openRegistration();
        // A configuration that lists none of them: a required field is forced visible anyway.
        $this->setting('registration.allow_fields_inscription', json_encode(['fields' => [], 'extra_fields' => []], JSON_THROW_ON_ERROR));
        $this->setting('registration.required_profile_fields', ['phone', 'language']);
        $client = $this->anonymousClient();

        $data = $this->getJson($client, '/register-data');
        $this->assertTrue($data['phone']['visible']);
        $this->assertTrue($data['phone']['required']);
        $this->assertTrue($data['language']['visible']);
        $this->assertTrue($data['language']['required']);
        $this->assertFalse($data['officialCode']['visible']);

        $this->submit($client, $this->payload('rq_phone', ['phone' => '', 'language' => '']));
        $errors = $this->lastErrors($client);
        $this->assertArrayHasKey('phone', $errors);
        $this->assertArrayHasKey('language', $errors);
    }

    public function testFieldsNotAllowedByTheConfigurationAreIgnoredOnSubmit(): void
    {
        $this->openRegistration();
        $this->setting('registration.allow_fields_inscription', json_encode(['fields' => ['phone'], 'extra_fields' => []], JSON_THROW_ON_ERROR));
        $this->setting('registration.required_profile_fields', ['email']);
        $client = $this->anonymousClient();

        $data = $this->getJson($client, '/register-data');
        $this->assertTrue($data['phone']['visible']);
        $this->assertFalse($data['officialCode']['visible']);
        $this->assertFalse($data['addressVisible']);

        // Tampered request: fields the form never rendered.
        $this->submit($client, $this->payload('hidden1', [
            'email' => 'hidden1@example.com',
            'officialCode' => 'FORGED',
            'address' => 'Forged street 1',
            'dateOfBirth' => '1990-01-01',
        ]));
        $this->assertResponseIsSuccessful();
        $user = $this->findUser('hidden1');
        $this->assertSame('HIDDEN1', $user?->getOfficialCode(), 'The official code defaults to the upper-cased login.');
        $this->assertEmpty($user?->getAddress());
        $this->assertNull($user?->getDateOfBirth());
    }

    public function testAddressAndDateOfBirthAreStoredWhenTheConfigurationListsThem(): void
    {
        $this->openRegistration();
        $this->setting('registration.allow_fields_inscription', json_encode(['fields' => ['phone', 'official_code', 'address', 'date_of_birth'], 'extra_fields' => []], JSON_THROW_ON_ERROR));
        $client = $this->anonymousClient();

        $data = $this->getJson($client, '/register-data');
        $this->assertTrue($data['addressVisible']);
        $this->assertTrue($data['dateOfBirthVisible']);

        $this->submit($client, $this->payload('dob1', ['address' => 'Main street 1', 'dateOfBirth' => '1990-05-17']));
        $this->assertResponseIsSuccessful();
        $user = $this->findUser('dob1');
        $this->assertSame('Main street 1', $user?->getAddress());
        $this->assertSame('1990-05-17', $user?->getDateOfBirth()?->format('Y-m-d'));

        $this->submit($client, $this->payload('dob2', ['dateOfBirth' => 'not-a-date']));
        $this->assertArrayHasKey('dateOfBirth', $this->lastErrors($client));
    }

    public function testPasswordPolicySettings(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();

        $data = $this->getJson($client, '/register-data');
        $this->assertTrue($data['password']['strengthChecker']);
        $this->assertNotEmpty($data['password']['rules']);
        $this->assertArrayHasKey('length', $data['password']['policy'], 'The password illustration follows the platform policy.');

        $this->submit($client, $this->payload('pw1', ['pass2' => 'another']));
        $this->assertArrayHasKey('pass2', $this->lastErrors($client), 'Both passwords must match.');

        $this->submit($client, $this->payload('pw2', ['pass1' => 'abc', 'pass2' => 'abc']));
        $this->assertArrayHasKey('pass1', $this->lastErrors($client), 'The strength checker rejects an easy password.');

        $this->setting('security.allow_strength_pass_checker', 'false');
        $this->setting('security.check_password', 'true');
        $client = $this->anonymousClient();
        $this->assertFalse($this->getJson($client, '/register-data')['password']['strengthChecker']);
        $this->assertNull($this->getJson($client, '/register-data')['password']['policy']);
        $this->submit($client, $this->payload('pw3', ['pass1' => 'abc', 'pass2' => 'abc']));
        $this->assertArrayHasKey('pass1', $this->lastErrors($client), 'security.check_password is enforced on the server too.');
    }

    public function testUsernameRules(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();

        $this->submit($client, $this->payload('bad name!'));
        $this->assertArrayHasKey('username', $this->lastErrors($client));

        $this->submit($client, $this->payload(str_repeat('a', 101)));
        $this->assertArrayHasKey('username', $this->lastErrors($client));

        $this->submit($client, $this->payload('dupe1'));
        $this->assertResponseIsSuccessful();
        $second = $this->anonymousClient();
        $this->submit($second, $this->payload('dupe1', ['email' => 'other@example.com']));
        $this->assertArrayHasKey('username', $this->lastErrors($second));
    }

    public function testIdenticalEmailLimit(): void
    {
        $this->openRegistration();
        $this->setting('platform.hosting_limit_identical_email', '1');
        $client = $this->anonymousClient();

        $this->submit($client, $this->payload('lim1', ['email' => 'same@example.com']));
        $this->assertResponseIsSuccessful();

        $this->submit($this->anonymousClient(), $this->payload('lim2', ['email' => 'same@example.com']));
        $this->assertResponseStatusCodeSame(400);
        $this->assertNull($this->findUser('lim2'));
    }

    public function testLanguageIsOneOfTheInstalledOnes(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();

        $this->submit($client, $this->payload('lang1', ['language' => 'not-a-language']));
        $this->assertResponseIsSuccessful();
        $this->assertNotSame('not-a-language', $this->findUser('lang1')?->getLocale());
    }

    public function testRequiredExtraFieldsAndTheWhitelist(): void
    {
        $this->openRegistration();
        $this->createUserExtraField('reg_required_x', 'Required X');
        $this->createUserExtraField('reg_listed_x', 'Listed X');
        $this->createUserExtraField('reg_unlisted_x', 'Unlisted X');
        $this->setting('registration.required_extra_fields_in_inscription', 'reg_required_x');
        $this->setting('registration.allow_fields_inscription', json_encode(['fields' => ['phone', 'official_code'], 'extra_fields' => ['reg_listed_x']], JSON_THROW_ON_ERROR));
        $client = $this->anonymousClient();

        $variables = array_column($this->getJson($client, '/register-data')['extraFields'], 'variable');
        $this->assertContains('reg_required_x', $variables);
        $this->assertContains('reg_listed_x', $variables);
        $this->assertNotContains('reg_unlisted_x', $variables, 'An extra field the platform did not allow is not offered.');

        $this->submit($client, $this->payload('ex_missing'));
        $this->assertArrayHasKey('extra_reg_required_x', $this->lastErrors($client));

        $this->submit($client, $this->payload('ex_ok', [
            'extra_reg_required_x' => 'one',
            'extra_reg_listed_x' => 'two',
            // Tampered: a field that was never offered, and one on the platform blacklist.
            'extra_reg_unlisted_x' => 'forged',
            'extra_mail_notify_message' => '0',
        ]));
        $this->assertResponseIsSuccessful();
        $user = $this->findUser('ex_ok');
        $this->assertSame('one', $this->extraValue($user, 'reg_required_x'));
        $this->assertSame('two', $this->extraValue($user, 'reg_listed_x'));
        $this->assertNotSame('forged', $this->extraValue($user, 'reg_unlisted_x'), 'A field outside the whitelist is never stored.');
    }

    public function testNonEditableExtraFieldsAreNotOffered(): void
    {
        $this->openRegistration();
        $this->createUserExtraField('reg_locked_x', 'Locked X', changeable: 0);
        $this->setting('registration.allow_fields_inscription', json_encode(['fields' => ['phone'], 'extra_fields' => ['reg_locked_x']], JSON_THROW_ON_ERROR));
        $client = $this->anonymousClient();

        $this->assertNotContains('reg_locked_x', array_column($this->getJson($client, '/register-data')['extraFields'], 'variable'));
    }

    public function testRequiredExtraFieldHiddenFromItsOwnerIsNeitherShownNorEnforced(): void
    {
        // Like the core "gdpr" field: listing a field hidden from its owner as required must not block every visitor
        // on a field he can never see (the legacy form skipped it too).
        $this->openRegistration();
        $this->createUserExtraField('reg_hidden_x', 'Hidden X', visibleToSelf: 0);
        $this->setting('registration.required_extra_fields_in_inscription', 'reg_hidden_x');
        $client = $this->anonymousClient();

        $this->assertNotContains('reg_hidden_x', array_column($this->getJson($client, '/register-data')['extraFields'], 'variable'));

        $this->submit($client, $this->payload('hidden_ok', ['extra_reg_hidden_x' => 'forged']));
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->extraValue($this->findUser('hidden_ok'), 'reg_hidden_x'), 'A field hidden from its owner is never stored from the form.');
    }

    public function testSingleCheckboxExtraFieldIsStoredFromTheVueForm(): void
    {
        // A checkbox without options is a switch: the Vue form posts "1", not the legacy array. Reading it as an
        // array threw a 400 on every registration that offered one (a required terms checkbox blocked everyone).
        $this->openRegistration();
        $this->createUserExtraField('reg_switch_x', 'Switch X', valueType: ExtraField::FIELD_TYPE_CHECKBOX);
        $this->setting('registration.required_extra_fields_in_inscription', 'reg_switch_x');
        $client = $this->anonymousClient();

        $this->submit($client, $this->payload('switch_on', ['extra_reg_switch_x' => '1']));
        $this->assertResponseIsSuccessful();
        $this->assertSame('1', $this->extraValue($this->findUser('switch_on'), 'reg_switch_x'));
    }

    public function testConditionsMustBeAcceptedAndAreStored(): void
    {
        $this->openRegistration();
        $this->setting('profile.show_conditions_to_user', json_encode(['conditions' => [
            ['variable' => 'reg_cond_terms', 'display_text' => 'I accept the rules', 'text_area' => 'The rules.'],
        ]], JSON_THROW_ON_ERROR));
        $client = $this->anonymousClient();

        $conditions = $this->getJson($client, '/register-data')['conditions'];
        $this->assertSame('reg_cond_terms', $conditions[0]['variable']);

        $this->submit($client, $this->payload('cond_no'));
        $this->assertArrayHasKey('extra_reg_cond_terms', $this->lastErrors($client));
        $this->assertNull($this->findUser('cond_no'));

        $this->submit($client, $this->payload('cond_yes', ['extra_reg_cond_terms' => ['extra_reg_cond_terms' => '1']]));
        $this->assertResponseIsSuccessful();
        $this->assertSame('1', $this->extraValue($this->findUser('cond_yes'), 'reg_cond_terms'));
    }

    public function testRequiredPortfolioFieldsAreTheOnlyMandatoryOnes(): void
    {
        $this->openRegistration();
        $this->setting('registration.extendedprofile_registration', ['mycompetences', 'mydiplomas']);
        $this->setting('registration.extendedprofile_registrationrequired', ['mydiplomas']);
        $client = $this->anonymousClient();

        $this->assertSame(
            [['key' => 'competences', 'required' => false], ['key' => 'diplomas', 'required' => true]],
            $this->getJson($client, '/register-data')['extendedProfile']
        );

        // Only the field listed as required is checked: competences may stay empty.
        $this->submit($client, $this->payload('pf_missing'));
        $errors = $this->lastErrors($client);
        $this->assertArrayHasKey('diplomas', $errors);
        $this->assertArrayNotHasKey('competences', $errors);
        $this->assertNull($this->findUser('pf_missing'));

        $this->submit($client, $this->payload('pf_ok', ['diplomas' => '<p>MSc</p>']));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('MSc', (string) $this->findUser('pf_ok')?->getDiplomas());

        // Required list emptied: nothing is mandatory any more.
        $this->setting('registration.extendedprofile_registrationrequired', []);
        $client = $this->anonymousClient();
        $this->submit($client, $this->payload('pf_free'));
        $this->assertResponseIsSuccessful();
    }

    public function testExtendedProfileFields(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();
        $this->assertSame([], $this->getJson($client, '/register-data')['extendedProfile']);

        // Portfolio (profile.extended_profile) stays off: the registration setting alone decides.
        $this->setting('profile.extended_profile', 'false');
        $this->setting('registration.extendedprofile_registration', ['mycompetences']);
        $this->setting('registration.extendedprofile_registrationrequired', ['mycompetences']);
        $client = $this->anonymousClient();
        $this->assertSame([['key' => 'competences', 'required' => true]], $this->getJson($client, '/register-data')['extendedProfile']);

        $this->submit($client, $this->payload('ext1'));
        $this->assertArrayHasKey('competences', $this->lastErrors($client));

        $this->submit($client, $this->payload('ext2', ['competences' => '<p>Teaching</p><script>alert(1)</script>', 'diplomas' => 'Forged']));
        $this->assertResponseIsSuccessful();
        $user = $this->findUser('ext2');
        $this->assertStringContainsString('Teaching', (string) $user?->getCompetences());
        $this->assertStringNotContainsString('<script', (string) $user?->getCompetences());
        $this->assertEmpty($user?->getDiplomas(), 'A profile field the platform did not enable is ignored.');
    }

    public function testCaptchaIsEnforcedOnTheServer(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();
        $this->assertFalse($this->getJson($client, '/register-data')['captcha']);

        $this->setting('security.allow_captcha', 'true');
        $client = $this->anonymousClient();
        $this->assertTrue($this->getJson($client, '/register-data')['captcha']);

        $this->submit($client, $this->payload('cap_none'));
        $this->assertArrayHasKey('captcha', $this->lastErrors($client));

        $client->request('GET', '/login/captcha/image');
        $this->submit($client, $this->payload('cap_wrong', ['captcha' => 'WRONG']));
        $this->assertArrayHasKey('captcha', $this->lastErrors($client));
        $this->assertNull($this->findUser('cap_wrong'));

        $client->request('GET', '/login/captcha/image');
        $code = (string) $client->getRequest()->getSession()->get('login_captcha.code');
        $this->submit($client, $this->payload('cap_ok', ['captcha' => $code]));
        $this->assertResponseIsSuccessful();
        $this->assertNotNull($this->findUser('cap_ok'));

        // The code is single use.
        $this->submit($client, $this->payload('cap_reuse', ['captcha' => $code]));
        $this->assertArrayHasKey('captcha', $this->lastErrors($client));
    }

    public function testDoubleValidationFlagIsExposed(): void
    {
        $this->openRegistration();
        $this->assertFalse($this->getJson($this->anonymousClient(), '/register-data')['doubleValidation']);

        $this->setting('registration.allow_double_validation_in_registration', 'true');
        $this->assertTrue($this->getJson($this->anonymousClient(), '/register-data')['doubleValidation']);
    }

    public function testTwoNamesHelpFlagIsExposed(): void
    {
        $this->openRegistration();
        $this->assertFalse($this->getJson($this->anonymousClient(), '/register-data')['twoNamesHelp']);

        $this->setting('profile.registration_add_helptext_for_2_names', 'true');
        $this->assertTrue($this->getJson($this->anonymousClient(), '/register-data')['twoNamesHelp']);
    }

    public function testInvitationOpensAClosedPlatformAndTiesTheEmail(): void
    {
        $this->setting('registration.allow_registration', 'false');
        $this->setting('registration.allow_invitation_registration', 'true');
        $client = $this->anonymousClient();
        Container::setContainer(self::getContainer());
        $course = $this->createCourse('Registration invitation '.bin2hex(random_bytes(3)));
        $created = self::getContainer()->get(CourseInvitationTokenService::class)->create(
            $course,
            null,
            null,
            'invited@example.com',
            $this->getAdmin()
        );
        $hash = $created['token']->getHash();

        $data = $this->getJson($client, '/register-data?invitation='.$hash);
        $this->assertArrayNotHasKey('closed', $data);
        $this->assertSame('invited@example.com', $data['defaults']['email']);
        $this->assertTrue($data['email']['readonly']);

        // Tampered request: another address than the invited one.
        $this->submit($client, $this->payload('inv1', ['email' => 'someone.else@example.com', 'invitation' => $hash]));
        $this->assertResponseIsSuccessful();
        $this->assertSame('invited@example.com', $this->findUser('inv1')?->getEmail());

        // Without the link the platform is still closed.
        $this->submit($this->anonymousClient(), $this->payload('inv2'));
        $this->assertResponseStatusCodeSame(403);
    }

    public function testInvitationDoesNotOpenAClosedPlatformWhenItsSettingIsOff(): void
    {
        $this->setting('registration.allow_registration', 'false');
        $this->setting('registration.allow_invitation_registration', 'false');
        $client = $this->anonymousClient();
        Container::setContainer(self::getContainer());
        $created = self::getContainer()->get(CourseInvitationTokenService::class)->create(
            $this->createCourse('Registration invitation off '.bin2hex(random_bytes(3))),
            null,
            null,
            'invited2@example.com',
            $this->getAdmin()
        );

        $this->assertTrue($this->getJson($client, '/register-data?invitation='.$created['token']->getHash())['closed']);
    }

    public function testDirectCourseLinkSubscribesAndRedirects(): void
    {
        $this->openRegistration();
        $course = $this->createCourse('Direct link '.bin2hex(random_bytes(3)));
        $course->setVisibility(Course::OPEN_PLATFORM);
        $this->getEntityManager()->flush();
        $client = $this->anonymousClient();

        $this->getJson($client, '/register-data?c='.$course->getId());
        $response = $this->submit($client, $this->payload('direct1'));

        $this->assertResponseIsSuccessful();
        $this->assertStringEndsWith('/course/'.$course->getId().'/home?sid=0', (string) $response['redirectUrl']);
        $this->assertNull($response['after']);
    }

    public function testAlreadyLoggedInVisitorFollowingADirectLinkIsRedirected(): void
    {
        $this->openRegistration();
        $course = $this->createCourse('Direct link logged '.bin2hex(random_bytes(3)));
        $course->setVisibility(Course::OPEN_PLATFORM);
        $this->getEntityManager()->flush();

        self::ensureKernelShutdown();
        $client = self::createClient();
        $client->loginUser($this->getUser('admin'));

        $data = $this->getJson($client, '/register-data?c='.$course->getId());
        $this->assertStringEndsWith('/course/'.$course->getId().'/home?sid=0', $data['redirectUrl']);
    }

    public function testIntroPageIsNeverShownInAnotherLanguage(): void
    {
        $this->openRegistration();
        $admin = $this->anonymousClient();
        $admin->loginUser($this->getUser('admin'));
        $admin->request('POST', '/register-intro-page', [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertResponseIsSuccessful();

        $em = $this->getEntityManager();
        $page = $em->getRepository(Page::class)->findOneBy(['slug' => 'intro-inscription']);
        $this->assertNotNull($page);

        // A page written for a language nobody here speaks: no intro, rather than text in the wrong language.
        $page->setLocale('xx_XX');
        $em->flush();
        $this->assertEmpty($this->getJson($this->anonymousClient(), '/register-data')['introHtml']);

        // A page marked for all languages is still shown.
        // The kernel was rebooted by the requests above: reload the page from the live entity manager.
        $em = $this->getEntityManager();
        $page = $em->getRepository(Page::class)->findOneBy(['slug' => 'intro-inscription']);
        $page->setLocale('all');
        $em->flush();
        $this->assertNotEmpty($this->getJson($this->anonymousClient(), '/register-data')['introHtml']);
    }

    public function testIntroPageCreationIsRestrictedToAdministrators(): void
    {
        $anonymous = $this->anonymousClient();
        $anonymous->request('POST', '/register-intro-page', [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertContains($anonymous->getResponse()->getStatusCode(), [302, 401, 403]);

        self::ensureKernelShutdown();
        $student = self::createClient();
        $student->loginUser($this->createUser('reg_student_'.bin2hex(random_bytes(3)), self::STRONG_PASSWORD));
        $student->request('POST', '/register-intro-page', [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertResponseStatusCodeSame(403);

        self::ensureKernelShutdown();
        $admin = self::createClient();
        $admin->loginUser($this->getUser('admin'));
        $admin->request('POST', '/register-intro-page', [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->assertResponseIsSuccessful();
        $this->assertStringStartsWith('/resources/pages/edit?id=/api/pages/', json_decode((string) $admin->getResponse()->getContent(), true)['editorUrl']);

        $this->openRegistration();
        $this->assertNotEmpty($this->getJson($this->anonymousClient(), '/register-data')['introHtml']);
    }

    public function testRegistrationIsRateLimitedPerClientIp(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();

        // The test environment allows 6 created accounts per IP and hour.
        for ($i = 1; $i <= 6; ++$i) {
            $this->submit($client, $this->payload('rl_ok_'.$i, ['email' => 'rl_ok_'.$i.'@example.com']));
            $this->assertResponseIsSuccessful();
        }

        $this->submit($client, $this->payload('rl_blocked', ['email' => 'rl_blocked@example.com']));
        $this->assertResponseStatusCodeSame(429);
        $this->assertNotEmpty($client->getResponse()->headers->get('Retry-After'));
        $this->assertNull($this->findUser('rl_blocked'), 'A rate-limited request must not create the account.');
    }

    public function testRefusedSubmissionsDoNotConsumeTheAccountBudget(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();

        for ($i = 1; $i <= 8; ++$i) {
            $this->submit($client, $this->payload('rl_bad_'.$i, ['pass2' => 'different']));
            $this->assertResponseStatusCodeSame(400);
        }

        $this->submit($client, $this->payload('rl_fine'));
        $this->assertResponseIsSuccessful();
    }

    public function testOversizedValuesAreFieldErrorsNotServerErrors(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();

        $this->submit($client, $this->payload('long_1', [
            'firstname' => str_repeat('a', 256),
            'lastname' => str_repeat('b', 256),
            'phone' => str_repeat('1', 65),
            'officialCode' => str_repeat('C', 41),
            'email' => str_repeat('a', 250).'@example.com',
        ]));
        $this->assertResponseStatusCodeSame(400);
        $errors = $this->lastErrors($client);
        foreach (['firstname', 'lastname', 'phone', 'officialCode', 'email'] as $field) {
            $this->assertArrayHasKey($field, $errors, $field.' must be length-checked before it reaches the database.');
        }
        $this->assertNull($this->findUser('long_1'));

        $huge = str_repeat('Aa1!', 1100);
        $this->submit($client, $this->payload('long_2', ['pass1' => $huge, 'pass2' => $huge]));
        $this->assertResponseStatusCodeSame(400);
        $this->assertArrayHasKey('pass1', $this->lastErrors($client), 'An unbounded password is a CPU attack on the hasher.');
    }

    public function testArrayValuesWhereTextIsExpectedAreRefusedCleanly(): void
    {
        $this->openRegistration();
        $client = $this->anonymousClient();

        foreach (['firstname', 'lastname', 'email', 'username', 'pass1', 'phone'] as $field) {
            $this->submit($client, $this->payload('arr_'.$field, [$field => ['x']]));
            $this->assertLessThan(500, $client->getResponse()->getStatusCode(), $field.' as an array must not 500.');
            $this->assertNull($this->findUser('arr_'.$field));
        }
    }

    public function testAnonymousUploadsAreRestrictedToSafeTypes(): void
    {
        $this->openRegistration();
        $this->createUserExtraField('reg_doc_x', 'Doc X', 1, ExtraField::FIELD_TYPE_FILE);
        $this->createUserExtraField('reg_img_x', 'Img X', 1, ExtraField::FIELD_TYPE_FILE_IMAGE);
        $this->setting('registration.allow_fields_inscription', json_encode(['fields' => [], 'extra_fields' => ['reg_doc_x', 'reg_img_x']], JSON_THROW_ON_ERROR));
        $client = $this->anonymousClient();

        $html = tempnam(sys_get_temp_dir(), 'reg');
        file_put_contents($html, '<script>alert(1)</script>');
        $fakePng = tempnam(sys_get_temp_dir(), 'reg');
        file_put_contents($fakePng, '<script>alert(1)</script>');

        $client->request('POST', '/register-submit', $this->payload('up_bad'), [
            'extra_reg_doc_x' => new UploadedFile($html, 'evil.html', 'text/html', null, true),
            'extra_reg_img_x' => new UploadedFile($fakePng, 'evil.png', 'image/png', null, true),
        ], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);

        $this->assertResponseStatusCodeSame(400);
        $errors = $this->lastErrors($client);
        $this->assertArrayHasKey('extra_reg_doc_x', $errors, 'An HTML file must not be accepted from an anonymous visitor.');
        $this->assertArrayHasKey('extra_reg_img_x', $errors, 'A .png name is not proof of image content.');
        $this->assertNull($this->findUser('up_bad'));
    }

    public function testRepeatedCaptchaMistakesBlockTheNetwork(): void
    {
        $this->openRegistration();
        $this->setting('security.allow_captcha', 'true');
        $this->setting('security.captcha_number_mistakes_to_block_account', '2');
        $this->setting('security.captcha_time_to_block', '5');
        $client = $this->anonymousClient();

        for ($i = 1; $i <= 2; ++$i) {
            $client->request('GET', '/login/captcha/image');
            $this->submit($client, $this->payload('capblock_'.$i, ['captcha' => 'WRONG']));
            $this->assertResponseStatusCodeSame(400);
        }

        // Even the right code is now refused: the network is blocked, whatever it submits.
        $client->request('GET', '/login/captcha/image');
        $code = (string) $client->getRequest()->getSession()->get('login_captcha.code');
        $this->submit($client, $this->payload('capblock_3', ['captcha' => $code]));
        $this->assertResponseStatusCodeSame(429);
        $this->assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));
        $this->assertNull($this->findUser('capblock_3'));

        $this->setting('security.allow_captcha', 'false');
        $this->setting('security.captcha_number_mistakes_to_block_account', '');
    }

    public function testDirectSessionLinkOnlyEnrolsInPubliclyListedSessions(): void
    {
        $this->openRegistration();
        $this->setting('session.allow_redirect_to_session_after_inscription_about', 'true');

        // Reachable by id, but with no course it is not part of the public catalogue.
        $private = $this->createSession('Unlisted '.bin2hex(random_bytes(3)));
        $client = $this->anonymousClient();
        $this->getJson($client, '/register-data?s='.$private->getId());
        $this->submit($client, $this->payload('sess_private'));
        $this->assertResponseIsSuccessful();

        $user = $this->findUser('sess_private');
        $enrolled = $this->getEntityManager()->getRepository(SessionRelUser::class)->findBy(['user' => $user]);
        $this->assertSame([], $enrolled, 'A guessed session id must not enrol a new account.');

        // The same link to a session the catalogue lists does enrol.
        $listed = $this->createSession('Listed '.bin2hex(random_bytes(3)));
        $listed->setNbrCourses(1);
        $this->getEntityManager()->flush();
        $client = $this->anonymousClient();
        $this->getJson($client, '/register-data?s='.$listed->getId());
        $this->submit($client, $this->payload('sess_listed'));
        $this->assertResponseIsSuccessful();
        $enrolled = $this->getEntityManager()->getRepository(SessionRelUser::class)->findBy(['user' => $this->findUser('sess_listed')]);
        $this->assertCount(1, $enrolled);
    }

    private function openRegistration(): void
    {
        $this->setting('registration.allow_registration', 'true');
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
     * @param array<string, string|array<string>> $overrides
     *
     * @return array<string, string|array<string>>
     */
    private function payload(string $username, array $overrides = []): array
    {
        return $overrides + [
            'firstname' => 'Test',
            'lastname' => 'Registrant',
            'email' => $username.'@example.com',
            'username' => $username,
            'pass1' => self::STRONG_PASSWORD,
            'pass2' => self::STRONG_PASSWORD,
            'phone' => '123456789',
            'officialCode' => 'CODE'.strtoupper(substr(md5($username), 0, 6)),
        ];
    }

    /**
     * @param array<string, string|array<string>> $payload
     *
     * @return array<string, mixed>
     */
    private function submit(KernelBrowser $client, array $payload): array
    {
        $client->request('POST', '/register-submit', $payload, [], [
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_ACCEPT' => 'application/json',
        ]);

        return json_decode((string) $client->getResponse()->getContent(), true) ?? [];
    }

    /**
     * @return array<string, string>
     */
    private function lastErrors(KernelBrowser $client, bool $fromLastResponse = false): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true)['fieldErrors'] ?? [];
    }

    private function findUser(string $username): ?User
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['username' => $username]);
    }

    private function createUserExtraField(string $variable, string $label, int $changeable = 1, int $valueType = ExtraField::FIELD_TYPE_TEXT, int $visibleToSelf = 1): void
    {
        (new ExtraField('user'))->save([
            'value_type' => $valueType,
            'variable' => $variable,
            'display_text' => $label,
            'default_value' => '',
            'visible_to_self' => $visibleToSelf,
            'visible_to_others' => 0,
            'changeable' => $changeable,
            'filter' => 0,
        ]);
    }

    private function extraValue(?User $user, string $variable): ?string
    {
        $value = (new ExtraFieldValue('user'))->get_values_by_handler_and_field_variable((int) $user?->getId(), $variable);

        return false === $value || null === $value ? null : (string) $value['value'];
    }
}
