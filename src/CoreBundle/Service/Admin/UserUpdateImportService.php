<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\CourseMembershipHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\UsernameHelper;
use Chamilo\CoreBundle\Repository\CourseRelUserRepository;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authorization\LoginAsAuthorizationChecker;
use Chamilo\CoreBundle\Security\PasswordPolicyValidator;
use Chamilo\CoreBundle\Security\TemporaryPasswordPolicy;
use Chamilo\CoreBundle\Service\User\UserChanges;
use Chamilo\CoreBundle\Service\User\UserRefusedException;
use Chamilo\CoreBundle\Service\User\UserRoleOptions;
use Chamilo\CoreBundle\Service\User\UserWriter;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const ARRAY_FILTER_USE_BOTH;
use const ARRAY_FILTER_USE_KEY;
use const FILTER_VALIDATE_EMAIL;

/** Update existing accounts only; never create a replacement account on a failed lookup. */
final readonly class UserUpdateImportService
{
    private const array COLUMNS = [
        'UserName', 'NewUserName', 'FirstName', 'LastName', 'Email', 'Password', 'AuthSource',
        'OfficialCode', 'PhoneNumber', 'Status', 'Active', 'ExpiryDate', 'ExpirationDate',
        'Language', 'language', 'Courses', 'ClassId', 'Sessions',
    ];
    private const array METADATA = ['UserId', 'RegistrationDate', 'LastLogin'];

    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $users,
        private AccessUrlRepository $urls,
        private AccessUrlScopeHelper $scope,
        private AuthenticationConfigHelper $auth,
        private UserImportService $import,
        private SettingsManager $settings,
        private TemporaryPasswordPolicy $passwordPolicy,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private UsernameHelper $usernameHelper,
        private CourseMembershipHelper $courseMembershipHelper,
        private UserWriter $userWriter,
        private UserRoleOptions $userRoleOptions,
        private LoginAsAuthorizationChecker $loginAsChecker,
        private LanguageRepository $languageRepository,
        private PasswordPolicyValidator $passwordRules,
    ) {}

    public function enabled(string $setting): bool
    {
        return $this->import->enabled($setting);
    }

    /**
     * @return array<string, ExtraField>
     */
    public function extraFields(bool $admin): array
    {
        $reserved = array_map('strtolower', [...self::COLUMNS, ...self::METADATA, 'PictureUri', 'ask_new_password']);
        $conditions = $this->settings->getDecodedSetting('profile.show_conditions_to_user');
        if (\is_array($conditions) && \is_array($conditions['conditions'] ?? null)) {
            foreach ($conditions['conditions'] as $condition) {
                if (\is_array($condition) && \is_string($condition['variable'] ?? null)) {
                    $reserved[] = strtolower($condition['variable']);
                }
            }
        }

        return array_filter($this->import->extraFields($admin), static fn (string $variable): bool => !\in_array(strtolower($variable), $reserved, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Resolve immutable account IDs before any writes. Never resolve a formerly missing
     * username against a newly renamed account when the next batch is processed.
     *
     * @param list<array<string, string>> $rows
     *
     * @return list<array{row: array<string, string>, targetId: int|null, duplicate: bool}>
     */
    public function prepare(#[SensitiveParameter] array $rows, User $actor, AccessUrl $url, bool $admin): array
    {
        $seen = [];
        $destinations = [];
        $pending = [];
        foreach ($rows as $row) {
            $name = trim($row['UserName']);
            $canonical = $this->users->canonicalize($name);
            $target = $this->users->findByUsernameCaseInsensitive($name);
            $id = null;
            if ($target instanceof User && $this->canEdit($target, $actor, $url, $admin)) {
                $id = $target->getId();
            }
            $destination = $this->enabled('profile.login_is_email') ? trim($row['Email'] ?? '') : trim($row['NewUserName'] ?? '');
            $destination = $this->users->canonicalize($destination);
            $duplicate = isset($seen[$canonical]) || ('' !== $destination && isset($destinations[$destination]));
            $seen[$canonical] = true;
            if ('' !== $destination) {
                $destinations[$destination] = true;
            }
            $pending[] = ['row' => $row, 'targetId' => $id, 'duplicate' => $duplicate];
        }

        return $pending;
    }

    /**
     * @param array<string, string>     $row
     * @param array<string, ExtraField> $fields
     *
     * @return array{username: string, name: string, email: string, status: string, messages: list<string>, userId: int|null}
     */
    public function updateRow(#[SensitiveParameter] array $row, ?int $targetId, AccessUrl $url, User $actor, bool $admin, bool $sendMail, bool $resetPassword, bool $forcePassword, bool $clearEmptyFields, array $fields): array
    {
        $original = trim($row['UserName'] ?? '');
        $result = ['username' => mb_substr($original, 0, 255), 'name' => '', 'email' => '', 'status' => 'error', 'messages' => [], 'userId' => null];

        try {
            if (null === $targetId) {
                throw new UserImportValidationException('User not found or access denied.');
            }
            $user = $this->users->find($targetId);
            if (!$user instanceof User || !$this->canEdit($user, $actor, $url, $admin)) {
                throw new UserImportValidationException('User not found or access denied.');
            }
            if ($this->users->canonicalize($user->getUsername()) !== $this->users->canonicalize($original)) {
                throw new UserImportValidationException('The user has changed since the import started.');
            }
            // Omitted values never change account data. Explicit empty values can
            // clear optional profile fields only when the operator opted in.
            $clearable = ['Email', 'OfficialCode', 'PhoneNumber', 'ExpiryDate', ...array_keys($fields)];
            if (\in_array($this->settings->getSetting('registration.firstname_required'), [false, 'false', 0, '0'], true)) {
                $clearable[] = 'FirstName';
            }
            $row = array_filter($row, static fn (string $value, string $key): bool => '' !== trim($value) || ($clearEmptyFields && \in_array($key, $clearable, true)), ARRAY_FILTER_USE_BOTH);
            $warnings = [];
            foreach (array_keys($row) as $column) {
                if (!\in_array($column, [...self::COLUMNS, ...self::METADATA], true) && !isset($fields[$column])) {
                    $warnings[] = $this->translator->trans('One or more fields contain invalid values.').': '.$column;
                }
            }
            $first = isset($row['FirstName']) ? UserExtraFieldFormService::sanitizePlainText($row['FirstName']) : $user->getFirstname();
            $last = isset($row['LastName']) ? UserExtraFieldFormService::sanitizePlainText($row['LastName']) : $user->getLastname();
            if ((isset($row['FirstName']) && (('' === $first && !\in_array('FirstName', $clearable, true)) || mb_strlen((string) $first) > 255)) || (isset($row['LastName']) && ('' === $last || mb_strlen((string) $last) > 255))) {
                throw new UserImportValidationException('One or more fields contain invalid values.');
            }
            $email = isset($row['Email']) ? trim($row['Email']) : $user->getEmail();
            if (isset($row['Email']) && (mb_strlen($email) > 255 || ('' === $email ? $this->import->emailRequired() : !filter_var($email, FILTER_VALIDATE_EMAIL)))) {
                throw new UserImportValidationException('Please enter a valid e-mail address !');
            }
            $emailLogin = $this->enabled('profile.login_is_email');
            $name = trim($row['NewUserName'] ?? $user->getUsername());
            if ($emailLogin) {
                if (isset($row['NewUserName']) && $name !== $email) {
                    throw new UserImportValidationException('Invalid username');
                }
                if (isset($row['Email']) || isset($row['NewUserName'])) {
                    $name = $email;
                }
            }
            if ($name !== $user->getUsername()) {
                if ('' === $name || ($emailLogin ? !filter_var($name, FILTER_VALIDATE_EMAIL) : (\strlen($name) > User::USERNAME_MAX_LENGTH || !$this->usernameHelper->isValid($name)))) {
                    throw new UserImportValidationException('Invalid username');
                }
                $other = $this->users->findByUsernameCaseInsensitive($name);
                if (null !== $other && $other->getId() !== $targetId) {
                    throw new UserImportValidationException('This login is not available');
                }
            }
            $status = isset($row['Status']) ? $this->status($row['Status']) : $user->getStatus();
            $active = $user->getActive();
            if (isset($row['Active'])) {
                $value = trim($row['Active']);
                if (!\in_array($value, ['0', '1', '-1'], true)) {
                    throw new UserImportValidationException('Invalid account status');
                }
                $active = (int) $value;
            }
            if ($actor->getId() === $targetId && ($status !== $user->getStatus() || $active !== $user->getActive())) {
                throw new UserImportValidationException('Access denied.');
            }
            if ($status !== $user->getStatus()) {
                $role = User::getRoleFromStatus($status);
                if (!$this->userRoleOptions->areAllowed([$role]) || (!$admin && !\in_array($role, ['ROLE_STUDENT', 'ROLE_TEACHER', 'ROLE_INVITEE'], true))) {
                    throw new UserImportValidationException('Access denied.');
                }
                if (HRM === $status && $this->courseMembershipHelper->isSubscribedToAnyCourse($targetId)) {
                    throw new UserImportValidationException('The status of this user cannot be changed to human resources manager.');
                }
                if (STUDENT === $status) {
                    /** @var CourseRelUserRepository $repository */
                    $repository = $this->em->getRepository(CourseRelUser::class);
                    if ($repository->countTaughtCoursesForUser($user) > 0 || [] !== $user->getSessionsAsGeneralCoach() || [] !== $user->getSessionsAsAdmin()) {
                        throw new UserImportValidationException('Role change denied due to incompatible current assignments:');
                    }
                }
            }
            $auth = $user->getAuthSourcesAuthentications($url);
            $previousAuth = $auth;
            if (isset($row['AuthSource'])) {
                $auth = array_values(array_unique(array_filter(array_map('trim', explode(',', $row['AuthSource'])))));
                if ([] === $auth || [] !== array_diff($auth, $this->auth->getAuthSourceAuthentications($url))) {
                    throw new UserImportValidationException('Authentication source unavailable.');
                }
            }
            $forcePassword = $forcePassword && $this->enabled('security.force_renew_password_at_first_login');
            $password = null;
            if ($resetPassword || isset($row['Password'])) {
                if (!\in_array(UserAuthSource::PLATFORM, $auth, true)) {
                    throw new UserImportValidationException('Authentication source unavailable.');
                }
                if ($resetPassword) {
                    $password = $this->passwordRules->generate();
                    $sendMail = true;
                } else {
                    if (!$this->enabled('security.admins_can_set_users_pass')) {
                        throw new UserImportValidationException('Access denied.');
                    }
                    $password = $row['Password'];
                    if ('0' === $password || \strlen($password) > 4096 || ($this->enabled('security.check_password') && !$this->passwordRules->isValid($password))) {
                        throw new UserImportValidationException('The password is too short');
                    }
                }
            }
            // The same rule as the user form: these fields give access to the account.
            if ($actor->getId() !== $targetId
                && ($auth !== $previousAuth || null !== $password || $email !== $user->getEmail() || $status !== $user->getStatus())
                && !$this->loginAsChecker->canLoginAs($actor, $user)
            ) {
                throw new UserImportValidationException('Access denied.');
            }
            if ($forcePassword && !\in_array(UserAuthSource::PLATFORM, $auth, true)) {
                throw new UserImportValidationException('Authentication source unavailable.');
            }
            if ($sendMail && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new UserImportValidationException('Please enter a valid e-mail address !');
            }
            $expiration = $user->getExpirationDate()?->format('c');
            if (isset($row['ExpiryDate'])) {
                $expiration = $this->expiration($row['ExpiryDate'], $admin);
            }
            // Avoid invalidating the actor's authenticated session midway through a batch.
            if ($actor->getId() === $targetId && ($name !== $user->getUsername() || $auth !== $previousAuth || null !== $password || $forcePassword || $expiration !== $user->getExpirationDate()?->format('c'))) {
                throw new UserImportValidationException('Access denied.');
            }
            $language = $user->getLocale();
            if (isset($row['Language']) || isset($row['language'])) {
                $language = $this->locale($row['Language'] ?? $row['language']);
            }
            $officialCode = isset($row['OfficialCode']) ? UserExtraFieldFormService::sanitizePlainText($row['OfficialCode']) : $user->getOfficialCode();
            $phone = isset($row['PhoneNumber']) ? UserExtraFieldFormService::sanitizePlainText($row['PhoneNumber']) : $user->getPhone();
            if ((isset($row['OfficialCode']) && mb_strlen((string) $officialCode) > 255) || (isset($row['PhoneNumber']) && mb_strlen((string) $phone) > 255)) {
                throw new UserImportValidationException('One or more fields contain invalid values.');
            }

            $hasNewLogin = $auth !== $previousAuth || null !== $password;
            $hasProfileChange = $first !== $user->getFirstname() || $last !== $user->getLastname() || $email !== $user->getEmail()
                || $name !== $user->getUsername() || $status !== $user->getStatus() || $active !== $user->getActive()
                || $officialCode !== $user->getOfficialCode() || $phone !== $user->getPhone() || $language !== $user->getLocale()
                || $expiration !== $user->getExpirationDate()?->format('c') || $hasNewLogin || $sendMail;
            $hasOtherChange = $forcePassword || isset($row['Courses']) || isset($row['ClassId']) || isset($row['Sessions']) || [] !== array_intersect_key($row, $fields);
            if (!$hasProfileChange && !$hasOtherChange) {
                $result['status'] = 'partial';
                $result['messages'] = [...$warnings, $this->translator->trans('No changes requested.')];

                return $result;
            }
            // The policy is issued before the flush that writes the password, not after sending the e-mail.
            if (null !== $password) {
                $this->passwordPolicy->issue($user);
            }
            if ($forcePassword) {
                $user->markTemporaryPassword($user->getPasswordTemporaryExpiresAt());
            }
            if ($hasProfileChange) {
                try {
                    $this->userWriter->update($user, new UserChanges(
                        $first,
                        $last,
                        $name,
                        $email,
                        $status,
                        $active,
                        $language,
                        $officialCode,
                        $phone,
                        $user->getAddress(),
                        expirationDate: $expiration,
                        hrDeptId: $user->getHrDeptId() ?? 0,
                        password: $password,
                        authSources: $hasNewLogin ? $auth : null,
                        sendMail: $sendMail,
                        senderId: (int) $user->getCreatorId()
                    ));
                } catch (UserRefusedException) {
                    $this->em->refresh($user);

                    throw new UserImportValidationException('An error occurred. Please try again.');
                }
            }
            if (!$hasProfileChange && $forcePassword) {
                $this->users->updateUser($user);
            }
            $result['userId'] = $targetId;
            $result['username'] = $user->getUsername();
            $result['name'] = mb_substr(trim(($user->getFirstname() ?? '').' '.($user->getLastname() ?? '')), 0, 511);
            $result['email'] = mb_substr($user->getEmail(), 0, 255);
            $warnings = [...$warnings, ...$this->import->enroll($row, $url, $actor, $admin, $targetId, $status)];
            foreach ($fields as $variable => $field) {
                if (!isset($row[$variable])) {
                    continue;
                }
                $value = UserExtraFieldFormService::sanitizePlainText($row[$variable]);
                foreach ($field->getOptions() as $option) {
                    if ($option->getDisplayText() === $value) {
                        $value = (string) $option->getValue();

                        break;
                    }
                }
                if (!$this->userWriter->saveExtraField($targetId, $variable, $value)) {
                    $warnings[] = $this->translator->trans('One or more fields contain invalid values.').': '.$variable;
                }
            }
            $result['status'] = [] === $warnings ? 'success' : 'partial';
            $result['messages'] = $warnings;
        } catch (UserImportValidationException $exception) {
            $result['messages'][] = $this->translator->trans($exception->getMessage());
            if (null !== $result['userId']) {
                $result['status'] = 'partial';
            }
        } catch (Throwable $exception) {
            // A persistence or notification failure may occur after a write. Pause
            // the batch; never retry a password change or enrolment automatically.
            $this->logger->warning('User update import operation failed.', ['exceptionType' => $exception::class, 'userId' => $targetId]);
            $result['status'] = 'uncertain';
            $result['messages'][] = $this->translator->trans('The import could not be completed for this user. Check the user list before retrying.');
        }

        return $result;
    }

    private function canEdit(User $target, User $actor, AccessUrl $url, bool $admin): bool
    {
        return null !== $target->getId()
            && User::SOFT_DELETED !== $target->getActive()
            && $this->urls->isUrlActiveForUser($url, $target)
            && $this->scope->canManageAccount($actor, $target, true)
            && $this->scope->canEditUser($actor, $target)
            && ($admin || $target->getId() === $actor->getId() || (!$target->isAdmin() && !$target->isSuperAdmin() && !$target->isSessionAdmin() && \in_array($target->getStatus(), [STUDENT, CourseRelUser::TEACHER, INVITEE], true)));
    }

    private function status(string $value): int
    {
        $value = strtolower(trim($value));
        foreach ([CourseRelUser::TEACHER => 'teacher', STUDENT => 'user', HRM => 'drh', SESSIONADMIN => 'session_admin', INVITEE => 'invited', STUDENT_BOSS => 'student_boss'] as $id => $label) {
            if ((string) $id === $value || $label === $value) {
                return $id;
            }
        }

        throw new UserImportValidationException("This status doesn't exist");
    }

    private function expiration(string $value, bool $admin): ?string
    {
        $value = trim($value);
        if (\in_array($value, ['', '0000-00-00', '0000-00-00 00:00:00'], true)) {
            if (!$admin && $this->enabled('registration.user_hide_never_expire_option')) {
                throw new UserImportValidationException('Access denied.');
            }

            return null;
        }
        $zone = new DateTimeZone(DateTimeHelper::resolveTimezone());
        foreach (['Y-m-d H:i:s', 'Y-m-d'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value, $zone);
            if (false !== $date && $date->format($format) === $value) {
                return $date->format('c');
            }
        }

        throw new UserImportValidationException('Invalid expiration date');
    }

    private function locale(string $value): string
    {
        $value = trim($value);
        if (isset($this->languageRepository->getAllAvailableToArray()[$value])) {
            return $value;
        }
        $language = $this->em->getRepository(Language::class)->findOneBy(['englishName' => $value, 'available' => true]);
        if (!$language instanceof Language) {
            throw new UserImportValidationException('One or more fields contain invalid values.');
        }

        return $language->getIsocode();
    }
}
