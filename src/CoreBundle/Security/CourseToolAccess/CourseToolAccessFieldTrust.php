<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\CourseToolAccess;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/** User fields are global, so check registration/profile overrides across access URLs. */
final readonly class CourseToolAccessFieldTrust
{
    private const array OVERRIDES = ['required_extra_fields_in_inscription', 'show_conditions_to_user', 'profile_fields_visibility'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ParameterBagInterface $parameters,
    ) {}

    public function isTrusted(?ExtraField $field, array $rule): bool
    {
        if (!CourseToolAccessRules::supportsField($field, $rule)) {
            return false;
        }
        $variable = $rule['field'];
        // Use dedicated fields, never existing self-service or system-managed profile fields.
        if (!str_starts_with($variable, 'tool_access_')) {
            return false;
        }

        foreach ($this->entityManager->getRepository(SettingsCurrent::class)->findBy(['variable' => self::OVERRIDES]) as $setting) {
            if (self::containsVariable($setting->getSelectedValue(), $variable)) {
                return false;
            }
        }
        if ($this->parameters->has('settings_overrides')) {
            foreach ((array) $this->parameters->get('settings_overrides') as $urlSettings) {
                foreach ((array) $urlSettings as $key => $value) {
                    if (\in_array($key, ['registration.required_extra_fields_in_inscription', 'profile.show_conditions_to_user', 'profile.profile_fields_visibility'], true)
                        && self::containsVariable($value, $variable)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    public static function containsVariable(mixed $value, string $variable): bool
    {
        if (\is_array($value)) {
            foreach ($value as $key => $item) {
                if ((\is_string($key) && 0 === strcasecmp($variable, $key)) || self::containsVariable($item, $variable)) {
                    return true;
                }
            }

            return false;
        }

        if (!\is_string($value)) {
            return false;
        }
        if (str_contains(strtolower($value), strtolower($variable))) {
            return true;
        }
        $decoded = json_decode($value, true);

        return \is_array($decoded) && self::containsVariable($decoded, $variable);
    }
}
