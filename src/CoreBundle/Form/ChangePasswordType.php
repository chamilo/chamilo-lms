<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Form;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\PasswordPolicyValidator;
use Chamilo\CoreBundle\Security\TwoFactor\TotpSecretCipher;
use Chamilo\CoreBundle\Security\TwoFactor\TotpVerifier;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @template T of object
 *
 * @extends AbstractType<T>
 */
class ChangePasswordType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly PasswordPolicyValidator $passwordPolicyValidator,
        private readonly TotpSecretCipher $totpSecretCipher,
        private readonly TotpVerifier $totpVerifier,
        private readonly SettingsManager $settingsManager,
    ) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Add basic fields for password change
        $builder
            ->add('currentPassword', PasswordType::class, [
                'label' => 'Current password',
                'required' => false,
                'mapped' => false,
            ])
            ->add('newPassword', PasswordType::class, [
                'label' => 'New password',
                'required' => false,
                'mapped' => false,
            ])
            ->add('confirmPassword', PasswordType::class, [
                'label' => 'Confirm new password',
                'required' => false,
                'mapped' => false,
            ])
        ;

        // Show 2FA fields only when allowed by controller/options
        if ($options['enable_2fa_field']) {
            $builder->add('enable2FA', CheckboxType::class, [
                'label' => 'Enable two-factor authentication (2FA)',
                'required' => false,
            ]);

            $builder->add('confirm2FACode', TextType::class, [
                'label' => 'Enter your 2FA code',
                'required' => false,
                'mapped' => false,
            ]);
        }

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($options): void {
            $form = $event->getForm();
            $user = $form->getConfig()->getOption('user');

            if (!$user instanceof User) {
                return;
            }

            $currentPassword = (string) $form->get('currentPassword')->getData();
            $newPassword = (string) $form->get('newPassword')->getData();
            $confirmPassword = (string) $form->get('confirmPassword')->getData();
            $enable2FA = $form->has('enable2FA')
                ? (bool) $form->get('enable2FA')->getData()
                : false;
            $code = $form->has('confirm2FACode')
                ? $form->get('confirm2FACode')->getData()
                : null;
            $passwordHasher = $form->getConfig()->getOption('password_hasher');
            $checkPasswordRequirements = 'true' === $this->settingsManager->getDecodedSetting('security.check_password');

            // Validate current password and confirmation if user wants to update password
            if ('' !== $newPassword || '' !== $confirmPassword) {
                if ('' === $currentPassword) {
                    $form->get('currentPassword')->addError(new FormError(
                        $this->translator->trans('Current password is required to change your password.')
                    ));
                } elseif ($passwordHasher && !$passwordHasher->isPasswordValid($user, $currentPassword)) {
                    $form->get('currentPassword')->addError(new FormError(
                        $this->translator->trans('The current password is incorrect')
                    ));
                }

                if ('' === $newPassword) {
                    $form->get('newPassword')->addError(new FormError(
                        $this->translator->trans('Enter your new password here.')
                    ));
                } elseif ($checkPasswordRequirements) {
                    foreach ($this->passwordPolicyValidator->validate($newPassword) as $error) {
                        $form->get('newPassword')->addError(new FormError($error));
                    }
                }

                if ($newPassword !== $confirmPassword) {
                    $form->get('confirmPassword')->addError(new FormError(
                        $this->translator->trans('Passwords do not match')
                    ));
                }
            }

            // Guard 2FA validation behind the global toggle AND presence of the field
            if (true === $options['global_2fa_enabled'] && $form->has('confirm2FACode')) {
                if ($user->getMfaEnabled() || $enable2FA) {
                    if (empty($code)) {
                        $form->get('confirm2FACode')->addError(new FormError(
                            $this->translator->trans('The 2FA code is required.')
                        ));
                    } elseif ($user->getMfaEnabled()) {
                        // Decrypt the stored MFA secret (supports both v2 and legacy formats).
                        $decryptedSecret = $this->totpSecretCipher->decrypt($user->getMfaSecret());

                        if ('' === $decryptedSecret) {
                            $form->get('confirm2FACode')->addError(new FormError(
                                $this->translator->trans('Invalid 2FA configuration.')
                            ));

                            return;
                        }

                        if (!$this->totpVerifier->verifyAgainstSecret($decryptedSecret, $code)) {
                            $form->get('confirm2FACode')->addError(new FormError(
                                $this->translator->trans('The 2FA code is invalid or expired.')
                            ));
                        }
                    } elseif ($enable2FA) {
                        // First activation: the new secret only lives in the session until the
                        // user proves, with a valid code, that their authenticator app holds it.
                        $pendingSecret = (string) ($options['pending_mfa_secret'] ?? '');

                        if (!$this->totpVerifier->verifyAgainstSecret($pendingSecret, $code)) {
                            $form->get('confirm2FACode')->addError(new FormError(
                                $this->translator->trans('The 2FA code is invalid or expired.')
                            ));
                        }
                    }
                }
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_protection' => true,
            'csrf_field_name' => '_token',
            'csrf_token_id' => 'change_password',
            'enable_2fa_field' => true,
            'global_2fa_enabled' => true,
            'user' => null,
            'portal_name' => 'Chamilo',
            'password_hasher' => null,
            // Secret generated for a first 2FA activation, not saved yet (see AccountController).
            'pending_mfa_secret' => null,
        ]);
    }
}
