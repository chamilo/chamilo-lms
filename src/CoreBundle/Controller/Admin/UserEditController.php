<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField as ExtraFieldEntity;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\CourseMembershipHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\UsernameHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\CourseRelUserRepository;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\TagRepository;
use Chamilo\CoreBundle\Security\Authorization\LoginAsAuthorizationChecker;
use Chamilo\CoreBundle\Security\PasswordPolicyValidator;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorCredentials;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorPolicy;
use Chamilo\CoreBundle\Service\User\StudentBossAssigner;
use Chamilo\CoreBundle\Service\User\UserChanges;
use Chamilo\CoreBundle\Service\User\UserRefusedException;
use Chamilo\CoreBundle\Service\User\UserRoleOptions;
use Chamilo\CoreBundle\Service\User\UserWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use ExtraField;
use ExtraFieldValue;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const ENT_HTML5;
use const ENT_QUOTES;
use const FILTER_VALIDATE_EMAIL;
use const UPLOAD_ERR_OK;

/**
 * Data/action endpoints for the "Edit user" admin page, replacing
 * public/main/admin/user_edit.php. See CLAUDE.md's "Playwright" and
 * "Legacy link locations" sections for the migration this belongs to.
 */
#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
final class UserEditController extends AbstractController
{
    // FIELD_TYPE_TAG's values are submitted as an array too (one entry per
    // chip the user committed) -- ExtraFieldValue::saveFieldValues() already
    // accepts either an array or a bare string for it, but only the array
    // form actually creates one tag per entry; a bare string (the old plain-
    // text fallback) got saved as a single tag containing the whole string.
    private const array MULTIPLE_VALUE_TYPES = [
        ExtraFieldEntity::FIELD_TYPE_SELECT_MULTIPLE,
        ExtraFieldEntity::FIELD_TYPE_CHECKBOX,
        ExtraFieldEntity::FIELD_TYPE_TAG,
    ];

    /**
     * Mirrors the legacy page's own addEmailTemplate(['user_edit_content.tpl']) call --
     * unlike user_add.php, the edit page only has this single template slot.
     */
    private const array EMAIL_TEMPLATE_TYPES = [
        'user_edit_content.tpl',
    ];

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly IllustrationRepository $illustrationRepository,
        private readonly AuthenticationConfigHelper $authenticationConfigHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlScopeHelper $accessUrlScope,
        private readonly EntityManagerInterface $entityManager,
        private readonly AssetRepository $assetRepository,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly UsernameHelper $usernameHelper,
        private readonly CourseMembershipHelper $courseMembershipHelper,
        private readonly StudentBossAssigner $studentBossAssigner,
        private readonly UserWriter $userWriter,
        private readonly UserRoleOptions $userRoleOptions,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly TagRepository $tagRepository,
        private readonly LoginAsAuthorizationChecker $loginAsChecker,
        private readonly PasswordPolicyValidator $passwordPolicy,
    ) {}

    #[Route('/admin/user-edit-data', name: 'admin_user_edit_data', methods: ['GET'])]
    public function data(Request $request): JsonResponse
    {
        $userId = (int) $request->query->get('user_id', '0');
        $user = $userId > 0 ? $this->userRepository->find($userId) : null;
        if (!$user instanceof User) {
            return $this->json(['error' => $this->translator->trans('User not found')], Response::HTTP_NOT_FOUND);
        }

        if (null !== ($denied = $this->denyIfCannotEditTargetUser($user))) {
            return $denied;
        }

        $currentUser = $this->getCurrentUser();
        $isSelf = (int) $currentUser->getId() === $userId;
        $hideFields = $isSelf || User::SOFT_DELETED === $user->getActive();
        $hideNeverExpireOption = 'true' === $this->settingsManager->getSetting('registration.user_hide_never_expire_option', true)
            && !$this->isGranted('ROLE_ADMIN');
        $adminsCanSetUsersPass = 'true' === $this->settingsManager->getSetting('security.admins_can_set_users_pass', true);
        $loginIsEmail = 'true' === $this->settingsManager->getSetting('login_is_email', true);

        $expirationDate = $user->getExpirationDate();
        $defaultExpiration = null;
        if (!$hideFields && $hideNeverExpireOption && null === $expirationDate) {
            $days = (int) $this->settingsManager->getSetting('account_valid_duration', true);
            $defaultExpiration = DateTimeHelper::localTimeYmdHis('+'.$days.' day');
        }

        $creatorInfo = null;
        $creator = $user->getCreatorId() ? $this->userRepository->find($user->getCreatorId()) : null;
        if ($creator instanceof User) {
            $creatorInfo = [
                'id' => $creator->getId(),
                'username' => $creator->getUsername(),
            ];
        }

        $studentBossIds = $this->userRepository->getStudentBossIds($userId);

        return $this->json([
            'westernNameOrder' => $this->nameConventionHelper->isFirstNameFirst(),
            'loginIsEmail' => $loginIsEmail,
            'emailRequired' => $this->isEmailRequired(),
            'firstnameRequired' => 'false' !== $this->settingsManager->getSetting('registration.firstname_required', true),
            'hideNeverExpireOption' => $hideNeverExpireOption,
            'adminsCanSetUsersPass' => $adminsCanSetUsersPass,
            'hideFields' => $hideFields,
            'authSources' => $this->buildAuthSources(),
            'roleOptions' => $this->buildRoleOptions(),
            'extraFields' => $this->buildExtraFieldDefinitions(),
            'extraValues' => $this->buildExtraFieldValues($userId),
            'frozenExtraFieldVariables' => $this->buildFrozenExtraFieldVariables(),
            'studentBossOptions' => $this->buildStudentBossOptions(),
            'emailTemplateTypes' => $this->buildEmailTemplateTypes(),
            'loginAsToken' => $this->csrfTokenManager->getToken('login_as')->getValue(),
            'canLoginAs' => $this->canLoginAs($currentUser, $user),
            'canManageCredentials' => $this->canManageCredentials($currentUser, $user),
            'twoFactorResetUrl' => $this->canResetTwoFactor($currentUser, $user) ? $this->generateUrl('admin_user_two_factor_reset', ['id' => $userId]) : null,
            'user' => [
                'id' => $user->getId(),
                'firstname' => $user->getFirstname(),
                'lastname' => $user->getLastname(),
                'officialCode' => $user->getOfficialCode(),
                'email' => $user->getEmail(),
                'username' => $user->getUsername(),
                'phone' => $user->getPhone(),
                'locale' => $user->getLocale(),
                'authSources' => $user->getAuthSourcesAuthentications($this->accessUrlHelper->getCurrent()),
                'roles' => $this->buildSelectedRoleOptionKeys($user),
                'active' => $user->getActive(),
                'expirationDate' => $expirationDate?->format('c') ?? ($defaultExpiration ?? null),
                'hasExpirationDate' => $hideNeverExpireOption || null !== $expirationDate,
                'studentBoss' => $studentBossIds,
                'hasPicture' => $this->illustrationRepository->hasIllustration($user),
                'pictureUrl' => $this->illustrationRepository->hasIllustration($user)
                    ? $this->illustrationRepository->getIllustrationUrl($user, 'user_picture_profile')
                    : null,
                'createdAt' => $user->getCreatedAt()?->format('c'),
                'creator' => $creatorInfo,
            ],
        ]);
    }

    #[Route('/admin/user-edit-action', name: 'admin_user_edit_action', methods: ['POST'])]
    public function update(Request $request): JsonResponse
    {
        $payload = $request->request;
        $userId = (int) $payload->get('user_id', 0);
        $user = $userId > 0 ? $this->userRepository->find($userId) : null;
        if (!$user instanceof User) {
            return $this->json(['error' => $this->translator->trans('User not found')], Response::HTTP_NOT_FOUND);
        }

        if (null !== ($denied = $this->denyIfCannotEditTargetUser($user))) {
            return $denied;
        }

        $currentUser = $this->getCurrentUser();
        $isSelf = (int) $currentUser->getId() === $userId;
        $hideFields = $isSelf || User::SOFT_DELETED === $user->getActive();
        $hideNeverExpireOption = 'true' === $this->settingsManager->getSetting('registration.user_hide_never_expire_option', true)
            && !$this->isGranted('ROLE_ADMIN');
        $adminsCanSetUsersPass = 'true' === $this->settingsManager->getSetting('security.admins_can_set_users_pass', true);
        $loginIsEmail = 'true' === $this->settingsManager->getSetting('login_is_email', true);

        $firstname = self::sanitizePlainText((string) $payload->get('firstname', ''));
        $lastname = self::sanitizePlainText((string) $payload->get('lastname', ''));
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

        $username = $loginIsEmail ? $email : trim((string) $payload->get('username', $user->getUsername()));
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
        if ($username !== $user->getUsername() && !$this->userRepository->isUsernameAvailable($username)) {
            return $this->json(['error' => $this->translator->trans('This login is already in use')], Response::HTTP_CONFLICT);
        }

        $roles = array_values(array_unique(array_map(
            UserRoleOptions::normalizeRole(...),
            array_filter((array) $payload->all('roles'), static fn (mixed $role): bool => \is_scalar($role) && '' !== (string) $role)
        )));
        if ([] === $roles || !$this->userRoleOptions->areAllowed($roles)) {
            return $this->json(['error' => $this->translator->trans('Error')], Response::HTTP_FORBIDDEN);
        }
        $newStatus = UserRoleOptions::getStatusFromRoles($roles);

        if (HRM === $newStatus && $this->courseMembershipHelper->isSubscribedToAnyCourse($userId)) {
            return $this->json([
                'error' => $this->translator->trans('The status of this user cannot be changed to human resources manager.'),
            ], Response::HTTP_CONFLICT);
        }

        $oldStatus = (int) $user->getStatus();
        if ($oldStatus !== $newStatus && STUDENT === $newStatus) {
            $conflicts = $this->collectRoleDowngradeConflicts($user);
            if ([] !== $conflicts) {
                return $this->json([
                    'error' => $this->translator->trans('Role change denied due to incompatible current assignments:'),
                    'conflicts' => $conflicts,
                ], Response::HTTP_CONFLICT);
            }
        }

        $allowedAuthSources = array_map('strval', array_keys($this->authSourceMap()));
        $submittedAuthSources = array_values(array_intersect(
            array_map('strval', (array) $payload->all('authSource')),
            $allowedAuthSources
        ));
        if ([] === $submittedAuthSources) {
            return $this->json(['error' => $this->translator->trans('Required field')], Response::HTTP_BAD_REQUEST);
        }
        // Those that are not enabled now are not in the form: the user keeps them.
        $hiddenAuthSources = array_diff(
            $user->getAuthSourcesAuthentications($this->accessUrlHelper->getCurrent()),
            $allowedAuthSources
        );
        $hasPlatformAuth = \in_array(UserAuthSource::PLATFORM, $submittedAuthSources, true);

        // 0 = don't reset, 1 = auto-generate, 2 = set manually (only when allowed).
        $resetPassword = (int) $payload->get('resetPassword', 0);
        $password = (string) $payload->get('password', '');
        if (!$hasPlatformAuth || (2 === $resetPassword && !$adminsCanSetUsersPass)) {
            $resetPassword = 0;
            $password = '';
        }
        if (2 === $resetPassword) {
            if ('' === $password || '0' === $password) {
                return $this->json(['error' => $this->translator->trans('The password is too short')], Response::HTTP_BAD_REQUEST);
            }
            if ('true' === $this->settingsManager->getSetting('security.check_password', true) && !$this->passwordPolicy->isValid($password)) {
                return $this->json([
                    'error' => $this->translator->trans('this password  is too simple. Use a pass like this').': '.$this->passwordPolicy->generate(),
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        $currentRoles = array_map(UserRoleOptions::normalizeRole(...), $this->buildSelectedRoleOptionKeys($user));
        $currentAuthSources = array_intersect(
            $user->getAuthSourcesAuthentications($this->accessUrlHelper->getCurrent()),
            $allowedAuthSources
        );
        $changesCredentials = 0 !== $resetPassword
            || [] !== array_diff($submittedAuthSources, $currentAuthSources)
            || [] !== array_diff($currentAuthSources, $submittedAuthSources)
            || $email !== trim((string) $user->getEmail())
            || [] !== array_diff($roles, $currentRoles)
            || [] !== array_diff($currentRoles, $roles);
        if ($changesCredentials && !$this->canManageCredentials($currentUser, $user)) {
            return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        // Mirrors the legacy page's unconditional server-side override: when
        // hideNeverExpireOption is on, the "Never expires" radio isn't even
        // rendered, so a client claiming hasExpirationDate=0 must be ignored.
        $hasExpirationDate = !$hideFields && ($hideNeverExpireOption || '1' === (string) $payload->get('hasExpirationDate', '0'));
        $expirationDate = null;
        if ($hasExpirationDate) {
            $expirationDate = (string) $payload->get('expirationDate', '');
            if ('' === $expirationDate) {
                $days = (int) $this->settingsManager->getSetting('account_valid_duration', true);
                $expirationDate = DateTimeHelper::localTimeYmdHis('+'.$days.' day');
            }
        }

        $officialCode = self::sanitizePlainText((string) $payload->get('officialCode', ''));
        $phone = self::sanitizePlainText((string) $payload->get('phone', ''));
        $locale = (string) $payload->get('locale', $user->getLocale());
        $active = $hideFields
            ? $user->getActive()
            : (User::ACTIVE === (int) $payload->get('active', User::ACTIVE) ? User::ACTIVE : User::INACTIVE);
        $sendMail = (int) $payload->get('sendMail', 0);
        $emailTemplate = (array) $payload->all('emailTemplateOption');

        $extraFieldErrors = $this->validateExtraFieldValues($request);
        if ([] !== $extraFieldErrors) {
            return $this->json([
                'error' => $this->translator->trans('One or more fields contain invalid values.'),
                'fieldErrors' => $extraFieldErrors,
            ], Response::HTTP_BAD_REQUEST);
        }

        $groupedValueTypes = [
            ExtraFieldEntity::FIELD_TYPE_DOUBLE_SELECT,
            ExtraFieldEntity::FIELD_TYPE_SELECT_WITH_TEXT_FIELD,
            ExtraFieldEntity::FIELD_TYPE_TRIPLE_SELECT,
        ];
        $geolocationValueTypes = [
            ExtraFieldEntity::FIELD_TYPE_GEOLOCALIZATION,
            ExtraFieldEntity::FIELD_TYPE_GEOLOCALIZATION_COORDINATES,
        ];
        $fileValueTypes = [
            ExtraFieldEntity::FIELD_TYPE_FILE_IMAGE,
            ExtraFieldEntity::FIELD_TYPE_FILE,
        ];

        $extra = [];
        $extraDeferred = [];
        $removedExtraFiles = [];
        foreach ($this->buildExtraFieldDefinitions() as $field) {
            $key = 'extra_'.$field['variable'];
            $valueType = $field['valueType'];

            if (ExtraFieldEntity::FIELD_TYPE_DIVIDER === $valueType) {
                continue;
            }

            // A checkbox without options is a single on/off switch: the form posts "1" or "0", and
            // ExtraFieldValue::saveFieldValues() stores 1 only for the legacy [extra_<var> => 1] shape.
            if (ExtraFieldEntity::FIELD_TYPE_CHECKBOX === $valueType && \is_scalar($payload->all()[$key] ?? null)) {
                $extra[$key] = '1' === (string) $payload->get($key) ? [$key => 1] : [];

                continue;
            }

            if (\in_array($valueType, self::MULTIPLE_VALUE_TYPES, true)) {
                $values = $payload->all($key);
                if ([] !== $values) {
                    $extra[$key] = $values;
                }

                continue;
            }

            if (\in_array($valueType, $geolocationValueTypes, true)) {
                if ($payload->has($key)) {
                    $extraDeferred[$key] = $payload->get($key);
                }
                $coordinatesKey = $key.'_coordinates';
                if ($payload->has($coordinatesKey)) {
                    $extraDeferred[$coordinatesKey] = $payload->get($coordinatesKey);
                }

                continue;
            }

            if (\in_array($valueType, $groupedValueTypes, true)) {
                $group = (array) $payload->all($key);
                if ([] !== $group) {
                    $extraDeferred[$key] = $group;
                }

                continue;
            }

            if (\in_array($valueType, $fileValueTypes, true)) {
                if ('1' === (string) $payload->get($key.'_remove', '0')) {
                    $removedExtraFiles[] = $field['variable'];

                    continue;
                }

                $uploadedFile = $request->files->get($key);
                if ($uploadedFile instanceof UploadedFile) {
                    $extraDeferred[$key] = [
                        'name' => $uploadedFile->getClientOriginalName(),
                        'type' => $uploadedFile->getClientMimeType(),
                        'tmp_name' => $uploadedFile->getPathname(),
                        'error' => $uploadedFile->getError(),
                        'size' => $uploadedFile->getSize(),
                    ];
                }

                continue;
            }

            if (ExtraFieldEntity::FIELD_TYPE_MOBILE_PHONE_NUMBER === $valueType && $payload->has($key)) {
                $extra[$key] = self::filterMobilePhoneNumber((string) $payload->get($key));

                continue;
            }

            if (ExtraFieldEntity::FIELD_TYPE_DURATION === $valueType && $payload->has($key)) {
                $extra[$key] = self::durationToSeconds((string) $payload->get($key));

                continue;
            }

            if ($payload->has($key)) {
                $extra[$key] = $payload->get($key);
            }
        }

        if ('1' === (string) $payload->get('deletePicture', '0')) {
            $this->illustrationRepository->deleteIllustration($user);
        }

        $newPassword = match ($resetPassword) {
            1 => $this->passwordPolicy->generate(),
            2 => $password,
            default => null,
        };

        try {
            $this->userWriter->update($user, new UserChanges(
                $firstname,
                $lastname,
                $username,
                $email,
                $newStatus,
                $active,
                $locale,
                $officialCode,
                $phone,
                $user->getAddress(),
                expirationDate: $expirationDate,
                password: $newPassword,
                authSources: [...$submittedAuthSources, ...$hiddenAuthSources],
                isTemporary: true,
                sendMail: (bool) $sendMail,
                mailTemplates: $emailTemplate
            ));
        } catch (UserRefusedException $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        $this->studentBossAssigner->assign($userId, array_map('intval', $payload->all('studentBoss')), true);

        $user->setRoles($roles);
        $this->userRepository->updateUser($user);

        $extra['item_id'] = $userId;
        foreach ($extraDeferred as $deferredKey => $deferredValue) {
            $extra[$deferredKey] = $deferredValue;
        }
        foreach ($removedExtraFiles as $variable) {
            $this->deleteExtraFieldValue($userId, $variable);
        }

        try {
            (new ExtraFieldValue('user'))->saveFieldValues($extra);
        } catch (Throwable $exception) {
            // The user's other fields are already saved at this point (see
            // UserWriter::update() above) -- only the additional profile
            // fields failed. Log the real cause (prod hides it from the
            // response) and say so plainly instead of leaking a bare "Error"
            // with no indication of what actually happened.
            $this->logger->error('Failed to save extra field values while editing a user.', [
                'userId' => $userId,
                'exception' => $exception,
            ]);

            return $this->json([
                'error' => $this->translator->trans('The user was updated, but one of the additional profile fields could not be saved.'),
                'userId' => $userId,
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['success' => true, 'userId' => $userId]);
    }

    #[Route('/admin/user-edit-picture', name: 'admin_user_edit_picture', methods: ['POST'])]
    public function uploadPicture(Request $request): JsonResponse
    {
        $userId = (int) $request->request->get('user_id', 0);
        $user = $userId > 0 ? $this->userRepository->find($userId) : null;
        if (!$user instanceof User) {
            return $this->json(['error' => 'User not found.'], Response::HTTP_NOT_FOUND);
        }

        if (null !== ($denied = $this->denyIfCannotEditTargetUser($user))) {
            return $denied;
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || UPLOAD_ERR_OK !== $file->getError()) {
            return $this->json(['error' => 'A valid image file is required.'], Response::HTTP_BAD_REQUEST);
        }

        $this->illustrationRepository->addIllustration($user, $user, $file, (string) $request->request->get('cropResult', ''));

        return $this->json([
            'success' => true,
            'url' => $this->illustrationRepository->getIllustrationUrl($user, 'user_picture_profile'),
        ]);
    }

    /**
     * Combines the legacy escalation check (api_global_admin_can_edit_admin -- role-hierarchy
     * based: a session admin may not edit an administrator, a subtree-scoped global admin may not
     * edit an unrestricted one) with AccessUrlScopeHelper::canEditUser() (multi-URL tenant
     * scoping: the two users must share at least one access URL). Both are required, per an
     * explicit decision to combine both models rather than pick one -- they close different
     * gaps (role escalation vs. cross-tenant reach) and neither implies the other.
     */
    private function denyIfCannotEditTargetUser(User $target): ?JsonResponse
    {
        $currentUser = $this->getCurrentUser();
        $currentId = (int) $currentUser->getId();
        $targetId = (int) $target->getId();

        if ($currentId === $targetId) {
            return null;
        }

        if (!$this->accessUrlScope->canManageAccount($currentUser, $target, true)) {
            return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->accessUrlScope->canEditUser($currentUser, $target)) {
            return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/admin/user-two-factor/{id}', name: 'admin_user_two_factor_reset', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function resetTwoFactor(int $id, Request $request, TwoFactorCredentials $credentials, TwoFactorPolicy $policy): Response
    {
        $user = $this->userRepository->find($id);
        if (!$user instanceof User) {
            throw $this->createNotFoundException();
        }
        $actor = $this->getCurrentUser();
        if (!$this->canResetTwoFactor($actor, $user) || null !== $this->denyIfCannotEditTargetUser($user)) {
            throw $this->createAccessDeniedException();
        }
        if ($request->isMethod('POST')) {
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('admin_two_factor_'.$id, (string) $request->request->get('_token', '')))) {
                throw $this->createAccessDeniedException();
            }
            $force = $request->request->getBoolean('force');
            if ($force && !$policy->enabled()) {
                throw $this->createAccessDeniedException();
            }
            $credentials->reset($user, $force, (int) $actor->getId());
            $this->addFlash('success', $this->translator->trans('Two-factor authentication has been reset.'));

            return $this->redirectToRoute('admin_user_two_factor_reset', ['id' => $id]);
        }
        $response = $this->render('@ChamiloCore/Account/two_factor_reset.html.twig', ['target' => $user, 'can_force' => $policy->enabled()]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function canResetTwoFactor(User $actor, User $target): bool
    {
        return $this->isGranted('ROLE_ADMIN') && !$this->isGranted('IS_IMPERSONATOR') && $actor->getId() !== $target->getId()
            && (!$target->isAdmin() && !$target->isSuperAdmin() || $actor->isSuperAdmin());
    }

    private function getCurrentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedException();
        }

        return $user;
    }

    private function canLoginAs(User $currentUser, User $targetUser): bool
    {
        return User::ANONYMOUS !== $targetUser->getStatus() && $this->loginAsChecker->canLoginAs($currentUser, $targetUser);
    }

    /**
     * The password, the authentication sources, the e-mail that receives a password reset and the roles that decide
     * who may log in as the user all give access to the account: whoever may not log in as the user may not change
     * them.
     */
    private function canManageCredentials(User $currentUser, User $targetUser): bool
    {
        return (int) $currentUser->getId() === (int) $targetUser->getId()
            || $this->loginAsChecker->canLoginAs($currentUser, $targetUser);
    }

    /**
     * Mirrors the role-conflict validation in the legacy page: downgrading a user to STUDENT
     * is refused when they still hold assignments that only make sense for a higher role.
     */
    private function collectRoleDowngradeConflicts(User $user): array
    {
        $conflicts = [];

        /** @var CourseRelUserRepository $cruRepo */
        $cruRepo = $this->entityManager->getRepository(CourseRelUser::class);
        if ($cruRepo->countTaughtCoursesForUser($user) > 0) {
            $conflicts[] = $this->translator->trans('User is teacher in some courses');
        }
        if ([] !== $user->getSessionsAsGeneralCoach()) {
            $conflicts[] = $this->translator->trans('User is general tutor in some sessions');
        }
        if ([] !== $user->getSessionsAsAdmin()) {
            $conflicts[] = $this->translator->trans('User is session admin in some sessions');
        }

        return $conflicts;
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
     * User::getRoles() includes Symfony's implicit base roles (e.g. ROLE_USER), which are not
     * selectable "roleOptions" entries -- feeding them back into the roles[] payload verbatim
     * would fail UserRoleOptions::areAllowed() on save. Mirrors the legacy page's
     * own $optionKeyByCanon / $userCanonRoles filtering.
     *
     * @return list<string>
     */
    private function buildSelectedRoleOptionKeys(User $user): array
    {
        $optionKeyByCanon = [];
        foreach ($this->userRoleOptions->getOptions() as $optKey => $label) {
            $optionKeyByCanon[UserRoleOptions::normalizeRole((string) $optKey)] = (string) $optKey;
        }

        $selected = [];
        foreach (array_map(UserRoleOptions::normalizeRole(...), $user->getRoles()) as $canon) {
            if (isset($optionKeyByCanon[$canon])) {
                $selected[] = $optionKeyByCanon[$canon];
            }
        }

        return array_values(array_unique($selected));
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
    private function buildExtraFieldDefinitions(): array
    {
        $extraField = new ExtraField('user');
        $fields = $extraField->get_all([], 'option_order');

        $hierarchicalTypes = [
            ExtraFieldEntity::FIELD_TYPE_DOUBLE_SELECT,
            ExtraFieldEntity::FIELD_TYPE_SELECT_WITH_TEXT_FIELD,
            ExtraFieldEntity::FIELD_TYPE_TRIPLE_SELECT,
        ];

        $items = [];
        foreach ($fields as $field) {
            $valueType = (int) $field['value_type'];

            if (ExtraFieldEntity::FIELD_TYPE_TIMEZONE === $valueType) {
                // FIELD_TYPE_TIMEZONE has no rows in extra_field_option at all --
                // the legacy page populates its <select> straight from PHP's own
                // DateTimeZone::listIdentifiers(), not
                // from stored options, so the normal loop below would otherwise
                // always leave it with zero choices.
                $options = [];
                foreach (DateTimeZone::listIdentifiers() as $timezone) {
                    $options[] = ['value' => $timezone, 'label' => $timezone];
                }
            } elseif (\in_array($valueType, $hierarchicalTypes, true)) {
                // Cascading selects: legacy chains options via option_value,
                // where '0' marks a top-level option and any other value is
                // the parent option's own id (see
                // ExtraField::extra_field_double_select_convert_array_to_ordered_array()
                // / tripleSelectConvertArrayToOrderedArray()). The submitted
                // value for each level is the option's id, not option_value,
                // so both are exposed and the frontend builds the tree itself
                // instead of porting the legacy AJAX cascade endpoint.
                $options = [];
                foreach ($field['options'] ?: [] as $option) {
                    $options[] = [
                        'id' => (int) $option['id'],
                        'parentId' => (int) $option['option_value'],
                        'label' => $option['display_text'],
                    ];
                }
            } else {
                $options = [];
                foreach ($field['options'] ?: [] as $option) {
                    $options[] = [
                        'value' => $option['option_value'],
                        'label' => $option['display_text'],
                    ];
                }
            }

            $items[] = [
                'variable' => $field['variable'],
                'valueType' => $valueType,
                'displayText' => $field['display_text'],
                'helperText' => $field['helper_text'] ?? '',
                'defaultValue' => $field['default_value'] ?? '',
                'options' => $options,
            ];
        }

        return $items;
    }

    /**
     * Server-side enforcement of the same rules FormValidator attaches to these
     * extra-field types (public/main/inc/lib/formvalidator/FormValidator.class.php
     * and the Rule/MobilePhoneNumber.php callback) -- the client already blocks
     * these live, but a request bypassing the SPA must not be able to store a
     * value the legacy form itself would have rejected.
     *
     * @return array<string, string> variable => translated error message
     */
    private function validateExtraFieldValues(Request $request): array
    {
        $payload = $request->request;
        $errors = [];
        $allowedImageExtensions = ['jpg', 'jpeg', 'png', 'gif'];
        // These all submit an ARRAY at this key -- grouped selects as
        // extra_<var>[extra_<var>]=..., and SELECT_MULTIPLE/CHECKBOX/TAG as
        // repeated extra_<var>[]=... entries. InputBag::get() throws
        // BadRequestException on a non-scalar value, so none of them may ever
        // reach it (confirmed live: any user with a real checkbox or tag value
        // -- i.e. basically every real user -- 500'd on save until this list
        // covered these three too, not just the grouped selects).
        $nonScalarValueTypes = [
            ExtraFieldEntity::FIELD_TYPE_DOUBLE_SELECT,
            ExtraFieldEntity::FIELD_TYPE_SELECT_WITH_TEXT_FIELD,
            ExtraFieldEntity::FIELD_TYPE_TRIPLE_SELECT,
            ExtraFieldEntity::FIELD_TYPE_SELECT_MULTIPLE,
            ExtraFieldEntity::FIELD_TYPE_CHECKBOX,
            ExtraFieldEntity::FIELD_TYPE_TAG,
        ];

        foreach ($this->buildExtraFieldDefinitions() as $field) {
            $key = 'extra_'.$field['variable'];

            if (\in_array($field['valueType'], $nonScalarValueTypes, true)) {
                continue;
            }

            if (ExtraFieldEntity::FIELD_TYPE_FILE_IMAGE === $field['valueType']) {
                $uploadedFile = $request->files->get($key);
                if ($uploadedFile instanceof UploadedFile) {
                    $extension = strtolower((string) $uploadedFile->getClientOriginalExtension());
                    if (!\in_array($extension, $allowedImageExtensions, true)) {
                        $errors[$field['variable']] = $this->translator->trans('Only PNG, JPG or GIF images allowed').' ('.implode(',', $allowedImageExtensions).')';
                    }
                }

                continue;
            }

            if (!$payload->has($key)) {
                continue;
            }

            $value = trim((string) $payload->get($key));
            if ('' === $value) {
                continue;
            }

            $error = match ($field['valueType']) {
                ExtraFieldEntity::FIELD_TYPE_MOBILE_PHONE_NUMBER => preg_match('/^\d{11}$/', self::filterMobilePhoneNumber($value))
                    ? null
                    : $this->translator->trans('Mobile phone number is incomplete or contains invalid characters'),
                ExtraFieldEntity::FIELD_TYPE_LETTERS_ONLY => preg_match('/^[a-zA-ZñÑ]+$/', $value)
                    ? null
                    : $this->translator->trans('Only letters'),
                ExtraFieldEntity::FIELD_TYPE_ALPHANUMERIC => preg_match('/^[a-zA-Z0-9ñÑ]+$/', $value)
                    ? null
                    : $this->translator->trans('Only letters (a-z) and numbers (0-9)'),
                ExtraFieldEntity::FIELD_TYPE_LETTERS_SPACE => preg_match('/^[a-zA-ZñÑ\s]+$/', $value)
                    ? null
                    : $this->translator->trans('Only letters and spaces'),
                ExtraFieldEntity::FIELD_TYPE_ALPHANUMERIC_SPACE => preg_match('/^[a-zA-Z0-9ñÑ\s]+$/', $value)
                    ? null
                    : $this->translator->trans('Only letters, numbers and spaces'),
                ExtraFieldEntity::FIELD_TYPE_DURATION => preg_match('/^\d+:[0-5]?\d:[0-5]?\d$/', $value)
                    ? null
                    : $this->translator->trans('Invalid format'),
                default => null,
            };

            if (null !== $error) {
                $errors[$field['variable']] = $error;
            }
        }

        return $errors;
    }

    /**
     * Mirrors FormValidator's mobile_phone_number_filter(): strips '+', '(', ')'
     * and left-trims leading zeros, before the exactly-11-digits rule is checked.
     */
    private static function sanitizePlainText(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('#<\s*(script|style)\b[^>]*>.*?<\s*/\s*\1\s*>#is', '', $value) ?? $value;
        $value = strip_tags($value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? $value;

        return trim($value);
    }

    private static function filterMobilePhoneNumber(string $value): string
    {
        return ltrim(str_replace(['+', '(', ')'], '', $value), '0');
    }

    /**
     * Mirrors the inline QuickForm filter ExtraField::addElements() attaches to
     * FIELD_TYPE_DURATION: "hh:mm:ss" text converted to a raw integer-seconds
     * string (or '0' when the text doesn't match, same as the legacy filter).
     */
    private static function durationToSeconds(string $value): string
    {
        if (!preg_match('/^(\d+):([0-5]?\d):([0-5]?\d)$/', $value, $matches)) {
            return '0';
        }

        return (string) ((int) $matches[1] * 3600 + (int) $matches[2] * 60 + (int) $matches[3]);
    }

    /**
     * Inverse of durationToSeconds(), mirroring ExtraField::formatDuration()
     * (private in that class, so re-implemented here rather than exposed).
     */
    private static function secondsToDuration(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $remainingSeconds = $seconds % 60;

        return \sprintf('%02d:%02d:%02d', $hours, $minutes, $remainingSeconds);
    }

    /**
     * Removes an existing FILE/FILE_IMAGE extra field value for one user, used
     * when the edit form's "delete" action clears a previously uploaded file.
     * Only the ExtraFieldValues row is removed -- the underlying Asset (and its
     * stored file) is left in place, matching this codebase's general policy
     * against deleting files outright.
     */
    private function deleteExtraFieldValue(int $userId, string $variable): void
    {
        $fieldInfo = (new ExtraField('user'))->get_handler_field_info_by_field_variable($variable);
        if (!$fieldInfo) {
            return;
        }

        $repository = $this->entityManager->getRepository(ExtraFieldValues::class);
        $row = $repository->findOneBy(['itemId' => $userId, 'field' => $fieldInfo['id']]);
        if ($row instanceof ExtraFieldValues) {
            $this->entityManager->remove($row);
            $this->entityManager->flush();
        }
    }

    /**
     * @return array<string, mixed> extra_<variable> => current value (string, or list<string> for multi-value fields)
     */
    private function buildExtraFieldValues(int $userId): array
    {
        // Deliberately NOT ExtraFieldValue::getAllValuesByItem(): it intersects its
        // result with ExtraField::get_all(['filter = ?' => 1]), and every extra_field
        // row on this platform (like most) has filter=0 -- that call always returns
        // an empty array here, silently dropping every existing value regardless of
        // type. getAllValuesByItemAndField() (per-field, no such intersection) is the
        // correct primitive; looping it once per field is one query per field, which
        // is fine for an admin edit page loaded once per visit.
        $extraFieldValue = new ExtraFieldValue('user');
        $fileValueTypes = [ExtraFieldEntity::FIELD_TYPE_FILE_IMAGE, ExtraFieldEntity::FIELD_TYPE_FILE];

        $values = [];
        foreach ((new ExtraField('user'))->get_all([], 'option_order') as $field) {
            $variable = $field['variable'];
            $valueType = (int) $field['value_type'];

            // FIELD_TYPE_TAG never has a row in the generic extra_field_values table --
            // tags live in their own tag/user_rel_tag tables instead, exactly like the
            // legacy page's own get_handler_extra_data() special-cases this same type.
            if (ExtraFieldEntity::FIELD_TYPE_TAG === $valueType) {
                $values[$variable] = array_column($this->tagRepository->getRowsByUser($userId, (int) $field['id']), 'tag');

                continue;
            }

            $rows = $extraFieldValue->getAllValuesByItemAndField($userId, (int) $field['id']);
            if (!$rows) {
                continue;
            }

            // A checkbox without options is a single on/off switch, which the form reads as "1" or "0".
            if (ExtraFieldEntity::FIELD_TYPE_CHECKBOX === $valueType && empty($field['options'])) {
                $values[$variable] = (string) $rows[0]['field_value'];

                continue;
            }

            // TAG already returned above; only SELECT_MULTIPLE/CHECKBOX remain here.
            if (\in_array($valueType, [ExtraFieldEntity::FIELD_TYPE_SELECT_MULTIPLE, ExtraFieldEntity::FIELD_TYPE_CHECKBOX], true)) {
                $values[$variable] = array_column($rows, 'field_value');

                continue;
            }

            $fieldValue = (string) $rows[0]['field_value'];

            // GEOLOCALIZATION(_COORDINATES): saved as "<address>::<lat,lng>"
            // (or just "<address>" if no coordinates were ever set).
            if (\in_array($valueType, [ExtraFieldEntity::FIELD_TYPE_GEOLOCALIZATION, ExtraFieldEntity::FIELD_TYPE_GEOLOCALIZATION_COORDINATES], true)) {
                $values[$variable] = array_pad(explode('::', $fieldValue, 2), 2, '');

                continue;
            }

            // DOUBLE_SELECT / SELECT_WITH_TEXT_FIELD: saved as "<first>::<second>".
            if (\in_array($valueType, [ExtraFieldEntity::FIELD_TYPE_DOUBLE_SELECT, ExtraFieldEntity::FIELD_TYPE_SELECT_WITH_TEXT_FIELD], true)) {
                $values[$variable] = array_pad(explode('::', $fieldValue, 2), 3, '');

                continue;
            }

            // TRIPLE_SELECT: saved as "<level1>;<level2>;<level3>".
            if (ExtraFieldEntity::FIELD_TYPE_TRIPLE_SELECT === $valueType) {
                $values[$variable] = array_pad(explode(';', $fieldValue, 3), 3, '');

                continue;
            }

            // FILE_IMAGE/FILE: field_value is just a "1" marker -- the real,
            // usable value is the asset's resolved URL.
            if (\in_array($valueType, $fileValueTypes, true)) {
                $url = '';
                $assetId = $rows[0]['asset_id'] ?? null;
                $asset = $assetId ? $this->assetRepository->find($assetId) : null;
                if ($asset) {
                    $url = $this->assetRepository->getAssetUrl($asset);
                }
                $values[$variable] = $url;

                continue;
            }

            // DURATION: stored as raw integer seconds, displayed as "hh:mm:ss".
            if (ExtraFieldEntity::FIELD_TYPE_DURATION === $valueType) {
                $values[$variable] = is_numeric($fieldValue) ? self::secondsToDuration((int) $fieldValue) : '';

                continue;
            }

            $values[$variable] = $fieldValue;
        }

        return $values;
    }

    /**
     * Mirrors the legacy page's "freeze user conditions, admin cannot update them" behaviour,
     * driven by the profile.show_conditions_to_user setting (a JSON-ish array with a
     * 'conditions' list of extra-field variables that must be shown read-only once a user
     * has already answered them -- e.g. GDPR-style consent fields).
     *
     * @return list<string>
     */
    private function buildFrozenExtraFieldVariables(): array
    {
        $extraConditions = $this->settingsManager->getDecodedSetting('profile.show_conditions_to_user');
        if (!\is_array($extraConditions) || !isset($extraConditions['conditions'])) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($condition) => \is_array($condition) ? ($condition['variable'] ?? null) : null,
            (array) $extraConditions['conditions']
        )));
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function buildStudentBossOptions(): array
    {
        $bosses = $this->userRepository->findByStatus(
            STUDENT_BOSS,
            $this->accessUrlHelper->isMultiple() ? $this->accessUrlHelper->getCurrentId() : null
        );

        return array_map(
            fn (User $boss): array => [
                'value' => (int) $boss->getId(),
                'label' => $this->nameConventionHelper->getCompleteName($boss, true),
            ],
            $bosses
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildEmailTemplateTypes(): array
    {
        $urlId = $this->accessUrlHelper->getCurrentId();
        $items = [];

        foreach (self::EMAIL_TEMPLATE_TYPES as $type) {
            $rows = $this->entityManager->getConnection()->fetchAllAssociative(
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
