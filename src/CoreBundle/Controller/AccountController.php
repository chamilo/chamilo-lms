<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\UserUpdatedEvent;
use Chamilo\CoreBundle\Form\ChangePasswordType;
use Chamilo\CoreBundle\Form\ProfileType;
use Chamilo\CoreBundle\Helpers\User\ProfileExtraFields;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\TemporaryPasswordPolicy;
use Chamilo\CoreBundle\Security\TwoFactor\TotpSecretCipher;
use Chamilo\CoreBundle\Security\TwoFactor\TotpVerifier;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorAudit;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorCredentials;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorPolicy;
use Chamilo\CoreBundle\Service\User\ProfileNotificationPreferences;
use Chamilo\CoreBundle\Service\User\UserDeleter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\Traits\ControllerTrait;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelHigh;
use Endroid\QrCode\Writer\PngWriter;
use OTPHP\TOTP;
use Psr\Clock\ClockInterface;
use Security;
use Symfony\Bundle\SecurityBundle\Security as SecurityHelper;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @author Julio Montoya <gugli100@gmail.com>
 */
#[Route('/account')]
class AccountController extends BaseController
{
    use ControllerTrait;

    public function __construct(
        private readonly UserHelper $userHelper,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly TotpSecretCipher $totpSecretCipher,
    ) {}

    #[IsGranted('ROLE_USER')]
    #[Route('/edit', name: 'chamilo_core_account_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        UserRepository $userRepository,
        IllustrationRepository $illustrationRepo,
        SettingsManager $settingsManager,
        ProfileNotificationPreferences $notificationPreferences,
        ProfileExtraFields $profileExtraFields,
        EntityManagerInterface $entityManager,
        EventDispatcherInterface $eventDispatcher,
        RateLimiterFactory $userPasswordChangeLimiter,
    ): Response {
        $user = $this->userHelper->getCurrent();

        /** @var User $user */
        $storedEmail = $user->getEmail();
        $form = $this->createForm(ProfileType::class, $user, [
            'include_password_field' => false,
            'has_illustration' => $illustrationRepo->hasIllustration($user),
        ]);
        $form->setData($user);
        $form->handleRequest($request);

        $emailChanged = $form->isSubmitted() && $user->getEmail() !== $storedEmail;
        if ($emailChanged && $form->has('current_password')) {
            $this->checkCurrentPassword($form->get('current_password'), $user, $userRepository, $userPasswordChangeLimiter);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $eventDispatcher->dispatch(new UserUpdatedEvent([], AbstractEvent::TYPE_PRE), Events::USER_UPDATED);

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

            if ($emailChanged && 'true' === $settingsManager->getSetting('profile.login_is_email', true)) {
                $user->setUsername($user->getEmail());
            }

            $notificationPreferences->applySubmittedValues($form, $user);
            $profileExtraFields->applySubmittedValues($form, $user);
            $userRepository->updateUser($user);

            $eventDispatcher->dispatch(new UserUpdatedEvent(['user' => $user], AbstractEvent::TYPE_POST), Events::USER_UPDATED);

            $this->addFlash('success', $this->trans('Updated'));
            $url = $this->generateUrl('chamilo_core_account_home');

            $request->getSession()->set('_locale_user', $user->getLocale());

            return new RedirectResponse($url);
        }

        if ($form->isSubmitted()) {
            // The form already changed the user of the session: a later flush would save the refused values, and a
            // refused username would close the session.
            $entityManager->refresh($user);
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

    /**
     * The user deletes their own account, when registration.platform_unsubscribe_allowed is on.
     */
    #[IsGranted('ROLE_USER')]
    #[Route('/unsubscribe', name: 'chamilo_core_account_unsubscribe', methods: ['GET', 'POST'])]
    public function unsubscribe(
        Request $request,
        SettingsManager $settingsManager,
        UserDeleter $userDeleter,
        SecurityHelper $security,
    ): Response {
        if ('true' !== $settingsManager->getSetting('registration.platform_unsubscribe_allowed', true)) {
            throw $this->createAccessDeniedException();
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('account_unsubscribe', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            /** @var User $user */
            $user = $this->userHelper->getCurrent();
            // The logout closes the session, and with it the language of the user.
            $message = \sprintf(
                $this->trans('Your account %s has been completely removed from this portal. Thank you for staying with us for a while. We hope to see you again later.'),
                $user->getUsername()
            );

            if ($userDeleter->delete((int) $user->getId())) {
                $security->logout(false);
                $this->addFlash('success', $message);

                return $this->redirectToRoute('login');
            }

            $this->addFlash('warning', $this->trans('This user cannot be deleted because he is still teacher in a course. You can either remove his teacher status from these courses and then delete his account, or disable his account instead of deleting it.'));

            return $this->redirectToRoute('chamilo_core_account_unsubscribe');
        }

        return $this->render('@ChamiloCore/Account/unsubscribe.html.twig');
    }

    /**
     * Shares the attempts with the password change, so that this form cannot be used to guess the password.
     */
    private function checkCurrentPassword(
        FormInterface $field,
        User $user,
        UserRepository $userRepository,
        RateLimiterFactory $limiterFactory,
    ): void {
        $password = (string) $field->getData();
        if ('' === $password) {
            $field->addError(new FormError($this->translator->trans('Required field')));

            return;
        }

        $limiter = $limiterFactory->create('user-'.(string) $user->getId());
        if (!$limiter->consume(1)->isAccepted()) {
            $field->addError(new FormError($this->translator->trans('Too many authentication attempts. Try again later.')));

            return;
        }

        if (!$userRepository->isPasswordValid($user, $password)) {
            $field->addError(new FormError($this->translator->trans('The current password is incorrect')));

            return;
        }

        $limiter->reset();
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
        TwoFactorPolicy $twoFactorPolicy,
        TwoFactorCredentials $twoFactorCredentials,
        TotpVerifier $totpVerifier,
        TwoFactorAudit $twoFactorAudit,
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
        $mfaRequired = $twoFactorPolicy->required($user);

        $session = $request->getSession();

        $form = $this->createForm(ChangePasswordType::class, [
            'enable2FA' => $user->getMfaEnabled(),
        ], [
            'user' => $user,
            'portal_name' => $settingsManager->getSetting('platform.institution'),
            'password_hasher' => $passwordHasher,
            'enable_2fa_field' => $twoFaEnabledGlobally && !$isForcedPasswordChange && !$mfaRequired,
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
                    $twoFaToggleRequested = $twoFaEnabledGlobally && !$isForcedPasswordChange && !$mfaRequired && $form->has('enable2FA')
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
                        $encryptedSecret = $this->totpSecretCipher->encrypt($secret);
                        if ('' === $encryptedSecret) {
                            $form->get('confirm2FACode')->addError(new FormError(
                                $this->translator->trans('Invalid 2FA configuration.')
                            ));
                        }
                    }

                    $activationStep = null;
                    if ($form->isValid() && $twoFaToggleRequested) {
                        $code = (string) $form->get('confirm2FACode')->getData();
                        if ($enable2FA) {
                            $activationStep = $totpVerifier->matchingStep((string) $session->get('temporary_mfa_secret'), $code);
                            if (null === $activationStep) {
                                $form->get('confirm2FACode')->addError(new FormError($this->translator->trans('The 2FA code is invalid or expired.')));
                            }
                        } elseif (!$twoFactorCredentials->verify($user, $code, false)) {
                            $form->get('confirm2FACode')->addError(new FormError($this->translator->trans('The 2FA code is invalid or expired.')));
                        }
                    }
                    if ($form->isValid() && ($passwordChangeRequested || $twoFaToggleRequested)) {
                        if ($twoFaToggleRequested) {
                            $user->setMfaEnabled($enable2FA);
                            $user->setMfaSecret($enable2FA ? $encryptedSecret : null);
                            $user->setMfaService($enable2FA ? 'TOTP' : null);
                            $user->setMfaBackupCodes(null);
                            $user->setMfaLastUsed($enable2FA && null !== $activationStep ? new DateTime('@'.$activationStep) : null);
                        }

                        if ($passwordChangeRequested) {
                            $user->setPlainPassword($newPassword);
                            $user->setPasswordUpdatedAt(new DateTime());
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
                            $twoFactorAudit->record($enable2FA ? 'user_2fa_enabled' : 'user_2fa_disabled', (int) $user->getId());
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
            'mfa_required' => $mfaRequired,
            'mfa_needs_setup' => $mfaRequired && !$user->getMfaEnabled(),
            'mfa_recovery_available' => $twoFaEnabledGlobally && $user->getMfaEnabled() && !$isForcedPasswordChange,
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
}
