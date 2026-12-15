<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Settings;

use Chamilo\CoreBundle\Form\Type\YesNoType;
use Chamilo\CoreBundle\Security\ContentSecurityPolicy;
use Chamilo\CoreBundle\Security\RememberMeLifetime;
use Chamilo\CoreBundle\Security\TemporaryPasswordPolicy;
use Chamilo\CoreBundle\Transformer\ArrayToIdentifierTransformer;
use Sylius\Bundle\SettingsBundle\Schema\AbstractSettingsBuilder;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Json;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Regex;

class SecuritySettingsSchema extends AbstractSettingsSchema
{
    // These settings are deliberately not inherited by secondary access URLs.
    public const array OPEN_BADGES3_DEFAULTS = [
        'open_badges3_self_service' => 'false',
    ];

    public function buildSettings(AbstractSettingsBuilder $builder): void
    {
        $builder->setDefaults([
            'antivirus_upload_enabled' => 'false',
            'filter_terms' => '',
            'teacher_use_js' => 'true',
            'encrypted_user_fields' => [],
            'admins_can_set_users_pass' => 'true',
            'allow_strength_pass_checker' => 'true',
            'allow_captcha' => 'false',
            'user_reset_password' => 'false',
            'user_reset_password_token_limit' => '3600',
            'captcha_number_mistakes_to_block_account' => '',
            'captcha_time_to_block' => '',
            'prevent_multiple_simultaneous_login' => 'false',
            'check_password' => 'false',
            'security_strict_transport' => 'strict-transport-security: max-age=31536000; includeSubDomains',
            'content_security_policy_mode' => ContentSecurityPolicy::MODE_DISABLED,
            'security_content_policy' => "default-src 'self'; script-src 'self' 'unsafe-eval' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; child-src 'self' *.youtube.com yt.be *.vimeo.com *.slideshare.com;",
            'security_content_policy_report_only' => "default-src 'self'; script-src *://*.google.com:*",
            'security_public_key_pins' => '',
            'security_public_key_pins_report_only' => '',
            'security_x_frame_options' => 'SAMEORIGIN',
            'security_xss_protection' => '1; mode=block',
            'security_x_content_type_options' => 'nosniff',
            'security_referrer_policy' => 'origin-when-cross-origin',
            'security_block_inactive_users_immediately' => 'false',
            'password_requirements' => '',
            'allow_online_users_by_status' => '',
            'showonline' => 'no',
            'security_session_cookie_samesite_none' => 'false',
            'session_expiration_warning_enabled' => 'false',
            'session_expiration_warning_seconds' => '180',
            'remember_me_days' => '14',
            'anonymous_autoprovisioning' => 'false',
            'access_to_personal_file_for_all' => 'false',
            'password_rotation_days' => '0',
            '2fa_enable' => 'false',
            '2fa_force_roles' => '',
            'proxy_settings' => '',
            'login_max_attempt_before_blocking_account' => '0',
            'force_renew_password_at_first_login' => 'false',
            'force_password_change_after_admin_reset' => 'false',
            'temporary_password_ttl_hours' => '0',
            'hide_breadcrumb_if_not_allowed' => 'false',
            'file_integrity_check_notify_admins' => '',
            'oauth_server_enabled' => 'false',
            'dynamic_client_registration' => 'false',
            ...self::OPEN_BADGES3_DEFAULTS,
            'mcp_enabled' => 'false',
            'mcp_allowed_roles' => '{"ADMIN":true,"COURSEMANAGER":true,"STUDENT":false,"HRM":false,"SESSIONADMIN":false,"STUDENT_BOSS":false,"INVITEE":false}',
            'external_api_enabled' => 'false',
            'confidential_reporting_enabled' => 'false',
            'confidential_reporting_min_reporters' => '2',
            'confidential_reporting_attachments_enabled' => 'true',
            'confidential_reporting_notifications_enabled' => 'false',
        ])
            ->setTransformer('encrypted_user_fields', new ArrayToIdentifierTransformer())
        ;

        $allowedTypes = [
            'encrypted_user_fields' => ['array'],
            'allow_strength_pass_checker' => ['string'],
        ];
        $this->setMultipleAllowedTypes($allowedTypes, $builder);
    }

    public function buildForm(FormBuilderInterface $builder): void
    {
        $builder
            ->add('encrypted_user_fields', ChoiceType::class, [
                'choices' => [
                    'Biography' => 'biography',
                    'Phone' => 'phone',
                    'Address' => 'address',
                ],
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->add('antivirus_upload_enabled', YesNoType::class)
            ->add('filter_terms', TextareaType::class)
            ->add('teacher_use_js', YesNoType::class)
            ->add('admins_can_set_users_pass', YesNoType::class)
            ->add('allow_strength_pass_checker', YesNoType::class)
            ->add('allow_captcha', YesNoType::class)
            ->add('user_reset_password', YesNoType::class)
            ->add('user_reset_password_token_limit')
            ->add('captcha_number_mistakes_to_block_account', TextType::class)
            ->add('captcha_time_to_block')
            ->add('prevent_multiple_simultaneous_login', YesNoType::class)
            ->add('check_password', YesNoType::class)
            ->add('security_strict_transport', TextType::class)
            ->add('content_security_policy_mode', ChoiceType::class, [
                'choices' => [
                    'Disabled' => ContentSecurityPolicy::MODE_DISABLED,
                    'Report only' => ContentSecurityPolicy::MODE_REPORT_ONLY,
                    'Enforce' => ContentSecurityPolicy::MODE_ENFORCE,
                ],
                'placeholder' => false,
            ])
            ->add('security_content_policy', TextType::class, [
                'constraints' => [
                    new Length(max: ContentSecurityPolicy::MAX_POLICY_LENGTH),
                    new Regex(pattern: ContentSecurityPolicy::POLICY_PATTERN),
                ],
            ])
            ->add('security_content_policy_report_only', TextType::class, [
                'constraints' => [
                    new Length(max: ContentSecurityPolicy::MAX_POLICY_LENGTH),
                    new Regex(pattern: ContentSecurityPolicy::POLICY_PATTERN),
                ],
            ])
            ->add('security_public_key_pins', TextType::class)
            ->add('security_public_key_pins_report_only', TextType::class)
            ->add('security_x_frame_options', TextType::class)
            ->add('security_xss_protection', TextType::class)
            ->add('security_x_content_type_options', TextType::class)
            ->add('security_referrer_policy', TextType::class)
            ->add('security_block_inactive_users_immediately', YesNoType::class)
            ->add('password_requirements', TextareaType::class)
            ->add('allow_online_users_by_status', TextareaType::class)
            ->add(
                'showonline',
                ChoiceType::class,
                [
                    'choices' => [
                        'No' => 'no',
                        'Course' => 'course',
                        'Users' => 'users',
                        'World' => 'world',
                    ],
                ]
            )
            ->add('security_session_cookie_samesite_none', YesNoType::class)
            ->add('session_expiration_warning_enabled', YesNoType::class)
            ->add('session_expiration_warning_seconds', TextType::class)
            ->add('remember_me_days', IntegerType::class, [
                'constraints' => [new Range(min: 0, max: RememberMeLifetime::MAX_DAYS)],
            ])
            ->add('anonymous_autoprovisioning', YesNoType::class)
            ->add('access_to_personal_file_for_all', YesNoType::class)
            ->add('password_rotation_days', TextType::class)
            ->add('2fa_enable', YesNoType::class)
            ->add('2fa_force_roles', TextareaType::class, ['required' => false, 'constraints' => [new Json()]])
            ->add('proxy_settings', TextareaType::class)
            ->add('login_max_attempt_before_blocking_account', TextType::class)
            ->add('force_renew_password_at_first_login', YesNoType::class)
            ->add('force_password_change_after_admin_reset', YesNoType::class)
            ->add('temporary_password_ttl_hours', IntegerType::class, [
                'constraints' => [new Range(min: 0, max: TemporaryPasswordPolicy::MAX_TTL_HOURS)],
            ])
            ->add('hide_breadcrumb_if_not_allowed', YesNoType::class)
            ->add('file_integrity_check_notify_admins', TextareaType::class)
            ->add('oauth_server_enabled', YesNoType::class)
            ->add('dynamic_client_registration', YesNoType::class)
            ->add('open_badges3_self_service', YesNoType::class)
            ->add('mcp_enabled', YesNoType::class)
            ->add('mcp_allowed_roles', TextareaType::class, [
                'constraints' => [new Json()],
            ])
            ->add('external_api_enabled', YesNoType::class)
            ->add('confidential_reporting_enabled', YesNoType::class)
            ->add('confidential_reporting_min_reporters', IntegerType::class, [
                'constraints' => [new Range(min: 2, max: 10)],
            ])
            ->add('confidential_reporting_attachments_enabled', YesNoType::class)
            ->add('confidential_reporting_notifications_enabled', YesNoType::class)
        ;

        $this->updateFormFieldsFromSettingsInfo($builder);
    }
}
