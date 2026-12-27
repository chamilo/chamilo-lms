<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security;

use Security;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Validates a plain password against the platform's configured strength policy
 * (Security::getPasswordRequirements()). Shared by ChangePasswordType (self-service form)
 * and any admin-driven password write (e.g. UpdateUserPasswordAction) so the same rules
 * apply everywhere a password is set, not just in the web form.
 */
final readonly class PasswordPolicyValidator
{
    public function __construct(
        private TranslatorInterface $translator
    ) {}

    /**
     * @return string[] translated violation messages; empty when the password satisfies the policy
     */
    public function validate(string $password): array
    {
        $errors = [];
        $req = Security::getPasswordRequirements()['min'];

        $len = \strlen($password);
        $lower = preg_match_all('/[a-z]/', $password);
        $upper = preg_match_all('/[A-Z]/', $password);
        $digits = preg_match_all('/\d/', $password);
        $specials = preg_match_all('/[^a-zA-Z0-9]/', $password);

        if ($len < $req['length']) {
            $errors[] = $this->translator->trans('Password must be at least %length% characters long.', ['%length%' => $req['length']]);
        }
        if ($req['lowercase'] > 0 && $lower < $req['lowercase']) {
            $errors[] = $this->translator->trans('Password must contain at least %count% lowercase characters.', ['%count%' => $req['lowercase']]);
        }
        if ($req['uppercase'] > 0 && $upper < $req['uppercase']) {
            $errors[] = $this->translator->trans('Password must contain at least %count% uppercase characters.', ['%count%' => $req['uppercase']]);
        }
        if ($req['numeric'] > 0 && $digits < $req['numeric']) {
            $errors[] = $this->translator->trans('Password must contain at least %count% numerical (0-9) characters.', ['%count%' => $req['numeric']]);
        }
        if ($req['specials'] > 0 && $specials < $req['specials']) {
            $errors[] = $this->translator->trans('Password must contain at least %count% special characters.', ['%count%' => $req['specials']]);
        }

        return $errors;
    }

    public function isValid(string $password): bool
    {
        return [] === $this->validate($password);
    }

    /**
     * A random password that satisfies the policy, of 16 characters at least.
     */
    public function generate(): string
    {
        $requirements = Security::getPasswordRequirements()['min'];

        $lowercaseCharacters = 'abcdefghijkmnopqrstuvwxyz';
        $uppercaseCharacters = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $digitCharacters = '23456789';
        $specialCharacters = '!@#$%&*-_?';
        $allCharacters = $lowercaseCharacters.$uppercaseCharacters.$digitCharacters.$specialCharacters;

        $characters = [];

        $this->addRequiredCharacters(
            $characters,
            $lowercaseCharacters,
            max(1, (int) $requirements['lowercase'])
        );
        $this->addRequiredCharacters(
            $characters,
            $uppercaseCharacters,
            max(1, (int) $requirements['uppercase'])
        );
        $this->addRequiredCharacters(
            $characters,
            $digitCharacters,
            max(1, (int) $requirements['numeric'])
        );
        $this->addRequiredCharacters(
            $characters,
            $specialCharacters,
            max(1, (int) $requirements['specials'])
        );

        $minimumLength = max(16, (int) $requirements['length'], \count($characters));

        while (\count($characters) < $minimumLength) {
            $characters[] = $this->pickRandomCharacter($allCharacters);
        }

        for ($i = \count($characters) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$characters[$i], $characters[$j]] = [$characters[$j], $characters[$i]];
        }

        return implode('', $characters);
    }

    /**
     * @param string[] $characters
     */
    private function addRequiredCharacters(array &$characters, string $source, int $amount): void
    {
        for ($i = 0; $i < $amount; $i++) {
            $characters[] = $this->pickRandomCharacter($source);
        }
    }

    private function pickRandomCharacter(string $characters): string
    {
        return $characters[random_int(0, \strlen($characters) - 1)];
    }
}
