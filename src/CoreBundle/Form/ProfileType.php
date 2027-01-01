<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Form;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Form\Type\HtmlEditorType;
use Chamilo\CoreBundle\Form\Type\IllustrationType;
use Chamilo\CoreBundle\Helpers\ThemeHelper;
use Chamilo\CoreBundle\Helpers\User\OwnEmailChangePolicy;
use Chamilo\CoreBundle\Helpers\User\UserConditionFields;
use Chamilo\CoreBundle\Helpers\UsernameHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\User\ProfileNotificationPreferences;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeZone;
use PauseTraining;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Email as EmailConstraint;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Throwable;

use const JSON_THROW_ON_ERROR;

/**
 * @template-extends AbstractType<User>
 */
class ProfileType extends AbstractType
{
    private const array PORTFOLIO_FIELDS = [
        'competences' => 'My competences',
        'diplomas' => 'My diplomas',
        'teach' => 'What I can teach',
        'openarea' => 'My personal open area',
    ];

    public function __construct(
        private readonly LanguageRepository $languageRepository,
        private readonly SettingsManager $settingsManager,
        private readonly ProfileNotificationPreferences $notificationPreferences,
        private readonly ThemeHelper $themeHelper,
        private readonly OwnEmailChangePolicy $ownEmailChangePolicy,
        private readonly UserConditionFields $userConditionFields,
        private readonly UsernameHelper $usernameHelper,
        private readonly UserRepository $userRepository,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $changeableOptions = $this->normalizeSettingList(
            $this->settingsManager->getSetting('profile.changeable_options', true) ?? []
        );
        $visibleOptions = $this->normalizeSettingList(
            $this->settingsManager->getSetting('profile.visible_options', true) ?? []
        );

        $requiredOptions = $this->normalizeSettingList(
            $this->settingsManager->getSetting('registration.required_profile_fields', true)
            ?? $this->settingsManager->getSetting('registration.required_fields', true)
            ?? []
        );

        $usersTimezonesEnabled = 'true' === (string) $this->settingsManager->getSetting('profile.use_users_timezone', true);

        $addressGeolocalizationEnabled = 'true' === (string) $this->settingsManager->getSetting(
            'profile.enable_profile_user_address_geolocalization',
            true
        );

        $rawFine = $this->settingsManager->getSetting('profile.profile_fields_visibility', true) ?? [];
        if (\is_string($rawFine)) {
            try {
                $decoded = json_decode($rawFine, true, 512, JSON_THROW_ON_ERROR);
                $rawFine = \is_array($decoded) ? $decoded : [];
            } catch (Throwable) {
                $rawFine = [];
            }
        }

        $fieldsVisibility = [];
        if (\is_array($rawFine)) {
            $fieldsVisibility = $rawFine['options'] ?? $rawFine;
            if (!\is_array($fieldsVisibility)) {
                $fieldsVisibility = [];
            }
        }

        $hasFine = !empty($fieldsVisibility);

        $expandMap = [
            'name' => ['firstname', 'lastname'],
            'surname' => ['lastname'],
        ];

        $expand = static function (array $keys) use ($expandMap): array {
            $out = [];
            foreach ($keys as $key) {
                $out = array_merge($out, $expandMap[$key] ?? [$key]);
            }

            return array_values(array_unique($out));
        };

        $visibleHigh = $expand($visibleOptions);
        $editableHigh = $expand($changeableOptions);
        $requiredHigh = $expand($requiredOptions);

        $languages = array_flip($this->languageRepository->getAllAvailableToArray(true, true));
        $loginIsEmail = 'true' === (string) $this->settingsManager->getSetting('profile.login_is_email', true);
        $user = $builder->getData();
        $userThemeEnabled = 'true' === (string) $this->settingsManager->getSetting('profile.user_selected_theme', true);

        $pauseTrainingFields = [
            'pause_formation',
            'start_pause_date',
            'end_pause_date',
            'disable_emails',
        ];

        $fieldsMap = [
            'firstname' => [
                'field' => 'firstname',
                'type' => TextType::class,
                'label' => 'First name',
            ],
            'lastname' => [
                'field' => 'lastname',
                'type' => TextType::class,
                'label' => 'Last name',
            ],
            'officialcode' => [
                'field' => 'official_code',
                'type' => TextType::class,
                'label' => 'Official code',
            ],
            'email' => [
                'field' => 'email',
                'type' => EmailType::class,
                'label' => 'E-mail',
                'form_options' => [
                    'constraints' => $loginIsEmail ? [$this->emailAsUsernameConstraint($user)] : [],
                ],
            ],
            'picture' => [
                'field' => 'illustration',
                'type' => IllustrationType::class,
                'label' => 'Picture',
                'mapped' => false,
            ],
            'login' => [
                'field' => 'login',
                'type' => TextType::class,
                'label' => 'Username',
                'form_options' => [
                    'property_path' => 'username',
                    'constraints' => [$this->usernameConstraint($user)],
                ],
            ],
            'password' => [
                'field' => 'password',
                'type' => PasswordType::class,
                'label' => 'Password',
                'mapped' => false,
                'required' => false,
            ],
            'language' => [
                'field' => 'locale',
                'type' => ChoiceType::class,
                'label' => 'Language',
                'choices' => $languages,
                'required' => true,
                'placeholder' => null,
                'choice_translation_domain' => false,
            ],
            'phone' => [
                'field' => 'phone',
                'type' => TextType::class,
                'label' => 'Phone number',
            ],
            'address' => [
                'field' => 'address',
                'type' => TextType::class,
                'label' => 'Address',
                'required' => false,
            ],
            'theme' => [
                'field' => 'theme',
                'type' => ChoiceType::class,
                'label' => 'Graphical theme',
                'form_options' => function (): array {
                    $themes = $this->themeHelper->getSelectableThemes();

                    return [
                        'choices' => array_map('strval', array_keys($themes)),
                        'choice_label' => static fn (string $slug): string => $themes[$slug],
                        'choice_translation_domain' => false,
                        'placeholder' => 'Platform default',
                    ];
                },
            ],
            'date_of_birth' => [
                'field' => 'date_of_birth',
                'type' => DateType::class,
                'label' => 'Date of birth',
                'required' => false,
                'form_options' => [
                    'widget' => 'single_text',
                    'html5' => false,
                    'format' => 'yyyy-MM-dd',
                    'property_path' => 'dateOfBirth',
                    'attr' => [
                        'class' => 'js-date-of-birth',
                        'placeholder' => 'YYYY-MM-DD',
                        'autocomplete' => 'bday',
                        'inputmode' => 'numeric',
                    ],
                ],
            ],
            'timezone' => [
                'field' => 'timezone',
                'type' => ChoiceType::class,
                'label' => 'Timezone',
                'required' => false,
                'form_options' => static function (): array {
                    $timezones = DateTimeZone::listIdentifiers();
                    sort($timezones);
                    $choices = array_combine($timezones, $timezones);

                    return [
                        'choices' => $choices,
                        'placeholder' => '',
                        'choice_translation_domain' => false,
                    ];
                },
            ],
        ];

        $isCoreVisible = function (
            string $key
        ) use (
            $fieldsVisibility,
            $visibleHigh,
            $hasFine,
            $userThemeEnabled,
            $usersTimezonesEnabled,
            $addressGeolocalizationEnabled
        ): bool {
            if ('theme' === $key && !$userThemeEnabled) {
                return false;
            }

            if ('timezone' === $key) {
                return $usersTimezonesEnabled;
            }

            if ('address' === $key) {
                if (!$addressGeolocalizationEnabled) {
                    return false;
                }

                if ($hasFine) {
                    return \array_key_exists($key, $fieldsVisibility);
                }

                return true;
            }

            if ($hasFine) {
                return \array_key_exists($key, $fieldsVisibility);
            }

            return \in_array($key, $visibleHigh, true);
        };

        $isCoreEditable = function (
            string $key
        ) use (
            $fieldsVisibility,
            $editableHigh,
            $loginIsEmail,
            $usersTimezonesEnabled,
            $addressGeolocalizationEnabled
        ): bool {
            if ('login' === $key && $loginIsEmail) {
                return false;
            }

            if ('timezone' === $key) {
                return $usersTimezonesEnabled;
            }

            if ('address' === $key) {
                if (!$addressGeolocalizationEnabled) {
                    return false;
                }

                if (\array_key_exists($key, $fieldsVisibility)) {
                    return (bool) $fieldsVisibility[$key];
                }

                return true;
            }

            if (\array_key_exists($key, $fieldsVisibility)) {
                return (bool) $fieldsVisibility[$key];
            }

            return \in_array($key, $editableHigh, true);
        };

        $isCoreRequired = static function (string $key) use ($requiredHigh): bool {
            return \in_array($key, $requiredHigh, true);
        };

        foreach ($fieldsMap as $key => $fieldConfig) {
            if ('timezone' === $key) {
                continue;
            }

            if ('password' === $key && !$options['include_password_field']) {
                continue;
            }

            if (!$isCoreVisible($key)) {
                continue;
            }

            $required = (bool) ($fieldConfig['required'] ?? false);
            if (!$required && $isCoreRequired($key)) {
                $required = true;
            }

            $isEditable = $isCoreEditable($key);

            /** @var array<string, mixed> $opts */
            $opts = [
                'label' => $fieldConfig['label'],
                'required' => $required,
                'mapped' => $fieldConfig['mapped'] ?? true,
            ];

            if (isset($fieldConfig['choices'])) {
                $opts['choices'] = $fieldConfig['choices'];
                if (isset($fieldConfig['placeholder'])) {
                    $opts['placeholder'] = $fieldConfig['placeholder'];
                }
                if (isset($fieldConfig['choice_translation_domain'])) {
                    $opts['choice_translation_domain'] = $fieldConfig['choice_translation_domain'];
                }
            }

            if (isset($fieldConfig['form_options'])) {
                $extra = \is_callable($fieldConfig['form_options'])
                    ? ($fieldConfig['form_options'])()
                    : (array) $fieldConfig['form_options'];
                $opts = array_merge($opts, $extra);
            }

            if (\in_array($fieldConfig['type'], [TextType::class, EmailType::class], true)) {
                $opts['empty_data'] = '';
                $opts['trim'] = true;
            }

            if (!$isEditable) {
                $opts['disabled'] = true;
                $opts['required'] = false;
            }

            if ($opts['required']) {
                $existingLabelAttr = $opts['label_attr'] ?? [];
                $existingClass = (string) ($existingLabelAttr['class'] ?? '');
                $existingLabelAttr['class'] = trim($existingClass.' required');
                $opts['label_attr'] = $existingLabelAttr;
            }

            if ('email' === $key) {
                $constraints = $opts['constraints'] ?? [];
                $constraints = $this->addConstraintIfMissing(
                    $constraints,
                    EmailConstraint::class,
                    new EmailConstraint(
                        mode: EmailConstraint::VALIDATION_MODE_HTML5,
                        message: 'Please enter a valid email address.',
                    )
                );
                $opts['constraints'] = $constraints;
                $opts['invalid_message'] = 'Please enter a valid email address.';
                $opts['empty_data'] = '';
            } elseif ($opts['required'] && 'picture' !== $key && 'password' !== $key) {
                $constraints = $opts['constraints'] ?? [];
                $constraints = $this->addConstraintIfMissing(
                    $constraints,
                    NotBlank::class,
                    new NotBlank(message: 'This value should not be blank.')
                );
                $opts['constraints'] = $constraints;
            }

            $builder->add($fieldConfig['field'], $fieldConfig['type'], $opts);

            if ('email' === $key && $isEditable && $user instanceof User && $this->ownEmailChangePolicy->requiresPassword($user)) {
                $builder->add('current_password', PasswordType::class, [
                    'label' => 'Current password',
                    'help' => 'In order to change your e-mail address, you are required to confirm your password',
                    'mapped' => false,
                    'required' => false,
                    'attr' => ['autocomplete' => 'current-password'],
                ]);
            }

            if ('picture' === $key && $isEditable) {
                $builder->add('illustration_crop', HiddenType::class, [
                    'mapped' => false,
                    'required' => false,
                ]);

                if ($options['has_illustration']) {
                    $builder->add('delete_illustration', CheckboxType::class, [
                        'label' => 'Delete photo',
                        'mapped' => false,
                        'required' => false,
                    ]);
                }
            }
        }

        if ($isCoreVisible('timezone')) {
            $tzCfg = $fieldsMap['timezone'];
            $isEditable = $isCoreEditable('timezone');

            /** @var array<string, mixed> $opts */
            $opts = [
                'label' => $tzCfg['label'],
                'required' => $tzCfg['required'],
                'mapped' => true,
            ];
            $extra = ($tzCfg['form_options'])();
            $opts = array_merge($opts, $extra);

            if (!$isEditable) {
                $opts['disabled'] = true;
                $opts['required'] = false;
            }

            if ($opts['required']) {
                $existingLabelAttr = $opts['label_attr'] ?? [];
                $existingClass = (string) ($existingLabelAttr['class'] ?? '');
                $existingLabelAttr['class'] = trim($existingClass.' required');
                $opts['label_attr'] = $existingLabelAttr;

                $constraints = $opts['constraints'] ?? [];
                $constraints[] = new NotBlank(message: 'This value should not be blank.');
                $opts['constraints'] = $constraints;
            }

            $builder->add($tzCfg['field'], $tzCfg['type'], $opts);
        }

        if ('true' === (string) $this->settingsManager->getSetting('profile.extended_profile', true)) {
            foreach (self::PORTFOLIO_FIELDS as $field => $label) {
                $builder->add($field, HtmlEditorType::class, ['label' => $label, 'required' => false]);
            }
        }

        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();
            if (!\is_array($data)) {
                return;
            }

            if (\array_key_exists('email', $data) && null === $data['email']) {
                $data['email'] = '';
            }

            if (\array_key_exists('address', $data) && null === $data['address']) {
                $data['address'] = '';
            }

            $event->setData($data);
        });

        if ($user instanceof User) {
            $this->notificationPreferences->addFields($builder, $user, $fieldsVisibility);
        }

        $coreKeys = array_merge(array_keys($fieldsMap), ProfileNotificationPreferences::VARIABLES);
        $extraAllowlist = [];
        $extraEditableMap = [];

        if ($hasFine) {
            foreach ($fieldsVisibility as $key => $bool) {
                if (!\in_array($key, $coreKeys, true)) {
                    $extraAllowlist[] = $key;
                    $extraEditableMap[$key] = (bool) $bool;
                }
            }
        }

        foreach ($this->userConditionFields->getVariables() as $variable) {
            $extraEditableMap[$variable] = false;
        }

        $showPauseTrainingFields = $this->shouldShowPauseTrainingFields();

        if (!$hasFine || $extraAllowlist || $showPauseTrainingFields) {
            $builder->add('extra_fields', ExtraFieldType::class, [
                'mapped' => false,
                'label' => false,
                'visibility_allowlist' => $extraAllowlist,
                'visibility_editable_map' => $extraEditableMap,
                'visibility_strict' => $hasFine,
                'forced_visible_variables' => $showPauseTrainingFields ? $pauseTrainingFields : [],
                'forced_editable_map' => $showPauseTrainingFields ? array_fill_keys($pauseTrainingFields, true) : [],
                'excluded_variables' => array_merge(
                    ProfileNotificationPreferences::VARIABLES,
                    // The time zone of the user has its own field.
                    ['timezone'],
                    $showPauseTrainingFields ? [] : $pauseTrainingFields,
                ),
                'item' => $builder->getData(),
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => User::class,
            'include_password_field' => false,
            'has_illustration' => false,
        ]);

        $resolver->setAllowedTypes('include_password_field', 'bool');
        $resolver->setAllowedTypes('has_illustration', 'bool');
    }

    /**
     * Only a new username is checked: one that another tool created earlier must not block the profile.
     */
    private function usernameConstraint(mixed $user): Callback
    {
        $stored = $user instanceof User ? $user->getUsername() : '';

        return new Callback(function (?string $username, ExecutionContextInterface $context) use ($stored): void {
            $username = (string) $username;
            if ($username === $stored) {
                return;
            }

            if (\strlen($username) > User::USERNAME_MAX_LENGTH) {
                $context->buildViolation('The login needs to be maximum %s characters long')
                    ->setParameter('%s', (string) User::USERNAME_MAX_LENGTH)
                    ->setTranslationDomain('messages')
                    ->addViolation()
                ;
            } elseif (!$this->usernameHelper->isValid($username)) {
                $context->buildViolation('Your login can only contain letters, numbers and _.-')
                    ->setTranslationDomain('messages')
                    ->addViolation()
                ;
            }
        });
    }

    /**
     * With profile.login_is_email a new address is a new username too, so nobody else may have it.
     */
    private function emailAsUsernameConstraint(mixed $user): Callback
    {
        $stored = $user instanceof User ? $user->getEmail() : '';
        $userId = $user instanceof User ? $user->getId() : null;

        return new Callback(function (?string $email, ExecutionContextInterface $context) use ($stored, $userId): void {
            if ((string) $email === $stored) {
                return;
            }

            $owner = $this->userRepository->loadUserByIdentifier((string) $email);
            if (null !== $owner && $owner->getId() !== $userId) {
                $context->buildViolation('This login is already in use')
                    ->setTranslationDomain('messages')
                    ->addViolation()
                ;
            }
        });
    }

    private function addConstraintIfMissing(array $constraints, string $constraintClass, object $constraint): array
    {
        foreach ($constraints as $existingConstraint) {
            if ($existingConstraint instanceof $constraintClass) {
                return $constraints;
            }
        }

        $constraints[] = $constraint;

        return $constraints;
    }

    private function normalizeSettingList(mixed $value): array
    {
        if (\is_array($value)) {
            return array_values(array_filter(array_map(
                static fn ($item) => \is_string($item) ? trim($item) : '',
                $value
            )));
        }

        if (\is_string($value)) {
            $value = trim($value);
            if ('' === $value) {
                return [];
            }

            return array_values(array_filter(array_map('trim', explode(',', $value))));
        }

        return [];
    }

    private function shouldShowPauseTrainingFields(): bool
    {
        if (!$this->loadPauseTrainingPlugin()) {
            return false;
        }

        try {
            $plugin = PauseTraining::create();

            return 'true' === (string) $plugin->get('tool_enable')
                && 'true' === (string) $plugin->get('allow_users_to_edit_pause_formation');
        } catch (Throwable) {
            return false;
        }
    }

    private function loadPauseTrainingPlugin(): bool
    {
        if (class_exists(PauseTraining::class, false)) {
            return true;
        }

        $pluginBasePath = $this->projectDir.'/public/plugin';
        $candidateFiles = [
            $pluginBasePath.'/PauseTraining/PauseTraining.php',
            $pluginBasePath.'/pausetraining/PauseTraining.php',
        ];

        foreach ($candidateFiles as $candidateFile) {
            if (is_file($candidateFile)) {
                break;
            }
        }

        return PauseTraining::create()->isEnabled();
    }
}
