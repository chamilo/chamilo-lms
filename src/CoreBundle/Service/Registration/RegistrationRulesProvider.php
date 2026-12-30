<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Registration;

use Chamilo\CoreBundle\Entity\ExtraField as ExtraFieldEntity;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use ExtraField;
use Security;
use Symfony\Contracts\Translation\TranslatorInterface;

use const COURSEMANAGER;
use const STUDENT;

/**
 * Port of the settings handling at the top of the legacy public/main/auth/registration.php.
 * The setting names are the ones the legacy page read.
 */
class RegistrationRulesProvider
{
    /**
     * Extra fields that must never be shown on the registration form.
     */
    private const array EXTRA_FIELD_BLACKLIST = [
        'mail_notify_invitation',
        'mail_notify_message',
        'mail_notify_group_message',
    ];

    /**
     * Legacy tokens of registration.required_profile_fields => form field key.
     */
    private const array PROFILE_FIELD_KEY_MAP = [
        'officialcode' => 'official_code',
        'email' => 'email',
        'language' => 'language',
        'phone' => 'phone',
        'official_code' => 'official_code',
    ];

    /**
     * Field key => accepted spellings in the multi-select settings (the legacy one is misspelled).
     */
    private const array EXTENDED_PROFILE_FIELDS = [
        'competences' => ['mycompetences', 'mycomptetences'],
        'diplomas' => ['mydiplomas'],
        'teach' => ['myteach'],
        'openarea' => ['mypersonalopenarea'],
    ];

    public function __construct(
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly NameConventionHelper $nameConventionHelper,
    ) {}

    /**
     * @param bool $ensureConditionFields create the checkbox extra fields behind profile.show_conditions_to_user
     *                                    when missing (done on submit only: a GET must not write)
     */
    public function create(bool $ensureConditionFields = false): RegistrationRules
    {
        $allowTeacher = $this->isTeacherRegistrationAllowed();
        $allowedFields = $this->readAllowedFields();

        // The role selector exists only when teacher self-registration is allowed.
        if ($allowTeacher && !\in_array('status', $allowedFields, true)) {
            $allowedFields[] = 'status';
        }

        $requiredProfileFields = $this->readRequiredProfileFields();

        // Mandatory fields are forced visible.
        foreach (['language', 'phone', 'official_code'] as $field) {
            if (isset($requiredProfileFields[$field]) && !\in_array($field, $allowedFields, true)) {
                $allowedFields[] = $field;
            }
        }

        // The 1.11 "registration/email" setting no longer exists: only required_profile_fields remains.
        $emailRequired = isset($requiredProfileFields['email']);
        $loginIsEmail = 'true' === $this->settingsManager->getSetting('login_is_email', true);
        if ($loginIsEmail) {
            // The e-mail is the login: always required.
            $emailRequired = true;
        }

        $conditions = $this->readConditions();
        if ($ensureConditionFields) {
            $this->ensureConditionFields($conditions);
        }
        [$extraFieldVariables, $requiredExtraFields] = $this->resolveExtraFields($allowedFields, $conditions);

        return new RegistrationRules(
            allowTeacher: $allowTeacher,
            loginIsEmail: $loginIsEmail,
            emailRequired: $emailRequired,
            firstnameRequired: 'false' !== $this->settingsManager->getSetting('registration.firstname_required', true),
            westernNameOrder: $this->nameConventionHelper->isFirstNameFirst(),
            phoneVisible: \in_array('phone', $allowedFields, true),
            phoneRequired: isset($requiredProfileFields['phone']),
            languageVisible: \in_array('language', $allowedFields, true),
            languageRequired: isset($requiredProfileFields['language']),
            officialCodeVisible: \in_array('official_code', $allowedFields, true),
            // Phone is personal data and the official code only exists in organizations that identify people by code:
            // both are optional unless required_profile_fields lists them (the 1.11 default made them mandatory).
            officialCodeRequired: isset($requiredProfileFields['official_code']),
            dateOfBirthVisible: \in_array('date_of_birth', $allowedFields, true),
            // The legacy page never rendered an address field. It appears only when the platform lists it explicitly
            // in allow_fields_inscription (not through the built-in default list, which would add it to every portal).
            addressVisible: $this->hasAllowedFieldsConfiguration() && \in_array('address', $allowedFields, true),
            extendedProfile: $this->readExtendedProfile(),
            extraFieldVariables: $extraFieldVariables,
            requiredExtraFields: $requiredExtraFields,
            conditions: $conditions,
            strengthChecker: 'true' === $this->settingsManager->getSetting('allow_strength_pass_checker', true),
            passwordRules: $this->buildPasswordRules(),
            checkPassword: 'true' === $this->settingsManager->getSetting('security.check_password', true),
            doubleValidation: 'true' === $this->settingsManager->getSetting('registration.allow_double_validation_in_registration', true),
            twoNamesHelp: 'true' === $this->settingsManager->getSetting('profile.registration_add_helptext_for_2_names', true),
        );
    }

    /**
     * Statuses a visitor may give to himself: never anything but learner or teacher (CWE-915),
     * and teacher only when teacher self-registration is allowed.
     *
     * @return list<int>
     */
    public function allowedSelfRegistrationStatuses(RegistrationRules $rules): array
    {
        return $rules->allowTeacher ? [STUDENT, COURSEMANAGER] : [STUDENT];
    }

    public function isTeacherRegistrationAllowed(): bool
    {
        $raw = $this->settingsManager->getSetting('registration.allow_registration_as_teacher', true);
        if (null === $raw || '' === (string) $raw) {
            $raw = $this->settingsManager->getSetting('allow_registration_as_teacher', true);
        }

        return \in_array((string) $raw, ['true', '1', 'yes'], true);
    }

    /**
     * Normalizes a settings value into a list of strings. Supports CSV storage, JSON arrays and
     * Sylius settings payloads (options/fields).
     *
     * @return list<string>
     */
    public function normalizeSettingList(mixed $raw): array
    {
        if (null === $raw || false === $raw) {
            return [];
        }

        if (\is_string($raw)) {
            $rawTrim = trim($raw);
            if ('' === $rawTrim || 'false' === strtolower($rawTrim)) {
                return [];
            }

            $firstChar = $rawTrim[0];
            if ('[' === $firstChar || '{' === $firstChar) {
                $decoded = json_decode($rawTrim, true);
                if (\is_array($decoded)) {
                    $raw = $decoded;
                }
            }
        }

        if (\is_array($raw)) {
            if (isset($raw['options']) && \is_array($raw['options'])) {
                $raw = $raw['options'];
            } elseif (isset($raw['fields']) && \is_array($raw['fields'])) {
                $raw = $raw['fields'];
            }

            $list = [];
            foreach ($raw as $value) {
                if (\is_string($value)) {
                    $value = trim($value);
                    if ('' !== $value) {
                        $list[] = $value;
                    }
                }
            }

            return array_values(array_unique($list));
        }

        if (\is_string($raw)) {
            $raw = str_replace(["\r\n", "\n", "\r", ';'], [',', ',', ',', ','], $raw);
            $parts = array_values(array_filter(
                array_map('trim', explode(',', $raw)),
                static fn (string $value): bool => '' !== $value && 'false' !== strtolower($value)
            ));

            return array_values(array_unique($parts));
        }

        return [];
    }

    /**
     * @return list<string> field keys; "extra_fields" may be present and the whitelist of extra fields is
     *                      exposed separately by readAllowedExtraFields()
     */
    private function readAllowedFields(): array
    {
        $default = ['official_code', 'phone', 'status', 'language', 'extra_fields', 'address'];

        $configuration = $this->settingsManager->getDecodedSetting('registration.allow_fields_inscription');
        if ('false' === $configuration || !\is_array($configuration)) {
            return $default;
        }

        $fields = $configuration['fields'] ?? [];

        return \is_array($fields) ? array_values(array_filter($fields, 'is_string')) : $this->normalizeSettingList($fields);
    }

    /**
     * @return list<string> the optional extra fields the platform allows on the registration form
     */
    private function readAllowedExtraFields(): array
    {
        $configuration = $this->settingsManager->getDecodedSetting('registration.allow_fields_inscription');
        if ('false' === $configuration || !\is_array($configuration)) {
            return [];
        }

        $extra = $configuration['extra_fields'] ?? [];

        return \is_array($extra) ? array_values(array_filter($extra, 'is_string')) : $this->normalizeSettingList($extra);
    }

    private function hasAllowedFieldsConfiguration(): bool
    {
        $configuration = $this->settingsManager->getDecodedSetting('registration.allow_fields_inscription');

        return 'false' !== $configuration && \is_array($configuration);
    }

    /**
     * @return array<string, true> normalized field key => true
     */
    private function readRequiredProfileFields(): array
    {
        $tokens = $this->normalizeSettingList($this->settingsManager->getDecodedSetting('registration.required_profile_fields'));

        $required = [];
        foreach ($tokens as $token) {
            $key = strtolower(trim($token));
            if (isset(self::PROFILE_FIELD_KEY_MAP[$key])) {
                $required[self::PROFILE_FIELD_KEY_MAP[$key]] = true;
            }
        }

        return $required;
    }

    /**
     * @return list<array{variable: string, displayText: string, textArea: string}>
     */
    private function readConditions(): array
    {
        $setting = $this->settingsManager->getDecodedSetting('profile.show_conditions_to_user');
        if (!\is_array($setting) || !isset($setting['conditions']) || !\is_array($setting['conditions'])) {
            return [];
        }

        $conditions = [];
        foreach ($setting['conditions'] as $condition) {
            if (!\is_array($condition) || empty($condition['variable'])) {
                continue;
            }
            $conditions[] = [
                'variable' => (string) $condition['variable'],
                'displayText' => (string) ($condition['display_text'] ?? ''),
                'textArea' => (string) ($condition['text_area'] ?? ''),
            ];
        }

        return $conditions;
    }

    /**
     * The conditions of profile.show_conditions_to_user are stored as hidden checkbox extra fields.
     *
     * @param list<array{variable: string, displayText: string, textArea: string}> $conditions
     */
    private function ensureConditionFields(array $conditions): void
    {
        $extraField = new ExtraField('user');
        foreach ($conditions as $condition) {
            if (false !== $extraField->get_handler_field_info_by_field_variable($condition['variable'])) {
                continue;
            }
            $extraField->save([
                'value_type' => ExtraFieldEntity::FIELD_TYPE_CHECKBOX,
                'variable' => $condition['variable'],
                'display_text' => $condition['displayText'],
                'default_value' => '',
                'visible_to_self' => 0,
                'visible_to_others' => 0,
                'changeable' => 0,
                'filter' => 0,
            ]);
        }
    }

    /**
     * @return array<string, bool> key => required
     */
    private function readExtendedProfile(): array
    {
        // The legacy page also required profile.extended_profile (Portfolio) to be on, so an administrator who listed
        // fields here and left Portfolio off saw nothing. Listing them in the registration setting is explicit enough.
        $fields = [];
        $shown = $this->normalizeSettingList($this->settingsManager->getDecodedSetting('registration.extendedprofile_registration'));
        $required = $this->normalizeSettingList($this->settingsManager->getDecodedSetting('registration.extendedprofile_registrationrequired'));
        foreach (self::EXTENDED_PROFILE_FIELDS as $key => $spellings) {
            if ([] !== array_intersect($spellings, $shown)) {
                $fields[$key] = [] !== array_intersect($spellings, $required);
            }
        }

        return $fields;
    }

    /**
     * @param list<string>                                                         $allowedFields
     * @param list<array{variable: string, displayText: string, textArea: string}> $conditions
     *
     * @return array{0: list<string>, 1: list<string>} displayed extra fields, required extra fields
     */
    private function resolveExtraFields(array $allowedFields, array $conditions): array
    {
        $requiredVariables = $this->normalizeSettingList($this->settingsManager->getDecodedSetting('registration.required_extra_fields_in_inscription'));
        $forcedVariables = array_column($conditions, 'variable');

        // Extra fields are loaded when they are enabled in allow_fields_inscription, when some are required, or
        // when conditions exist. Without allow_fields_inscription configured only required/forced ones show up.
        $allowed = $this->hasAllowedFieldsConfiguration() ? $this->readAllowedExtraFields() : [];

        $candidates = array_values(array_unique(array_map(
            'trim',
            array_merge($allowed, $requiredVariables, $forcedVariables)
        )));

        $extraField = new ExtraField('user');
        $infoByVariable = [];
        foreach ($candidates as $variable) {
            if ('' === $variable || \in_array($variable, self::EXTRA_FIELD_BLACKLIST, true)) {
                continue;
            }
            $info = $extraField->get_handler_field_info_by_field_variable($variable);
            if (false !== $info) {
                $infoByVariable[$variable] = $info;
            }
        }

        $displayed = [];
        foreach ($infoByVariable as $variable => $info) {
            $isForced = \in_array($variable, $forcedVariables, true);
            $isVisibleToSelf = 1 === (int) ($info['visible_to_self'] ?? 0);
            // Like the legacy form, a field hidden from its owner is neither shown nor required (conditions excepted).
            if (!$isForced && !$isVisibleToSelf) {
                continue;
            }
            $isRequired = \in_array($variable, $requiredVariables, true);
            // Optional fields: only when the user can see and modify them.
            $isUserEditable = $isVisibleToSelf && 1 === (int) ($info['changeable'] ?? 0);

            if ($isRequired || $isForced || $isUserEditable) {
                $displayed[] = $variable;
            }
        }

        $required = array_values(array_filter(
            array_map('trim', $requiredVariables),
            static fn (string $variable): bool => \in_array($variable, $displayed, true)
        ));

        return [$displayed, $required];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildPasswordRules(): array
    {
        if ('true' !== $this->settingsManager->getSetting('allow_strength_pass_checker', true)) {
            return [];
        }

        $min = Security::getPasswordRequirements()['min'];
        $labels = [
            'length' => ['.', 'Minimum %s characters in total'],
            'lowercase' => ['[a-z]', 'Minimum %s lowercase characters'],
            'uppercase' => ['[A-Z]', 'Minimum %s uppercase characters'],
            'numeric' => ['[0-9]', 'Minimum %s numerical (0-9) characters'],
            'specials' => ['[!"#$%&\'()*+,\-./\\\:;<=>?@[\]^_`{|}~]', 'Minimum %s special characters'],
        ];

        $rules = [];
        foreach ($labels as $key => [$pattern, $label]) {
            if (($min[$key] ?? 0) > 0) {
                $rules[] = [
                    'minChar' => (int) $min[$key],
                    'pattern' => $pattern,
                    'helpText' => \sprintf($this->translator->trans($label), (string) $min[$key]),
                ];
            }
        }

        return $rules;
    }
}
