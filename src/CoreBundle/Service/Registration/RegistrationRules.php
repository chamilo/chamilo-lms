<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Registration;

/**
 * The effective rules of the public registration form, computed once from the platform settings.
 * The data endpoint sends them to the Vue form and the submit endpoint enforces the very same object,
 * so what is displayed and what is accepted can never diverge.
 */
final readonly class RegistrationRules
{
    /**
     * @param array<string, bool>        $extendedProfile     field key (competences, diplomas, teach, openarea) => required
     * @param list<string>               $extraFieldVariables extra fields displayed (and accepted), in display order
     * @param list<string>               $requiredExtraFields extra fields that must be filled
     * @param list<array<string, mixed>> $conditions          profile.show_conditions_to_user entries
     * @param list<array<string, mixed>> $passwordRules       strength meter rules (allow_strength_pass_checker)
     */
    public function __construct(
        public bool $allowTeacher,
        public bool $loginIsEmail,
        public bool $emailRequired,
        public bool $firstnameRequired,
        public bool $westernNameOrder,
        public bool $phoneVisible,
        public bool $phoneRequired,
        public bool $languageVisible,
        public bool $languageRequired,
        public bool $officialCodeVisible,
        public bool $officialCodeRequired,
        public bool $dateOfBirthVisible,
        public bool $addressVisible,
        public array $extendedProfile,
        public array $extraFieldVariables,
        public array $requiredExtraFields,
        public array $conditions,
        public bool $strengthChecker,
        public array $passwordRules,
        public bool $checkPassword,
        public bool $doubleValidation,
        public bool $twoNamesHelp,
    ) {}
}
