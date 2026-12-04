<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Form\ChangePasswordType;
use Chamilo\CoreBundle\Form\ProfileType;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\TemporaryPasswordPolicy;
use Chamilo\CoreBundle\Service\User\ProfileNotificationPreferences;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\Traits\ControllerTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelHigh;
use Endroid\QrCode\Writer\PngWriter;
use OTPHP\TOTP;
use Psr\Clock\ClockInterface;
use Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const OPENSSL_RAW_DATA;

/**
 * @author Julio Montoya <gugli100@gmail.com>
 */
#[Route('/account')]
class AccountController extends BaseController
{
    use ControllerTrait;

    /**
     * Prefix used to identify HKDF-based encryption format for MFA secrets.
     * Legacy secrets have no prefix and remain readable for backward compatibility.
     */
    private const string MFA_SECRET_V2_PREFIX = 'v2:';

    public function __construct(
        private readonly UserHelper $userHelper,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock
    ) {}

    #[IsGranted('ROLE_USER')]
    #[Route('/edit', name: 'chamilo_core_account_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        UserRepository $userRepository,
        IllustrationRepository $illustrationRepo,
        SettingsManager $settingsManager,
        ProfileNotificationPreferences $notificationPreferences,
    ): Response {
        $user = $this->userHelper->getCurrent();

        /** @var User $user */
        $form = $this->createForm(ProfileType::class, $user, [
            'include_password_field' => false,
            'has_illustration' => $illustrationRepo->hasIllustration($user),
        ]);
        $form->setData($user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $deleteIllustration = $form->has('delete_illustration')
                && true === (bool) $form->get('delete_illustration')->getData();

            if ($form->has('illustration')) {
                $illustration = $form['illustration']->getData();
                $crop = $form->has('illustration_crop') ? (string) $form->get('illustration_crop')->getData() : '';

                if ($illustration) {
                    $illustrationRepo->deleteIllustration($user);
                    $illustrationRepo->addIllustration($user, $user, $illustration, $crop);
                } elseif ($deleteIllustration) {
                    $illustrationRepo->deleteIllustration($user);
                }
            }

            $showTermsIfProfileCompleted = 'true' === $settingsManager->getSetting('profile.show_terms_if_profile_completed');
            $user->setProfileCompleted($showTermsIfProfileCompleted);

            $notificationPreferences->applySubmittedValues($form, $user);
            $userRepository->updateUser($user);
            $this->addFlash('success', $this->trans('Updated'));
            $url = $this->generateUrl('chamilo_core_account_home');

            $request->getSession()->set('_locale_user', $user->getLocale());

            return new RedirectResponse($url);
        }

        // Legacy Chamilo CSRF token (sec_token) used by old endpoints (extra fields/tags, etc).
        // This prevents "CSRF error" warnings from legacy flows while the Symfony form still saves correctly.
        $legacyToken = Security::get_token();

        return $this->render('@ChamiloCore/Account/edit.html.twig', [
            'form' => $form->createView(),
            'user' => $user,
            'legacy_token' => $legacyToken,
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/change-password', name: 'chamilo_core_account_change_password', methods: ['GET', 'POST'])]
    public function changePassword(
        Request $request,
        UserRepository $userRepository,
        CsrfTokenManagerInterface $csrfTokenManager,
        SettingsManager $settingsManager,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $entityManager,
    ): Response {
        $user = $this->getUser();

        // Always enforce "self" for this endpoint.
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('You must be logged in to access this page.');
        }

        // Global 2FA toggle: read either "security.2fa_enable" or fallback "2fa_enable"
        $twoFaEnabledGlobally = 'true' === $settingsManager->getSetting('security.2fa_enable', true);

        $isRotation = $request->query->getBoolean('rotate', false);
        $isFirstLogin = $this->isFirstLoginPasswordChange($user, $settingsManager);
        $passwordRenewalRequest = $this->getPasswordRenewalRequest($user, $entityManager);
        $isPasswordRenewalRequested = $passwordRenewalRequest instanceof ExtraFieldValues;
        $isTemporaryPassword = $user->mustChangePassword();
        if (TemporaryPasswordPolicy::expiredAt($user, $this->clock->now())) {
            return $this->redirectToRoute('logout');
        }
        $isForcedPasswordChange = $isRotation || $isFirstLogin || $isPasswordRenewalRequested || $isTemporaryPassword;

        $session = $request->getSession();

        $form = $this->createForm(ChangePasswordType::class, [
            'enable2FA' => $user->getMfaEnabled(),
        ], [
            'user' => $user,
            'portal_name' => $settingsManager->getSetting('platform.institution'),
            'password_hasher' => $passwordHasher,
            'enable_2fa_field' => $twoFaEnabledGlobally && !$isForcedPasswordChange,
            'global_2fa_enabled' => $twoFaEnabledGlobally,
            // The code typed to enable 2FA must match the secret shown in the QR code.
            'pending_mfa_secret' => $session->get('temporary_mfa_secret'),
        ]);
        $form->handleRequest($request);

        $qrCodeBase64 = null;
        $showQRCode = false;

        if (
            $twoFaEnabledGlobally
            && $form->isSubmitted()
            && $form->has('enable2FA')
            && $form->get('enable2FA')->getData()
            && !$user->getMfaEnabled()
        ) {
            if (!$session->has('temporary_mfa_secret')) {
                $totp = TOTP::create(clock: $this->clock);
                $session->set('temporary_mfa_secret', $totp->getSecret());
            }

            $secret = (string) $session->get('temporary_mfa_secret');
            $totp = TOTP::create($secret, clock: $this->clock);
            $portalName = $settingsManager->getSetting('platform.institution');
            $totp->setLabel($portalName.' - '.$user->getEmail());

            $qrCodeResult = Builder::create()
                ->writer(new PngWriter())
                ->data($totp->getProvisioningUri())
                ->encoding(new Encoding('UTF-8'))
                ->errorCorrectionLevel(new ErrorCorrectionLevelHigh())
                ->size(300)
                ->margin(10)
                ->build()
            ;

            $qrCodeBase64 = base64_encode($qrCodeResult->getString());
            $showQRCode = true;
        }

        if ($form->isSubmitted()) {
            if ($form->isValid()) {
                $submittedToken = (string) $request->request->get('_token', '');
                if (!$csrfTokenManager->isTokenValid(new CsrfToken('change_password', $submittedToken))) {
                    $form->addError(new FormError($this->translator->trans('CSRF token is invalid. Please try again.')));
                } else {
                    $currentPassword = (string) $form->get('currentPassword')->getData();
                    $newPassword = (string) $form->get('newPassword')->getData();
                    $confirmPassword = (string) $form->get('confirmPassword')->getData();

                    $enable2FA = $twoFaEnabledGlobally && !$isForcedPasswordChange && $form->has('enable2FA')
                        ? (bool) $form->get('enable2FA')->getData()
                        : false;

                    // The current password authorizes a change; it does not request a new password.
                    $passwordChangeRequested = $isForcedPasswordChange || '' !== $newPassword || '' !== $confirmPassword;
                    $twoFaToggleRequested = $twoFaEnabledGlobally && !$isForcedPasswordChange
                        && $enable2FA !== $user->getMfaEnabled();

                    // Validate both operations before changing or persisting either one.
                    if (($passwordChangeRequested || $twoFaToggleRequested) && !$userRepository->isPasswordValid($user, $currentPassword)) {
                        $form->get('currentPassword')->addError(new FormError(
                            $this->translator->trans('The current password is incorrect')
                        ));
                    } elseif ('' === $newPassword && ($passwordChangeRequested || (!$twoFaToggleRequested && '' !== $currentPassword))) {
                        $form->get('newPassword')->addError(new FormError(
                            $this->translator->trans('Enter your new password here.')
                        ));
                    } elseif ($passwordChangeRequested && $newPassword !== $confirmPassword) {
                        $form->get('confirmPassword')->addError(new FormError(
                            $this->translator->trans('Passwords do not match')
                        ));
                    }

                    if ($isTemporaryPassword && $passwordChangeRequested && '' !== $newPassword
                        && $passwordHasher->isPasswordValid($user, $newPassword)) {
                        $form->get('newPassword')->addError(new FormError(
                            $this->translator->trans('Choose a password different from your temporary password.')
                        ));
                    }

                    $encryptedSecret = null;
                    if ($form->isValid() && $twoFaToggleRequested && $enable2FA) {
                        $secret = (string) $session->get('temporary_mfa_secret', '');
                        $encryptedSecret = '' === $secret ? '' : $this->encryptTOTPSecret($secret, (string) ($_ENV['APP_SECRET'] ?? ''));
                        if ('' === $encryptedSecret) {
                            $form->get('confirm2FACode')->addError(new FormError(
                                $this->translator->trans('Invalid 2FA configuration.')
                            ));
                        }
                    }

                    if ($form->isValid() && ($passwordChangeRequested || $twoFaToggleRequested)) {
                        if ($twoFaToggleRequested) {
                            $user->setMfaEnabled($enable2FA);
                            $user->setMfaSecret($enable2FA ? $encryptedSecret : null);
                            $user->setMfaService($enable2FA ? 'TOTP' : null);
                            $user->setMfaBackupCodes(null);
                            $user->setMfaLastUsed(null);
                        }

                        if ($passwordChangeRequested) {
                            $user->setPlainPassword($newPassword);
                            $user->setPasswordUpdatedAt(new DateTimeImmutable());
                            $user->clearTemporaryPassword();

                            if ($isFirstLogin || $isPasswordRenewalRequested || $isTemporaryPassword) {
                                $user->setPasswordRequestedAt(null);
                            }

                            if ($passwordRenewalRequest instanceof ExtraFieldValues) {
                                $entityManager->remove($passwordRenewalRequest);
                            }
                        }

                        $userRepository->updateUser($user);

                        if ($twoFaToggleRequested) {
                            $session->remove('temporary_mfa_secret');
                            $this->addFlash('success', $this->translator->trans(
                                $enable2FA ? '2FA activated successfully.' : '2FA disabled successfully.'
                            ));
                        }
                        if ($passwordChangeRequested) {
                            $this->addFlash('success', $this->translator->trans('Password updated successfully'));
                        }

                        return $this->redirectToRoute('chamilo_core_account_home');
                    }
                }
            }
        }

        return $this->render('@ChamiloCore/Account/change_password.html.twig', [
            'form' => $form->createView(),
            'qrCode' => $qrCodeBase64,
            'user' => $user,
            'showQRCode' => $showQRCode,
            'is_first_login' => $isFirstLogin,
            'is_temporary_password' => $isTemporaryPassword,
            'is_forced_password_change' => $isForcedPasswordChange,
            'password_check_enabled' => 'true' === $settingsManager->getSetting('security.check_password', true),
            'password_castle_enabled' => 'true' === $settingsManager->getSetting('security.allow_strength_pass_checker', true),
            'password_requirements' => Security::getPasswordRequirements()['min'],
        ]);
    }

    private function isFirstLoginPasswordChange(User $user, SettingsManager $settingsManager): bool
    {
        return 'true' === $settingsManager->getSetting('security.force_renew_password_at_first_login', true)
            && null !== $user->getPasswordRequestedAt()
            && null === $user->getConfirmationToken();
    }

    private function getPasswordRenewalRequest(
        User $user,
        EntityManagerInterface $entityManager,
    ): ?ExtraFieldValues {
        $userId = $user->getId();
        if (null === $userId) {
            return null;
        }

        $value = $entityManager
            ->getRepository(ExtraFieldValues::class)
            ->getValueByVariableAndItem(
                'ask_new_password',
                $userId,
                ExtraField::USER_FIELD_TYPE,
            )
        ;

        if (!$value instanceof ExtraFieldValues || 1 !== (int) $value->getFieldValue()) {
            return null;
        }

        return $value;
    }

    /**
     * Derive a dedicated 32-byte encryption key for MFA secrets via HKDF.
     * This avoids using APP_SECRET directly as an OpenSSL key.
     */
    private function deriveMfaKey(string $baseKey): string
    {
        $baseKey = (string) $baseKey;
        if ('' === $baseKey) {
            return '';
        }

        // 32 bytes for AES-256 key length.
        return hash_hkdf('sha256', $baseKey, 32, 'chamilo:mfa:totp-secret:v1');
    }

    /**
     * Encrypts the TOTP secret using AES-256-CBC encryption.
     *
     * New format:
     * - v2:<base64(iv + ciphertext_raw)>
     *
     * Legacy format remains readable for backward compatibility:
     * - base64(iv.'::'.ciphertext_base64)
     */
    private function encryptTOTPSecret(string $secret, string $encryptionKey): string
    {
        $cipherMethod = 'aes-256-cbc';

        // Use HKDF-derived key (dedicated key separation).
        $derivedKey = $this->deriveMfaKey($encryptionKey);
        if ('' === $derivedKey) {
            return '';
        }

        $ivLen = openssl_cipher_iv_length($cipherMethod);
        $iv = openssl_random_pseudo_bytes($ivLen);

        // Store raw ciphertext so we control encoding and versioning.
        $ciphertextRaw = openssl_encrypt($secret, $cipherMethod, $derivedKey, OPENSSL_RAW_DATA, $iv);
        if (false === $ciphertextRaw) {
            return '';
        }

        return self::MFA_SECRET_V2_PREFIX.base64_encode($iv.$ciphertextRaw);
    }

    /**
     * Decrypts the TOTP secret using AES-256-CBC decryption.
     *
     * Supports:
     * - v2 format (HKDF-derived key)
     * - legacy format (APP_SECRET used directly), for existing users
     */
    private function decryptTOTPSecret(string $encryptedSecret, string $encryptionKey): string
    {
        $cipherMethod = 'aes-256-cbc';
        $encryptedSecret = (string) $encryptedSecret;

        if ('' === $encryptedSecret) {
            return '';
        }

        // v2 format (preferred): v2:<base64(iv + ciphertext_raw)>
        if (str_starts_with($encryptedSecret, self::MFA_SECRET_V2_PREFIX)) {
            $payload = base64_decode(substr($encryptedSecret, \strlen(self::MFA_SECRET_V2_PREFIX)), true);
            if (false === $payload) {
                return '';
            }

            $ivLen = openssl_cipher_iv_length($cipherMethod);
            if (\strlen($payload) <= $ivLen) {
                return '';
            }

            $iv = substr($payload, 0, $ivLen);
            $ciphertextRaw = substr($payload, $ivLen);

            $derivedKey = $this->deriveMfaKey($encryptionKey);
            if ('' === $derivedKey) {
                return '';
            }

            $pt = openssl_decrypt($ciphertextRaw, $cipherMethod, $derivedKey, OPENSSL_RAW_DATA, $iv);

            return false === $pt ? '' : (string) $pt;
        }

        // Legacy format: base64(iv.'::'.ciphertext_base64)
        $decoded = base64_decode($encryptedSecret, true);
        if (false === $decoded) {
            return '';
        }

        // Keep legacy parsing unchanged.
        [$iv, $encryptedData] = explode('::', $decoded, 2) + ['', ''];
        if ('' === (string) $iv || '' === (string) $encryptedData) {
            return '';
        }

        $pt = openssl_decrypt((string) $encryptedData, $cipherMethod, $encryptionKey, 0, (string) $iv);

        return false === $pt ? '' : (string) $pt;
    }

    /**
     * Validate the password against the same requirements as the client-side validation.
     */
    private function validatePassword(string $password): array
    {
        $errors = [];
        $minRequirements = Security::getPasswordRequirements()['min'];

        if (\strlen($password) < $minRequirements['length']) {
            $errors[] = $this->translator->trans('Password must be at least %length% characters long.', ['%length%' => $minRequirements['length']]);
        }
        if ($minRequirements['lowercase'] > 0 && !preg_match('/[a-z]/', $password)) {
            $errors[] = $this->translator->trans('Password must contain at least %count% lowercase characters.', ['%count%' => $minRequirements['lowercase']]);
        }
        if ($minRequirements['uppercase'] > 0 && !preg_match('/[A-Z]/', $password)) {
            $errors[] = $this->translator->trans('Password must contain at least %count% uppercase characters.', ['%count%' => $minRequirements['uppercase']]);
        }
        if ($minRequirements['numeric'] > 0 && !preg_match('/[0-9]/', $password)) {
            $errors[] = $this->translator->trans('Password must contain at least %count% numerical (0-9) characters.', ['%count%' => $minRequirements['numeric']]);
        }
        if ($minRequirements['specials'] > 0 && !preg_match('/[\W]/', $password)) {
            $errors[] = $this->translator->trans('Password must contain at least %count% special characters.', ['%count%' => $minRequirements['specials']]);
        }

        return $errors;
    }
}
