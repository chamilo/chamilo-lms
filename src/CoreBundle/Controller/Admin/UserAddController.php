<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\LanguageHelper;
use Chamilo\CoreBundle\Helpers\LoginOnlyUrlAccessHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\UsernameHelper;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\PasswordPolicyValidator;
use Chamilo\CoreBundle\Service\Enrollment\UserCreationEnrollmentService;
use Chamilo\CoreBundle\Service\User\NewUser;
use Chamilo\CoreBundle\Service\User\UserRefusedException;
use Chamilo\CoreBundle\Service\User\UserRoleOptions;
use Chamilo\CoreBundle\Service\User\UserWriter;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Connection;
use ExtraFieldValue;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const FILTER_VALIDATE_EMAIL;
use const UPLOAD_ERR_OK;

/**
 * Data/action endpoints for the "Add a user" admin page, replacing
 * public/main/admin/user_add.php. See CLAUDE.md's "Playwright" and
 * "Legacy link locations" sections for the migration this belongs to.
 */
#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
final class UserAddController extends AbstractController
{
    /**
     * Mirrors user_add.php's own addEmailTemplate() call — the 4 template
     * "slots" a platform can override with a custom mail_template row.
     */
    private const array EMAIL_TEMPLATE_TYPES = [
        'subject_registration_platform.tpl',
        'content_registration_platform.tpl',
        'new_user_first_email_confirmation.tpl',
        'new_user_second_email_confirmation.tpl',
    ];

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly IllustrationRepository $illustrationRepository,
        private readonly AuthenticationConfigHelper $authenticationConfigHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly UserCreationEnrollmentService $enrollmentService,
        private readonly UserExtraFieldFormService $extraFieldForm,
        private readonly LoginOnlyUrlAccessHelper $loginOnlyUrlAccess,
        private readonly Connection $connection,
        private readonly SettingsManager $settingsManager,
        private readonly UsernameHelper $usernameHelper,
        private readonly UserWriter $userWriter,
        private readonly UserRoleOptions $userRoleOptions,
        private readonly CidReqHelper $cidReqHelper,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly PasswordPolicyValidator $passwordPolicy,
    ) {}

    #[Route('/admin/user-add-data', name: 'admin_user_add_data', methods: ['GET'])]
    public function data(Request $request): JsonResponse
    {
        if (null !== ($denied = $this->denyIfSessionAdminLimited())) {
            return $denied;
        }

        $isSessionAdmin = $this->isGranted('ROLE_SESSION_MANAGER') && !$this->isGranted('ROLE_ADMIN');
        $days = (int) $this->settingsManager->getSetting('account_valid_duration', true);
        $enrollmentUrl = $this->enrollmentUrl($request);
        $enrollmentOptions = null === $enrollmentUrl
            ? ['courses' => [], 'sessions' => []]
            : $this->enrollmentService->getOptions($enrollmentUrl);

        return $this->json([
            'westernNameOrder' => $this->nameConventionHelper->isFirstNameFirst(),
            'loginIsEmail' => 'true' === $this->settingsManager->getSetting('login_is_email', true),
            'emailRequired' => $this->isEmailRequired(),
            'firstnameRequired' => 'false' !== $this->settingsManager->getSetting('registration.firstname_required', true),
            'hideNeverExpireOption' => 'true' === $this->settingsManager->getSetting('registration.user_hide_never_expire_option', true) && !$this->isGranted('ROLE_ADMIN'),
            'adminsCanSetUsersPass' => 'true' === $this->settingsManager->getSetting('security.admins_can_set_users_pass', true),
            'defaultExpirationDate' => DateTimeHelper::localTimeYmdHis('+'.$days.' day'),
            'defaultLocale' => LanguageHelper::getRequestLocale(),
            'redirectToAddAnotherAfterCreate' => $isSessionAdmin && 'true' === $this->settingsManager->getSetting('session.limit_session_admin_list_users', true),
            'authSources' => $this->buildAuthSources(),
            'roleOptions' => $this->buildRoleOptions(),
            'canEnroll' => null !== $enrollmentUrl,
            'courseOptions' => $enrollmentOptions['courses'],
            'sessionOptions' => $enrollmentOptions['sessions'],
            'extraFields' => $this->extraFieldForm->buildDefinitions(),
            'emailTemplateTypes' => $this->buildEmailTemplateTypes(),
        ]);
    }

    #[Route('/admin/user-add-action', name: 'admin_user_add_action', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        if (null !== ($denied = $this->denyIfSessionAdminLimited())) {
            return $denied;
        }

        $payload = $request->request;

        $loginIsEmail = 'true' === $this->settingsManager->getSetting('login_is_email', true);
        $hideNeverExpireOption = 'true' === $this->settingsManager->getSetting('registration.user_hide_never_expire_option', true) && !$this->isGranted('ROLE_ADMIN');
        $adminsCanSetUsersPass = 'true' === $this->settingsManager->getSetting('security.admins_can_set_users_pass', true);

        $firstname = UserExtraFieldFormService::sanitizePlainText((string) $payload->get('firstname', ''));
        $lastname = UserExtraFieldFormService::sanitizePlainText((string) $payload->get('lastname', ''));

        if ('' === $lastname || ('' === $firstname && 'false' !== $this->settingsManager->getSetting('registration.firstname_required', true))) {
            return $this->json(['error' => $this->translator->trans('Required field')], Response::HTTP_BAD_REQUEST);
        }

        $email = trim((string) $payload->get('email', ''));
        if ('' === $email && ($this->isEmailRequired() || $loginIsEmail)) {
            return $this->json(['error' => $this->translator->trans('Required field')], Response::HTTP_BAD_REQUEST);
        }
        if ('' !== $email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json(['error' => $this->translator->trans('The email address is not complete or contains some invalid characters')], Response::HTTP_BAD_REQUEST);
        }

        $username = $loginIsEmail ? $email : trim((string) $payload->get('username', ''));
        if ('' === $username) {
            return $this->json(['error' => $this->translator->trans('Required field')], Response::HTTP_BAD_REQUEST);
        }
        if (!$loginIsEmail) {
            if (\strlen($username) > User::USERNAME_MAX_LENGTH) {
                return $this->json([
                    'error' => \sprintf($this->translator->trans('The login needs to be maximum %s characters long'), (string) User::USERNAME_MAX_LENGTH),
                ], Response::HTTP_BAD_REQUEST);
            }
            if (!$this->usernameHelper->isValid($username)) {
                return $this->json(['error' => $this->translator->trans('Only letters and numbers allowed')], Response::HTTP_BAD_REQUEST);
            }
        }
        if (!$this->userRepository->isUsernameAvailable($username)) {
            return $this->json(['error' => $this->translator->trans('This login is already in use')], Response::HTTP_CONFLICT);
        }

        $roles = array_values(array_unique(array_map(
            UserRoleOptions::normalizeRole(...),
            array_filter((array) $payload->all('roles'), static fn (mixed $role): bool => \is_scalar($role) && '' !== (string) $role)
        )));
        if ([] === $roles || !$this->userRoleOptions->areAllowed($roles)) {
            return $this->json(['error' => $this->translator->trans('Error')], Response::HTTP_FORBIDDEN);
        }
        $status = UserRoleOptions::getStatusFromRoles($roles);

        $allowedAuthSources = array_map('strval', array_keys($this->authSourceMap()));
        $submittedAuthSources = array_values(array_intersect(
            array_map('strval', (array) $payload->all('authSource')),
            $allowedAuthSources
        ));
        if ([] === $submittedAuthSources) {
            return $this->json(['error' => $this->translator->trans('Required field')], Response::HTTP_BAD_REQUEST);
        }
        $hasPlatformAuth = \in_array(UserAuthSource::PLATFORM, $submittedAuthSources, true);

        if (!$hasPlatformAuth) {
            $password = 'PLACEHOLDER';
        } elseif ($adminsCanSetUsersPass && 'manual' === $payload->get('passwordMode')) {
            $password = (string) $payload->get('password', '');
            // Mirrors the legacy page's empty($password) check — for a string,
            // that's true for '' AND the literal '0', not just the empty string.
            if ('' === $password || '0' === $password) {
                return $this->json(['error' => $this->translator->trans('The password is too short')], Response::HTTP_BAD_REQUEST);
            }
            if ('true' === $this->settingsManager->getSetting('security.check_password', true) && !$this->passwordPolicy->isValid($password)) {
                return $this->json([
                    'error' => $this->translator->trans('this password  is too simple. Use a pass like this').': '.$this->passwordPolicy->generate(),
                ], Response::HTTP_BAD_REQUEST);
            }
        } else {
            $password = $this->passwordPolicy->generate();
        }

        // Mirrors the legacy page's unconditional server-side override: when
        // hideNeverExpireOption is on, the "Never expires" radio isn't even
        // rendered, so a client claiming hasExpirationDate=0 must be ignored,
        // not just defaulted around.
        $hasExpirationDate = $hideNeverExpireOption || '1' === (string) $payload->get('hasExpirationDate', '0');

        $expirationDate = null;
        if ($hasExpirationDate) {
            $expirationDate = (string) $payload->get('expirationDate', '');
            if ('' === $expirationDate) {
                $days = (int) $this->settingsManager->getSetting('account_valid_duration', true);
                $expirationDate = DateTimeHelper::localTimeYmdHis('+'.$days.' day');
            }
        }

        $officialCode = UserExtraFieldFormService::sanitizePlainText((string) $payload->get('officialCode', ''));
        $phone = UserExtraFieldFormService::sanitizePlainText((string) $payload->get('phone', ''));
        $locale = (string) $payload->get('locale', LanguageHelper::getRequestLocale());
        // Allowlist, tighter than the legacy page: only a real "active"/"inactive" toggle
        // is a legitimate value at creation time — never SOFT_DELETED or an arbitrary int.
        $active = User::ACTIVE === (int) $payload->get('active', User::ACTIVE) ? User::ACTIVE : User::INACTIVE;
        $sendMail = (int) $payload->get('sendMail', 0);
        $emailTemplate = (array) $payload->all('emailTemplateOption');

        $extraFieldDefinitions = $this->extraFieldForm->buildDefinitions();
        $extraFieldErrors = $this->extraFieldForm->validate($request, $extraFieldDefinitions);
        if ([] !== $extraFieldErrors) {
            return $this->json([
                'error' => $this->translator->trans('One or more fields contain invalid values.'),
                'fieldErrors' => $extraFieldErrors,
            ], Response::HTTP_BAD_REQUEST);
        }

        // Validate every requested target before creating the account or sending mail.
        $submitted = $payload->all();
        $courseIds = $this->enrollmentService->readIds($submitted['courseIds'] ?? []);
        $sessionIds = $this->enrollmentService->readIds($submitted['sessionIds'] ?? []);
        if (null === $courseIds || null === $sessionIds) {
            return $this->json(['error' => $this->translator->trans('Subscription not allowed')], Response::HTTP_BAD_REQUEST);
        }

        $enrollmentUrl = null;
        $enrollmentTargets = [];
        if ([] !== $courseIds || [] !== $sessionIds) {
            $enrollmentUrl = $this->enrollmentUrl($request);
            if (null === $enrollmentUrl || ['ROLE_STUDENT'] !== $roles) {
                return $this->json(['error' => $this->translator->trans('Subscription not allowed')], Response::HTTP_FORBIDDEN);
            }

            // Never allow an unrelated course context to redirect a direct enrollment.
            if ([] !== $courseIds && 0 !== (int) $this->cidReqHelper->getSessionId()) {
                return $this->json(['error' => $this->translator->trans('Subscription not allowed')], Response::HTTP_BAD_REQUEST);
            }

            $enrollmentTargets = $this->enrollmentService->validateSelection($enrollmentUrl, $courseIds, $sessionIds);
            if (null === $enrollmentTargets) {
                return $this->json(['error' => $this->translator->trans('Subscription not allowed')], Response::HTTP_FORBIDDEN);
            }
        }

        ['extra' => $extra, 'files' => $extraFiles] = $this->extraFieldForm->collectValues($request, $extraFieldDefinitions);

        try {
            $user = $this->userWriter->create(new NewUser(
                $firstname,
                $lastname,
                $username,
                $email,
                $password,
                status: $status,
                officialCode: $officialCode,
                phone: $phone,
                locale: $locale,
                authSources: $submittedAuthSources,
                expirationDate: $expirationDate,
                active: $active,
                isTemporary: true,
                extraFields: $extra,
                sendMail: (bool) $sendMail,
                mailTemplates: $emailTemplate
            ));
        } catch (UserRefusedException $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }
        $userId = (int) $user->getId();
        $user->setRoles($roles);
        $this->userRepository->updateUser($user);

        $creationUrl = $this->accessUrlHelper->getCurrent();
        if (null !== $creationUrl) {
            $this->loginOnlyUrlAccess->grantOnCreation($user, $creationUrl);
        }

        $extra['item_id'] = $userId;
        foreach ($extraFiles as $fileKey => $fileArray) {
            $extra[$fileKey] = $fileArray;
        }

        try {
            (new ExtraFieldValue('user'))->saveFieldValues($extra);
        } catch (Throwable $exception) {
            // The user row itself is already created at this point -- only the
            // additional profile fields failed. Log the real cause (prod hides
            // it from the response) and say so plainly instead of leaking a
            // bare "Error" with no indication of what actually happened, which
            // is otherwise indistinguishable from a totally failed request.
            $this->logger->error('Failed to save extra field values for a newly created user.', [
                'userId' => $userId,
                'exception' => $exception,
            ]);

            return $this->json([
                'error' => $this->translator->trans('The user was created, but one of the additional profile fields could not be saved.'),
                'userId' => $userId,
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $result = ['success' => true, 'userId' => $userId];
        if (null !== $enrollmentUrl && [] !== $enrollmentTargets) {
            // UserManager has already persisted the account (and may have sent mail).
            // Report enrollment failures as partial success, never as a failed creation.
            $errors = $this->enrollmentService->enroll((int) $userId, $enrollmentUrl, $enrollmentTargets);
            if ([] !== $errors) {
                $result['enrollmentErrors'] = $errors;
                $result['enrollmentWarning'] = $this->translator->trans('The user was created, but some enrollments could not be completed. Check the course and session subscriptions.');
            }
        }

        return $this->json($result);
    }

    #[Route('/admin/user-add-picture', name: 'admin_user_add_picture', methods: ['POST'])]
    public function uploadPicture(Request $request): JsonResponse
    {
        if (null !== ($denied = $this->denyIfSessionAdminLimited())) {
            return $denied;
        }

        $userId = (int) $request->request->get('user_id', 0);
        $user = $userId > 0 ? $this->userRepository->find($userId) : null;
        if (!$user instanceof User) {
            return $this->json(['error' => 'User not found.'], Response::HTTP_NOT_FOUND);
        }

        // This endpoint may only set a user's FIRST picture, never overwrite an
        // existing one: it is reachable by session admins right after they create
        // a user, and without this guard a session admin could otherwise use it to
        // overwrite an arbitrary existing user's photo just by supplying their id.
        if ($this->illustrationRepository->hasIllustration($user)) {
            return $this->json(['error' => 'This user already has a picture.'], Response::HTTP_CONFLICT);
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || UPLOAD_ERR_OK !== $file->getError()) {
            return $this->json(['error' => 'A valid image file is required.'], Response::HTTP_BAD_REQUEST);
        }

        $this->illustrationRepository->addIllustration($user, $user, $file);

        return $this->json([
            'success' => true,
            // 'user_photo_medium' doesn't exist as a glide_media_filters entry (config/services.yaml)
            // — an unknown filter name silently falls back to unfiltered params, not an error, so this
            // went unnoticed until checked directly. 'user_picture_profile' (94x94, square) is the real,
            // existing filter for this — the only other one, 'user_picture_small' (48x48), is used for
            // list-row thumbnails, too small for a just-uploaded confirmation preview.
            'url' => $this->illustrationRepository->getIllustrationUrl($user, 'user_picture_profile'),
        ]);
    }

    private function enrollmentUrl(Request $request): ?AccessUrl
    {
        $actor = $this->getUser();
        if (!$this->isGranted('ROLE_ADMIN') || !$actor instanceof User) {
            return null;
        }

        return $this->enrollmentService->resolveUrl($actor, $request);
    }

    private function denyIfSessionAdminLimited(): ?JsonResponse
    {
        $isSessionAdmin = $this->isGranted('ROLE_SESSION_MANAGER') && !$this->isGranted('ROLE_ADMIN');
        if ($isSessionAdmin && 'true' === $this->settingsManager->getSetting('limit_session_admin_role', true)) {
            return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    /**
     * @return array<string, string> auth source key => translated label
     */
    private function authSourceMap(): array
    {
        $accessUrl = $this->accessUrlHelper->getCurrent();
        $enabled = $this->authenticationConfigHelper->getAuthSourceAuthentications($accessUrl);

        $map = [UserAuthSource::PLATFORM => $this->translator->trans('Platform')];
        foreach ($enabled as $key) {
            if (UserAuthSource::PLATFORM === $key) {
                continue;
            }
            $map[$key] = UserAuthSource::CAS === $key ? 'CAS' : $key;
        }

        return $map;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function buildAuthSources(): array
    {
        $items = [];
        foreach ($this->authSourceMap() as $value => $label) {
            $items[] = ['value' => $value, 'label' => $label];
        }

        return $items;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function buildRoleOptions(): array
    {
        $items = [];
        foreach ($this->userRoleOptions->getOptions() as $code => $label) {
            $items[] = ['value' => (string) $code, 'label' => $this->translator->trans((string) $label)];
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildEmailTemplateTypes(): array
    {
        $urlId = $this->accessUrlHelper->getCurrentId();
        $items = [];

        foreach (self::EMAIL_TEMPLATE_TYPES as $type) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, title, template, default_template FROM mail_template WHERE type = ? AND url_id = ? ORDER BY id',
                [$type, $urlId]
            );

            if (empty($rows)) {
                continue;
            }

            $options = [];
            $defaultId = null;
            $previewById = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $options[] = ['value' => $id, 'label' => $row['title']];
                $previewById[$id] = $row['template'];
                if (1 === (int) $row['default_template']) {
                    $defaultId = $id;
                }
            }

            $items[] = [
                'type' => $type,
                'options' => $options,
                'defaultId' => $defaultId,
                'previewById' => $previewById,
            ];
        }

        return $items;
    }

    private function isEmailRequired(): bool
    {
        return \in_array('email', (array) $this->settingsManager->getDecodedSetting('registration.required_profile_fields'), true);
    }
}
