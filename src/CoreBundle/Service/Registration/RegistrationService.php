<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Registration;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\ChamiloHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Helpers\LanguageHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Helpers\UsernameHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\LoginCaptchaManager;
use Chamilo\CoreBundle\Security\PasswordPolicyValidator;
use Chamilo\CoreBundle\Service\CourseInvitation\CourseInvitationRegistrationGate;
use Chamilo\CoreBundle\Service\User\NewUser;
use Chamilo\CoreBundle\Service\User\UserAccountNotifier;
use Chamilo\CoreBundle\Service\User\UserRefusedException;
use Chamilo\CoreBundle\Service\User\UserWriter;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use ChamiloSession as Session;
use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use ExtraFieldValue;
use Psr\Log\LoggerInterface;
use Security;
use Symfony\Bundle\SecurityBundle\Security as SymfonySecurity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const COURSEMANAGER;
use const FILTER_VALIDATE_EMAIL;
use const STUDENT;

/**
 * Validation and creation of an account from the public registration form (port of the submit handler of the
 * legacy public/main/auth/registration.php). Everything restricting what a visitor may submit is enforced here,
 * from the same RegistrationRules the form was rendered with, never trusted from the client.
 */
class RegistrationService
{
    private const string FIREWALL = 'main';

    /**
     * Same ceiling as the login form (Symfony's own): hashing an unbounded password is a cheap CPU attack.
     */
    private const int PASSWORD_MAX_LENGTH = 4096;

    /**
     * Column sizes of the user table, and a sane cap for free text, so a long value is a field error, not a 500.
     */
    private const int NAME_MAX_LENGTH = 255;
    private const int EMAIL_MAX_LENGTH = 255;
    private const int OFFICIAL_CODE_MAX_LENGTH = 40;
    private const int PHONE_MAX_LENGTH = 64;
    private const int FREE_TEXT_MAX_LENGTH = 10000;

    public function __construct(
        private readonly RegistrationRulesProvider $rulesProvider,
        private readonly UserExtraFieldFormService $extraFieldForm,
        private readonly UserRepository $userRepository,
        private readonly LoginCaptchaManager $captchaManager,
        private readonly CourseInvitationRegistrationGate $invitationGate,
        private readonly RegistrationRedirectService $redirects,
        private readonly EntityManagerInterface $em,
        private readonly SymfonySecurity $symfonySecurity,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly UsernameHelper $usernameHelper,
        private readonly UserWriter $userWriter,
        private readonly UserAccountNotifier $userAccountNotifier,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly LanguageRepository $languageRepository,
        private readonly PasswordPolicyValidator $passwordPolicy,
        private readonly IsAllowedToEditHelper $isAllowedToEdit,
    ) {}

    /**
     * The key under which a visitor's CAPTCHA mistakes are counted: his network (the /64 for IPv6), never a
     * username, since the form's whole point is that there is no account yet.
     */
    public static function clientKey(?string $ip): string
    {
        if (null === $ip) {
            return 'unknown';
        }

        $packed = inet_pton($ip);
        if (false === $packed || 16 !== \strlen($packed)) {
            return $ip;
        }

        return bin2hex(substr($packed, 0, 8)).'/64';
    }

    /**
     * Seconds left on the block a visitor earned by mistyping the CAPTCHA too often (0: not blocked).
     * Same settings as the login form: captcha_number_mistakes_to_block_account / captcha_time_to_block.
     */
    public function captchaBlockedSeconds(Request $request): int
    {
        if (!$this->isCaptchaBlockingConfigured()) {
            return 0;
        }

        return $this->captchaManager->getRemainingBlockedSeconds($this->captchaStateKey($request));
    }

    /**
     * Terms shown on the form (workflows.load_term_conditions_section === 'login' only).
     *
     * @return array{acceptType: string, legalInfo: string, sections: list<array{title: string, content: string}>, hideAccept: bool}|null
     */
    public function getLegalTerms(): ?array
    {
        if ('login' !== $this->settingsManager->getSetting('workflows.load_term_conditions_section', true)) {
            return null;
        }

        return ChamiloHelper::getRegistrationLegalTerms();
    }

    /**
     * True when a user waits to accept the terms and conditions (the form is not shown to him: tc.php handles it).
     */
    public function isTermsAcceptancePending(): bool
    {
        if ('true' !== $this->settingsManager->getSetting('allow_terms_conditions', true)) {
            return false;
        }

        $pending = isset(Session::read('term_and_condition')['user_id']);
        if ($pending && $this->userHelper->isAnonymous() && 'course' === $this->settingsManager->getSetting('workflows.load_term_conditions_section', true)) {
            return false;
        }

        return $pending;
    }

    /**
     * Self-registration is closed whenever allow_registration is 'false', unless a valid course invitation opens it.
     *
     * @param array<string, mixed>|null $invitation
     */
    public function isOpen(?array $invitation): bool
    {
        return $this->invitationGate->canShowForm($invitation);
    }

    /**
     * A visitor with a pending terms-and-conditions acceptance reaches this page even when registration is closed.
     */
    public function hasTermsSession(): bool
    {
        return !empty(Session::read('term_and_condition')['user_id']);
    }

    /**
     * @param array<string, mixed>|null  $invitation
     * @param list<array<string, mixed>> $extraDefinitions
     * @param array<string, mixed>|null  $legalTerms
     *
     * @return array<string, string> field => translated error
     */
    public function validate(
        Request $request,
        RegistrationRules $rules,
        ?array $invitation,
        array $extraDefinitions,
        ?array $legalTerms,
    ): array {
        $payload = $request->request;
        $errors = [];
        $required = $this->translator->trans('Required field');

        $firstname = UserExtraFieldFormService::sanitizePlainText((string) $payload->get('firstname', ''));
        $lastname = UserExtraFieldFormService::sanitizePlainText((string) $payload->get('lastname', ''));
        if ('' === $lastname) {
            $errors['lastname'] = $required;
        } elseif (mb_strlen($lastname) > self::NAME_MAX_LENGTH) {
            $errors['lastname'] = $this->tooLong(self::NAME_MAX_LENGTH);
        }
        if ('' === $firstname && $rules->firstnameRequired) {
            $errors['firstname'] = $required;
        } elseif (mb_strlen($firstname) > self::NAME_MAX_LENGTH) {
            $errors['firstname'] = $this->tooLong(self::NAME_MAX_LENGTH);
        }

        $email = $this->resolveEmail($request, $invitation);
        if ('' === $email && ($rules->emailRequired || $rules->loginIsEmail)) {
            $errors['email'] = $required;
        } elseif ('' !== $email) {
            if (mb_strlen($email) > self::EMAIL_MAX_LENGTH) {
                $errors['email'] = $this->tooLong(self::EMAIL_MAX_LENGTH);
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = $this->translator->trans('The email address is not complete or contains some invalid characters');
            } elseif ($this->isEmailLimitReached($email)) {
                $errors['email'] = $this->translator->trans('This e-mail address has already been used by the maximum number of allowed accounts. Please use another.');
            }
        }

        $username = $rules->loginIsEmail ? $email : trim((string) $payload->get('username', ''));
        $loginField = $rules->loginIsEmail ? 'email' : 'username';
        if (!isset($errors[$loginField])) {
            if ('' === $username) {
                $errors[$loginField] = $required;
            } elseif (mb_strlen($username) > User::USERNAME_MAX_LENGTH) {
                $errors[$loginField] = \sprintf(
                    $this->translator->trans('The login needs to be maximum %s characters long'),
                    (string) User::USERNAME_MAX_LENGTH
                );
            } elseif (!$rules->loginIsEmail && !$this->usernameHelper->isValid($username)) {
                $errors[$loginField] = $this->translator->trans('Your login can only contain letters, numbers and _.-');
            } elseif (!$this->userRepository->isUsernameAvailable($username)) {
                $errors[$loginField] = $this->translator->trans('This login is already in use');
            }
        }

        $password = (string) $payload->get('pass1', '');
        $confirmation = (string) $payload->get('pass2', '');
        if ('' === $password) {
            $errors['pass1'] = $required;
        } elseif (\strlen($password) > self::PASSWORD_MAX_LENGTH) {
            $errors['pass1'] = $this->tooLong(self::PASSWORD_MAX_LENGTH);
        } elseif ($password !== $confirmation) {
            $errors['pass2'] = $this->translator->trans('You have typed two different passwords');
        } elseif ($rules->checkPassword && !$this->passwordPolicy->isValid($password)) {
            $errors['pass1'] = $this->translator->trans('this password  is too simple. Use a pass like this').': '.$this->passwordPolicy->generate();
        } elseif ($rules->strengthChecker && !$this->passwordPolicy->isValid($password)) {
            $errors['pass1'] = $this->translator->trans('Password too easy to guess').': '.$this->passwordPolicy->generate();
        }
        if ('' === $confirmation && !isset($errors['pass2'])) {
            $errors['pass2'] = $required;
        }

        if ($rules->phoneVisible && $rules->phoneRequired && '' === trim((string) $payload->get('phone', ''))) {
            $errors['phone'] = $required;
        }
        if ($rules->phoneVisible && mb_strlen(trim((string) $payload->get('phone', ''))) > self::PHONE_MAX_LENGTH) {
            $errors['phone'] = $this->tooLong(self::PHONE_MAX_LENGTH);
        }
        if ($rules->officialCodeVisible && mb_strlen(trim((string) $payload->get('officialCode', ''))) > self::OFFICIAL_CODE_MAX_LENGTH) {
            $errors['officialCode'] = $this->tooLong(self::OFFICIAL_CODE_MAX_LENGTH);
        }
        if ($rules->addressVisible && mb_strlen((string) $payload->get('address', '')) > self::FREE_TEXT_MAX_LENGTH) {
            $errors['address'] = $this->tooLong(self::FREE_TEXT_MAX_LENGTH);
        }
        if ($rules->languageVisible && $rules->languageRequired && '' === trim((string) $payload->get('language', ''))) {
            $errors['language'] = $required;
        }
        if ($rules->officialCodeVisible && $rules->officialCodeRequired && '' === trim((string) $payload->get('officialCode', ''))) {
            $errors['officialCode'] = $required;
        }

        $dateOfBirth = trim((string) $payload->get('dateOfBirth', ''));
        if ($rules->dateOfBirthVisible && '' !== $dateOfBirth && null === $this->parseDate($dateOfBirth)) {
            $errors['dateOfBirth'] = $this->translator->trans('Invalid format');
        }

        foreach ($rules->extendedProfile as $key => $isRequired) {
            $text = (string) $payload->get($key, '');
            if ($isRequired && '' === trim(strip_tags($text))) {
                $errors[$key] = $required;
            } elseif (mb_strlen($text) > self::FREE_TEXT_MAX_LENGTH) {
                $errors[$key] = $this->tooLong(self::FREE_TEXT_MAX_LENGTH);
            }
        }

        foreach ($rules->conditions as $condition) {
            if (!$this->isChecked($payload->all()['extra_'.$condition['variable']] ?? null)) {
                $errors['extra_'.$condition['variable']] = $required;
            }
        }

        foreach ($this->extraFieldForm->validate($request, $extraDefinitions, true) as $variable => $message) {
            $errors['extra_'.$variable] = $message;
        }
        foreach ($extraDefinitions as $definition) {
            $variable = (string) $definition['variable'];
            if (\in_array($variable, $rules->requiredExtraFields, true)
                && !isset($errors['extra_'.$variable])
                && $this->isExtraValueEmpty($request, $definition)
            ) {
                $errors['extra_'.$variable] = $required;
            }
        }

        if (null !== $legalTerms && !$legalTerms['hideAccept'] && !$payload->getBoolean('legalAccept')) {
            $errors['legalAccept'] = $required;
        }

        if ($this->captchaManager->isEnabled()) {
            if ('' === trim((string) $payload->get('captcha', ''))) {
                $errors['captcha'] = $this->translator->trans('Enter the characters you see on the image');
            } elseif (!$this->captchaManager->validateCaptcha($request, (string) $payload->get('captcha'))) {
                if ($this->isCaptchaBlockingConfigured()) {
                    $this->captchaManager->registerCaptchaMistake($this->captchaStateKey($request));
                }
                $errors['captcha'] = $this->translator->trans('The text you entered doesn\'t match the picture.');
            }
        }

        return $errors;
    }

    /**
     * Creates the account and performs everything that follows (approval/confirmation, login, redirects).
     * The request must have passed validate().
     *
     * @param array<string, mixed>|null  $invitation
     * @param list<array<string, mixed>> $extraDefinitions
     * @param array<string, mixed>|null  $legalTerms
     *
     * @return array<string, mixed> JSON-ready outcome; a "status" of "error" carries a translated "error"
     */
    public function register(
        Request $request,
        RegistrationRules $rules,
        ?array $invitation,
        array $extraDefinitions,
        ?array $legalTerms,
    ): array {
        $payload = $request->request;

        $firstname = UserExtraFieldFormService::sanitizePlainText((string) $payload->get('firstname', ''));
        $lastname = UserExtraFieldFormService::sanitizePlainText((string) $payload->get('lastname', ''));
        $email = $this->resolveEmail($request, $invitation);
        $username = $rules->loginIsEmail ? $email : trim((string) $payload->get('username', ''));
        // Make *sure* the login isn't too long.
        $username = substr($username, 0, User::USERNAME_MAX_LENGTH);

        // CWE-915: a visitor is a learner, or a teacher only when the platform allows it; any other value is
        // downgraded, whatever the client sent.
        $status = (int) $payload->get('status', STUDENT);
        if (!\in_array($status, $this->rulesProvider->allowedSelfRegistrationStatuses($rules), true)) {
            $status = STUDENT;
        }

        $officialCode = $rules->officialCodeVisible
            ? UserExtraFieldFormService::sanitizePlainText((string) $payload->get('officialCode', ''))
            : '';
        if ('' === $officialCode && '' !== $username) {
            $officialCode = strtoupper($username);
        }

        $phone = $rules->phoneVisible ? UserExtraFieldFormService::sanitizePlainText((string) $payload->get('phone', '')) : null;
        $address = $rules->addressVisible ? UserExtraFieldFormService::sanitizePlainText((string) $payload->get('address', '')) : '';
        $language = $this->resolveLanguage((string) $payload->get('language', ''), $rules);

        ['extra' => $extra, 'files' => $extraFiles] = $this->extraFieldForm->collectValues($request, $extraDefinitions);

        try {
            $user = $this->userWriter->create(new NewUser(
                $firstname,
                $lastname,
                $username,
                $email,
                (string) $payload->get('pass1', ''),
                status: $status,
                officialCode: $officialCode,
                phone: $phone,
                address: $address,
                locale: $language,
                creatorId: $this->resolveCreatorId(),
                extraFields: $extra,
                sendMail: true,
                notifyAdmins: true
            ));
        } catch (UserRefusedException $exception) {
            return ['status' => 'error', 'error' => $exception->getMessage()];
        }
        $userId = (int) $user->getId();

        if ($this->captchaManager->isEnabled()) {
            $this->captchaManager->resetCaptchaState($this->captchaStateKey($request));
        }

        $this->completeProfile($user, $rules, $request);
        $this->saveExtraFields($userId, $extra, $extraFiles);

        if (null !== $legalTerms && ($legalTerms['hideAccept'] || $payload->getBoolean('legalAccept'))) {
            ChamiloHelper::saveUserTermsAcceptance($userId, $legalTerms['acceptType']);
        }

        $this->redirects->subscribeToRememberedTargets($userId);

        $mode = (string) $this->settingsManager->getSetting('allow_registration', true);
        if ('approval' === $mode) {
            $this->userAccountNotifier->askApproval($user);
            $this->userWriter->setActive($userId, User::INACTIVE);
            $this->redirects->clearContext();

            return ['status' => 'approval', 'message' => $this->translator->trans('Your account has to be approved')];
        }
        if ('confirmation' === $mode) {
            $this->userWriter->setActive($userId, User::INACTIVE);
            $this->userAccountNotifier->askConfirmation($user);
            $this->redirects->clearContext();

            return [
                'status' => 'confirmation',
                'message' => $this->translator->trans('You need to confirm your account via e-mail to access the platform'),
            ];
        }

        $this->logIn($request, $user, $status, $firstname, $lastname, $email, $language);

        $redirectUrl = null;
        if (null !== $invitation) {
            $redirectUrl = $this->invitationGate->subscribeAndRedirect(
                $user,
                $invitation,
                fn (int $courseId, int $exerciseId): string => $this->redirects->buildDirectLinkRedirectUrl($courseId, $exerciseId)
            );
            $this->redirects->clearContext();
        }

        $redirectUrl ??= $this->redirects->redirectAfterRegistration($userId);

        return [
            'status' => 'created',
            'redirectUrl' => $redirectUrl,
            'after' => null === $redirectUrl ? $this->buildAfterRegistration($user, $status, $email) : null,
        ];
    }

    /**
     * An account created from an invitation link is tied to the invited address, whatever the client sent.
     *
     * @param array<string, mixed>|null $invitation
     */
    private function resolveEmail(Request $request, ?array $invitation): string
    {
        if (null !== $invitation) {
            return (string) $invitation['invitation']->getEmail();
        }

        return trim((string) $request->request->get('email', ''));
    }

    private function resolveLanguage(string $submitted, RegistrationRules $rules): string
    {
        if ($rules->languageVisible && '' !== $submitted && \array_key_exists($submitted, $this->languageRepository->getAllAvailableToArray())) {
            return $submitted;
        }

        return LanguageHelper::getRequestLocale();
    }

    /**
     * An anonymous requester gets a creator id: the first administrator.
     */
    private function resolveCreatorId(): int
    {
        if (!$this->userHelper->isAnonymous()) {
            return 0;
        }

        return $this->userRepository->getAdministratorIds(true)[0] ?? 1;
    }

    private function completeProfile(User $user, RegistrationRules $rules, Request $request): void
    {
        $payload = $request->request;
        $dirty = false;

        if ($rules->dateOfBirthVisible) {
            $date = $this->parseDate(trim((string) $payload->get('dateOfBirth', '')));
            if (null !== $date) {
                $user->setDateOfBirth($date);
                $dirty = true;
            }
        }

        $setters = [
            'competences' => $user->setCompetences(...),
            'diplomas' => $user->setDiplomas(...),
            'teach' => $user->setTeach(...),
            'openarea' => $user->setOpenarea(...),
        ];
        foreach (array_keys($rules->extendedProfile) as $key) {
            $setters[$key](Security::remove_XSS((string) $payload->get($key, '')));
            $dirty = true;
        }

        if ($dirty) {
            $this->em->flush();
        }
    }

    /**
     * @param array<string, mixed>                $extra
     * @param array<string, array<string, mixed>> $extraFiles
     */
    private function saveExtraFields(int $userId, array $extra, array $extraFiles): void
    {
        if ([] === $extra && [] === $extraFiles) {
            return;
        }

        $values = $extra + $extraFiles;
        $values['item_id'] = $userId;

        try {
            (new ExtraFieldValue('user'))->saveFieldValues($values);
        } catch (Throwable $exception) {
            // The account exists: do not fail the registration for a profile field.
            $this->logger->error('Failed to save extra field values of a newly registered user.', [
                'userId' => $userId,
                'exception' => $exception,
            ]);
        }
    }

    /**
     * Makes the new account the logged in user, as the legacy page did by hand.
     */
    private function logIn(Request $request, User $user, int $status, string $firstname, string $lastname, string $email, string $language): void
    {
        $session = $request->getSession();
        // Security::login() migrates the session id (session fixation) and stores the token the firewall
        // persists on the response; writing the token into the session by hand is lost after a first GET.
        $this->symfonySecurity->login($user, 'json_login', self::FIREWALL);

        $userData = [
            'firstName' => $firstname,
            'lastName' => $lastname,
            'mail' => $email,
            'language' => $language,
            'user_id' => $user->getId(),
            'id' => $user->getId(),
        ];
        $isAllowedCreateCourse = COURSEMANAGER === $status;

        Session::write('_user', $userData);
        Session::write('is_allowedCreateCourse', $isAllowedCreateCourse);
        Session::write('user_last_login_datetime', 0);
        $session->set('_locale_user', $user->getLocale());

        Container::getTrackELoginRepository()->createLoginRecord($user, new DateTime(), $request->getClientIp());
    }

    /**
     * The "after registration" page, as data: no HTML, the Vue form renders it.
     *
     * @return array<string, mixed>
     */
    private function buildAfterRegistration(User $user, int $status, string $email): array
    {
        $locale = $user->getLocale();
        $t = fn (string $id): string => $this->translator->trans($id, [], null, $locale);

        $after = [
            'greeting' => $t('Dear').' '.NameConventionHelper::formatName($user->getFirstname(), $user->getLastname()).',',
            'settingsRegistered' => $t('Your personal settings have been registered'),
            'emailSent' => '' !== $email ? $t('An e-mail has been sent to remind you of your login and password') : null,
            'diagnosticText' => null,
            'diagnosticUrl' => null,
            'message' => null,
            'primary' => null,
            'secondary' => null,
        ];

        if ('' !== $email && 'true' === $this->settingsManager->getSetting('session.allow_search_diagnostic', true)) {
            $after['diagnosticUrl'] = $this->accessUrlHelper->getRequestBaseUrl().'main/search/search.php';
            $after['diagnosticText'] = $t('Welcome, please go to diagnostic at %s.');
        }

        if (COURSEMANAGER === $status) {
            if ($this->isAllowedToEdit->canCreateCourse()) {
                $after['message'] = $t('You can now create your course');
            }
            $createLabel = 'true' === $this->settingsManager->getSetting('course_validation', true) ? 'Create a course request' : 'Create a course';
            $after['primary'] = ['label' => $t($createLabel), 'url' => '/resources/courses/new'];
            if ('true' !== $this->settingsManager->getSetting('course_validation', true)) {
                $after['secondary'] = ['label' => $t('Next'), 'url' => '/home'];
            }
        } elseif ('true' === $this->settingsManager->getSetting('catalog.allow_students_to_browse_courses', true)) {
            $after['message'] = $t('You can now select, in the list, the course you want access to');
            $after['primary'] = ['label' => $t('Next'), 'url' => $this->catalogueUrl()];
        } else {
            $after['primary'] = ['label' => $t('Next'), 'url' => '/home'];
        }

        $buyCourse = $this->redirects->consumeBuyCourseRedirect();
        if (null !== $buyCourse) {
            $after['primary'] = ['label' => $t('Next'), 'url' => $buyCourse];
        }

        return $after;
    }

    private function catalogueUrl(): string
    {
        $onlySessions = '1' === (string) $this->settingsManager->getSetting('catalog.show_courses_sessions', true);

        return $onlySessions ? '/catalogue/sessions' : '/catalogue/courses';
    }

    /**
     * Blocking is opt-in, as on the login form: an administrator who left "captcha_number_mistakes_to_block_account"
     * empty has not asked for it (the manager itself would otherwise treat that as "block on the first mistake").
     */
    private function isCaptchaBlockingConfigured(): bool
    {
        return $this->captchaManager->isEnabled()
            && (int) $this->settingsManager->getSetting('security.captcha_number_mistakes_to_block_account', true) > 0;
    }

    private function captchaStateKey(Request $request): string
    {
        return 'registration:'.self::clientKey($request->getClientIp());
    }

    private function tooLong(int $max): string
    {
        return \sprintf($this->translator->trans('This value is too long. It should have %s characters or less.'), (string) $max);
    }

    private function isChecked(mixed $raw): bool
    {
        foreach (\is_array($raw) ? $raw : [$raw] as $value) {
            if (\is_scalar($value) && '' !== (string) $value && '0' !== (string) $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function isExtraValueEmpty(Request $request, array $definition): bool
    {
        $key = 'extra_'.$definition['variable'];
        $valueType = $definition['valueType'];

        if (\in_array($valueType, [ExtraField::FIELD_TYPE_FILE_IMAGE, ExtraField::FIELD_TYPE_FILE], true)) {
            return null === $request->files->get($key);
        }

        $raw = $request->request->all()[$key] ?? null;
        foreach (\is_array($raw) ? $raw : [$raw] as $value) {
            if (\is_scalar($value) && '' !== trim((string) $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A calendar day, not an instant: midnight UTC, so that storing it in UTC keeps the same day.
     */
    private function parseDate(string $value): ?DateTime
    {
        if ('' === $value) {
            return null;
        }

        $date = DateTime::createFromFormat('!Y-m-d', substr($value, 0, 10), new DateTimeZone('UTC'));

        return false === $date ? null : $date;
    }

    /**
     * Whether the e-mail address already has the maximum of accounts the platform allows, 0 for no maximum.
     */
    private function isEmailLimitReached(string $email): bool
    {
        $limit = (int) $this->settingsManager->getSetting('platform.hosting_limit_identical_email', true);

        return $limit > 0 && $this->userRepository->countUsersByEmail($email) >= $limit;
    }
}
