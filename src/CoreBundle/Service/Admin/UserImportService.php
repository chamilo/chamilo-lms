<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CourseUserLimitHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\LoginOnlyUrlAccessHelper;
use Chamilo\CoreBundle\Helpers\UsernameHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Repository\TagRepository;
use Chamilo\CoreBundle\Security\PasswordPolicyValidator;
use Chamilo\CoreBundle\Service\Enrollment\CourseSubscriptionWriter;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Service\Enrollment\UserCreationEnrollmentService;
use Chamilo\CoreBundle\Service\User\NewUser;
use Chamilo\CoreBundle\Service\User\UserRefusedException;
use Chamilo\CoreBundle\Service\User\UserRoleOptions;
use Chamilo\CoreBundle\Service\User\UserWriter;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CGroupRelUsergroup;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use RedirectionPlugin;
use RuntimeException;
use SensitiveParameter;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use UserGroupModel;

use const FILTER_VALIDATE_EMAIL;

/** The admin import shares the same account creation and enrollment rules as the existing admin user form. */
final readonly class UserImportService
{
    public const array COLUMNS = [
        'LastName', 'FirstName', 'Email', 'UserName', 'Password', 'AuthSource', 'OfficialCode',
        'language', 'PhoneNumber', 'Status', 'Active', 'ExpiryDate',
    ];
    private const array RESERVED = [
        ...self::COLUMNS, 'UserId', 'LastLogin', 'RegistrationDate', 'ExpirationDate',
        'Courses', 'Sessions', 'ClassId', 'Redirection', 'already_logged_in',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $users,
        private AccessUrlRepository $urls,
        private AuthenticationConfigHelper $auth,
        private LoginOnlyUrlAccessHelper $loginOnlyUrlAccess,
        private UserCreationEnrollmentService $enrollment,
        private SettingsManager $settings,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private UsernameHelper $usernameHelper,
        private CourseUserLimitHelper $courseUserLimitHelper,
        private SessionRepository $sessionRepository,
        private SessionSubscriptionWriter $sessionSubscriptions,
        private CourseSubscriptionWriter $courseSubscriptions,
        private UserWriter $userWriter,
        private UserRoleOptions $userRoleOptions,
        private TagRepository $tagRepository,
        private CidReqHelper $cidReqHelper,
        private LanguageRepository $languageRepository,
        private PasswordPolicyValidator $passwordPolicy,
    ) {}

    /**
     * @return array<string, ExtraField>
     */
    public function extraFields(bool $admin): array
    {
        $fields = [];
        $reserved = array_map('strtolower', self::RESERVED);
        foreach ($this->em->getRepository(ExtraField::class)->findBy(['itemType' => ExtraField::USER_FIELD_TYPE], ['fieldOrder' => 'ASC', 'id' => 'ASC']) as $field) {
            if (!\in_array(strtolower($field->getVariable()), $reserved, true)
                && !\in_array($field->getValueType(), [ExtraField::FIELD_TYPE_FILE, ExtraField::FIELD_TYPE_FILE_IMAGE], true)
                && ($admin || ($field->isVisibleToSelf() && $field->isChangeable()))) {
                $fields[$field->getVariable()] = $field;
            }
        }

        return $fields;
    }

    public function emailRequired(): bool
    {
        $required = $this->settings->getSetting('registration.required_profile_fields');

        return $this->enabled('profile.login_is_email') || (\is_array($required) && \in_array('email', $required, true));
    }

    public function enabled(string $setting): bool
    {
        return \in_array($this->settings->getSetting($setting), [true, 'true', 1, '1'], true);
    }

    /**
     * Allocate stable generated logins before any writes. If a response is lost, a resumed
     * batch cannot create a second account under a different generated login.
     *
     * @param list<array<string, string>> $rows
     *
     * @return list<array<string, string>>
     */
    public function prepare(#[SensitiveParameter] array $rows): array
    {
        $emailLogin = $this->enabled('profile.login_is_email');
        $random = $this->enabled('platform.generate_random_login');
        $reserved = [];
        foreach ($rows as &$row) {
            $name = $emailLogin ? trim($row['Email'] ?? '') : trim($row['UserName'] ?? '');
            if (!$emailLogin && '' !== $name && \strlen($name) <= User::USERNAME_MAX_LENGTH) {
                $name = UsernameHelper::removeSpaces($name);
                $row['UserName'] = $name;
            }
            if ('' !== $name) {
                $reserved[$this->users->canonicalize($name)] = true;
            }
        }
        unset($row);
        foreach ($rows as &$row) {
            if ($emailLogin) {
                $row['UserName'] = trim($row['Email'] ?? '');

                continue;
            }
            $name = trim($row['UserName'] ?? '');
            if ('' !== $name) {
                // Do not silently shorten an explicitly supplied login.
                if (\strlen($name) <= User::USERNAME_MAX_LENGTH) {
                    $row['UserName'] = UsernameHelper::removeSpaces($name);
                }

                continue;
            }
            $base = $random ? bin2hex(random_bytes(5)) : $this->usernameHelper->createUniqueFromName($row['FirstName'] ?? '', $row['LastName'] ?? '');
            if ('' === $base) {
                $base = 'user'.bin2hex(random_bytes(6));
            }
            $name = $base;
            $suffix = 1;
            while (isset($reserved[$this->users->canonicalize($name)]) || null !== $this->users->findByUsernameCaseInsensitive($name)) {
                $suffixString = (string) ++$suffix;
                $name = substr($base, 0, User::USERNAME_MAX_LENGTH - \strlen($suffixString)).$suffixString;
            }
            $reserved[$this->users->canonicalize($name)] = true;
            $row['UserName'] = $name;
        }
        unset($row);

        return $rows;
    }

    /**
     * Never return passwords or raw exception messages to the browser.
     *
     * @param array<string, string>     $row
     * @param array<string, ExtraField> $fields
     *
     * @return array{username: string, name: string, email: string, status: string, messages: list<string>, userId: int|null}
     */
    public function importRow(#[SensitiveParameter] array $row, AccessUrl $url, User $actor, bool $admin, bool $sendMail, bool $uniqueEmail, array $fields): array
    {
        $first = UserExtraFieldFormService::sanitizePlainText($row['FirstName'] ?? '');
        $last = UserExtraFieldFormService::sanitizePlainText($row['LastName'] ?? '');
        $email = trim($row['Email'] ?? '');
        $username = trim($row['UserName'] ?? '');
        $result = ['username' => mb_substr($username, 0, 255), 'name' => mb_substr(trim($first.' '.$last), 0, 511), 'email' => mb_substr($email, 0, 255), 'status' => 'error', 'messages' => [], 'userId' => null];

        try {
            if ('' === $last || ('' === $first && !\in_array($this->settings->getSetting('registration.firstname_required'), [false, 'false', 0, '0'], true))) {
                throw new UserImportValidationException('Required field');
            }
            if (mb_strlen($first) > 255 || mb_strlen($last) > 255 || mb_strlen($email) > 255) {
                throw new UserImportValidationException('One or more fields contain invalid values.');
            }
            if (('' === $email && ($uniqueEmail || $this->emailRequired())) || ('' !== $email && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
                throw new UserImportValidationException('Please enter a valid e-mail address !');
            }
            $emailLogin = $this->enabled('profile.login_is_email');
            if ('' === $username || ($emailLogin && $username !== $email) || (!$emailLogin && (\strlen($username) > User::USERNAME_MAX_LENGTH || !$this->usernameHelper->isValid($username)))) {
                throw new UserImportValidationException('Invalid username');
            }
            if (null !== $this->users->findByUsernameCaseInsensitive($username)) {
                throw new UserImportValidationException('This login is not available');
            }
            if ($uniqueEmail && null !== $this->users->findByEmailCaseInsensitive($email)) {
                throw new UserImportValidationException('This email is already in use on the platform.');
            }
            $status = $this->status($row['Status'] ?? '');
            $role = User::getRoleFromStatus($status);
            if (!$this->userRoleOptions->areAllowed([$role]) || (!$admin && !\in_array($role, ['ROLE_STUDENT', 'ROLE_TEACHER', 'ROLE_INVITEE'], true))) {
                throw new UserImportValidationException('Access denied.');
            }
            $auth = array_values(array_unique(array_filter(array_map('trim', explode(',', $row['AuthSource'] ?? '')), static fn (string $v): bool => '' !== $v)));
            $auth = [] === $auth ? [UserAuthSource::PLATFORM] : $auth;
            if ([] !== array_diff($auth, $this->auth->getAuthSourceAuthentications($url))) {
                throw new UserImportValidationException('Authentication source unavailable.');
            }
            $password = $row['Password'] ?? '';
            if (!\in_array(UserAuthSource::PLATFORM, $auth, true)) {
                $password = 'PLACEHOLDER';
            } elseif ('' === $password || !$this->enabled('security.admins_can_set_users_pass')) {
                $password = $this->passwordPolicy->generate();
            } elseif ('0' === $password || \strlen($password) > 4096 || ($this->enabled('security.check_password') && !$this->passwordPolicy->isValid($password))) {
                throw new UserImportValidationException('The password is too short');
            }
            $active = trim($row['Active'] ?? '1');
            if ('' === $active) {
                $active = '1';
            }
            if (!\in_array($active, ['1', '0', '-1'], true)) {
                throw new UserImportValidationException('Invalid account status');
            }
            $expiration = $this->expiration($row, $admin);
            $officialCode = UserExtraFieldFormService::sanitizePlainText($row['OfficialCode'] ?? '');
            $phone = UserExtraFieldFormService::sanitizePlainText($row['PhoneNumber'] ?? '');
            if (mb_strlen($officialCode) > 40 || mb_strlen($phone) > 255) {
                throw new UserImportValidationException('One or more fields contain invalid values.');
            }
            $redirection = trim($row['Redirection'] ?? '');
            if ('' !== $redirection && (!$admin || !$this->enabled('workflows.plugin_redirection_enabled') || str_contains($redirection, '\\') || !class_exists(RedirectionPlugin::class) || !RedirectionPlugin::isAllowedRedirectUrl($redirection))) {
                throw new UserImportValidationException('Invalid redirection URL');
            }
            foreach ($this->parts($row['ClassId'] ?? '') as $value) {
                $ids = $this->enrollment->readIds([$value]);
                $class = null === $ids ? null : $this->em->find(Usergroup::class, $ids[0]);
                if (!$admin || !$class instanceof Usergroup || !$this->classAllowed($class, $url, null)) {
                    throw new UserImportValidationException('Subscription not allowed');
                }
            }
            $user = $this->userWriter->create(new NewUser(
                $first,
                $last,
                $username,
                $email,
                $password,
                status: $status,
                officialCode: $officialCode,
                phone: $phone,
                locale: $this->locale($row['language'] ?? ''),
                authSources: $auth,
                expirationDate: $expiration,
                active: '1' === $active ? User::ACTIVE : User::INACTIVE,
                creatorId: (int) $actor->getId(),
                isTemporary: true,
                sendMail: $sendMail,
            ));
            $id = (int) $user->getId();
            $result['userId'] = $id;
            $result['status'] = 'success';
            $result['messages'][] = $this->translator->trans('The user has been added');
            if (!$this->urls->isUrlActiveForUser($url, $user)) {
                throw new RuntimeException('Created account is not registered on the current portal.');
            }
            $this->loginOnlyUrlAccess->grantOnCreation($user, $url);
            if ('' !== $redirection && !RedirectionPlugin::insert($id, $redirection)) {
                $result['messages'][] = $this->translator->trans('Invalid redirection URL');
                $result['status'] = 'partial';
            }
            $warnings = $this->enroll($row, $url, $actor, $admin, $id, $status);
            foreach ($fields as $variable => $field) {
                if (!isset($row[$variable])) {
                    continue;
                }
                $value = UserExtraFieldFormService::sanitizePlainText($row[$variable]);
                if (ExtraField::FIELD_TYPE_TAG === $field->getValueType()) {
                    foreach (array_filter(array_map('trim', explode(',', $value))) as $tag) {
                        if (mb_strlen($tag) > 255 || !$this->tagRepository->addToUser($tag, $id, (int) $field->getId())) {
                            $warnings[] = $this->translator->trans('One or more fields contain invalid values.').': '.$variable;
                        }
                    }

                    continue;
                }
                foreach ($field->getOptions() as $option) {
                    if ($option->getDisplayText() === $value) {
                        $value = (string) $option->getValue();

                        break;
                    }
                }
                if (!$this->userWriter->saveExtraField($id, $variable, $value)) {
                    $warnings[] = $this->translator->trans('One or more fields contain invalid values.').': '.$variable;
                }
            }
            if ([] !== $warnings) {
                $result['messages'] = [...$result['messages'], ...$warnings];
                $result['status'] = 'partial';
            }
        } catch (UserRefusedException $exception) {
            $result['messages'][] = $exception->getMessage();
        } catch (UserImportValidationException $exception) {
            // Validation exceptions are raised above with fixed, translatable messages.
            $result['messages'][] = $this->translator->trans($exception->getMessage());
            if (null !== $result['userId']) {
                $result['status'] = 'partial';
            }
        } catch (Throwable $exception) {
            // A notification or enrollment can fail after persistence. Do not retry creation automatically.
            $this->logger->warning('User import operation failed.', ['exceptionType' => $exception::class, 'userId' => $result['userId']]);
            $result['status'] = 'uncertain';
            $result['messages'][] = $this->translator->trans('The import could not be completed for this user. Check the user list before retrying.');
        }

        return $result;
    }

    private function status(string $value): int
    {
        $value = strtolower(trim($value));
        $statuses = [CourseRelUser::TEACHER => 'teacher', STUDENT => 'user', DRH => 'drh', SESSIONADMIN => 'session_admin', INVITEE => 'invited', STUDENT_BOSS => 'student_boss'];
        if ('' === $value) {
            return STUDENT;
        }
        foreach ($statuses as $id => $label) {
            if ((string) $id === $value || $label === $value) {
                return $id;
            }
        }

        throw new UserImportValidationException("This status doesn't exist");
    }

    /**
     * @param array<string, string> $row
     */
    private function expiration(array $row, bool $admin): ?string
    {
        $value = trim($row['ExpiryDate'] ?? '');
        if ('' === $value || '0000-00-00 00:00:00' === $value || '0000-00-00' === $value) {
            if (!$admin && $this->enabled('registration.user_hide_never_expire_option')) {
                return DateTimeHelper::localTimeYmdHis('+'.(int) $this->settings->getSetting('profile.account_valid_duration').' day');
            }

            return null;
        }
        // Current exports store UTC; historical import files without export metadata use the portal time zone.
        $zone = new DateTimeZone(isset($row['UserId'], $row['RegistrationDate']) ? 'UTC' : DateTimeHelper::resolveTimezone());
        foreach (['Y-m-d H:i:s', 'Y-m-d'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value, $zone);
            if (false !== $date && $date->format($format) === $value) {
                return $date->format('Y-m-d\TH:i:sP');
            }
        }

        throw new UserImportValidationException('Invalid expiration date');
    }

    private function locale(string $value): string
    {
        $value = trim($value);
        if ('' === $value || isset($this->languageRepository->getAllAvailableToArray()[$value])) {
            return $value;
        }
        $language = $this->em->getRepository(Language::class)->findOneBy(['englishName' => $value, 'available' => true]);

        return $language instanceof Language ? $language->getIsocode() : '';
    }

    /**
     * @return list<string>
     */
    private function parts(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode('|', $value)), static fn (string $v): bool => '' !== $v)));
    }

    /**
     * @param array<string, string> $row
     *
     * @return list<string>
     */
    public function enroll(array $row, AccessUrl $url, User $actor, bool $admin, int $userId, int $status): array
    {
        $warnings = [];
        foreach ($this->parts($row['Courses'] ?? '') as $code) {
            $course = $this->em->getRepository(Course::class)->findOneBy(['code' => $code, 'deletedAt' => null]);
            if (!$admin || !$course instanceof Course || null === $this->enrollment->validateSelection($url, [(int) $course->getId()], []) || 0 !== (int) $this->cidReqHelper->getSessionId()) {
                $warnings[] = $this->translator->trans('Subscription not allowed').': '.mb_substr($code, 0, 100);

                continue;
            }
            $id = (int) $course->getId();
            if ($this->courseUserLimitHelper->wouldExceed($id, [$userId])) {
                $warnings[] = $this->translator->trans('Subscription not allowed').': '.mb_substr($code, 0, 100);

                continue;
            }
            if (!$this->courseSubscriptions->subscribe($userId, $id, $status)->done) {
                $warnings[] = $this->translator->trans('Subscription not allowed').': '.mb_substr($code, 0, 100);
            }
        }
        foreach ($this->parts($row['Sessions'] ?? '') as $value) {
            $ids = $this->enrollment->readIds([$value]);
            $session = null === $ids ? null : $this->em->find(Session::class, $ids[0]);
            if (!$session instanceof Session || null === $this->enrollment->validateSelection($url, [], [(int) $session->getId()]) || (!$admin && !$session->hasUserAsSessionAdmin($actor) && !$this->enabled('session.allow_session_admins_to_manage_all_sessions'))) {
                $warnings[] = $this->translator->trans('Subscription not allowed').': '.mb_substr($value, 0, 100);

                continue;
            }
            if (!$this->sessionSubscriptions->subscribeStudents((int) $session->getId(), [$userId], Session::READ_ONLY)
                || !$this->sessionRepository->isStudentInSession((int) $session->getId(), $userId)) {
                $warnings[] = $this->translator->trans('Subscription not allowed').': '.mb_substr($value, 0, 100);
            }
        }
        foreach ($this->parts($row['ClassId'] ?? '') as $value) {
            $ids = $this->enrollment->readIds([$value]);
            $class = null === $ids ? null : $this->em->find(Usergroup::class, $ids[0]);
            if (!$admin || !$class instanceof Usergroup || !$this->classAllowed($class, $url, $userId)) {
                $warnings[] = $this->translator->trans('Subscription not allowed').': '.mb_substr($value, 0, 100);

                continue;
            }
            (new UserGroupModel())->subscribe_users_to_usergroup((int) $class->getId(), [$userId], false);
        }

        return $warnings;
    }

    private function classAllowed(Usergroup $class, AccessUrl $url, ?int $userId): bool
    {
        if (Usergroup::NORMAL_CLASS !== $class->getGroupType() || 0 !== (int) $this->cidReqHelper->getSessionId()) {
            return false;
        }
        $allowed = false;
        foreach ($class->getUrls() as $relation) {
            if ($relation->getUrl()?->getId() === $url->getId()) {
                $allowed = true;
            }
        }
        if (!$allowed) {
            return false;
        }
        $courses = [];
        $sessions = [];
        foreach ($class->getCourses() as $relation) {
            $courses[] = (int) $relation->getCourse()->getId();
        }
        foreach ($class->getSessions() as $relation) {
            $sessions[] = (int) $relation->getSession()->getId();
        }
        foreach ($this->em->getRepository(CGroupRelUsergroup::class)->findBy(['usergroup' => $class->getId()]) as $relation) {
            foreach ($relation->getGroup()->getMembers() as $groupMember) {
                $member = $groupMember->getUser();
                if (!$member instanceof User || !$this->urls->isUrlActiveForUser($url, $member)) {
                    return false;
                }
            }
            if (null !== $relation->getCourse()) {
                $courses[] = (int) $relation->getCourse()->getId();
            }
            if (null !== $relation->getSession()) {
                $sessions[] = (int) $relation->getSession()->getId();
            }
        }
        if (null === $this->enrollment->validateSelection($url, array_values(array_unique($courses)), array_values(array_unique($sessions)))) {
            return false;
        }
        foreach ($courses as $id) {
            if (null !== $userId && $this->courseUserLimitHelper->wouldExceed($id, [$userId])) {
                return false;
            }
        }
        // The legacy class synchronizer may adjust all members of linked course groups.
        foreach ($class->getUsers() as $relation) {
            $member = $relation->getUser();
            if (!$member instanceof User || !$this->urls->isUrlActiveForUser($url, $member)) {
                return false;
            }
        }

        return true;
    }
}
