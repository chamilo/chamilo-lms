<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\DataFixtures\LanguageFixtures;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\RequestStack;

class NameConventionHelper
{
    protected RequestStack $requestStack;
    private ParameterBagInterface $parameterBag;

    /**
     * @var array<string, array{format: string, sort_by_first_name: bool}>|null
     */
    private static ?array $languageConventions = null;

    public function __construct(
        RequestStack $requestStack,
        ParameterBagInterface $parameterBag,
        private readonly SettingsManager $settingsManager,
    ) {
        $this->requestStack = $requestStack;
        $this->parameterBag = $parameterBag;
    }

    public function getPersonName(User $user): string
    {
        $format = $this->getFormat()['format'];

        $personName = self::cleanPersonName(str_replace(
            ['title ', 'first_name', 'last_name'],
            ['', (string) $user->getFirstname(), (string) $user->getLastname()],
            $format
        ));

        $user->setFullName($personName);

        return $personName;
    }

    /**
     * Name of a user as the legacy pages show it: in the order set for the language in LanguageFixtures.
     *
     * Not the same as getPersonName(), whose own list gives another order in some languages: "Paz, Ana"
     * there and "Ana Paz" here in Spanish.
     *
     * @param bool $withUsername add "(username)", unless profile.hide_username_with_complete_name hides it
     */
    public function getCompleteName(User $user, bool $withUsername = false): string
    {
        $name = self::formatName($user->getFirstname(), $user->getLastname(), $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en_US');

        if ($withUsername && 'false' === $this->settingsManager->getSetting('profile.hide_username_with_complete_name', true)) {
            return $name.' ('.$user->getUsername().')';
        }

        return $name;
    }

    /**
     * A first name and a last name in the order of a language, the one of the request by default.
     */
    public static function formatName(?string $firstName, ?string $lastName, ?string $isocode = null): string
    {
        return self::cleanPersonName(str_replace(
            ['%f', '%F', '%l', '%L', '%t', '%T'],
            [
                (string) $firstName,
                mb_strtoupper((string) $firstName),
                (string) $lastName,
                mb_strtoupper((string) $lastName),
                '',
                '',
            ],
            self::getLanguageConvention($isocode ?? LanguageHelper::getRequestLocale())['format']
        ));
    }

    /**
     * Whether getCompleteName() puts the first name before the last name in the current language.
     */
    public function isFirstNameFirst(): bool
    {
        $format = strtolower(self::getLanguageConvention($this->requestStack->getCurrentRequest()?->getLocale() ?? 'en_US')['format']);

        return strpos($format, '%f') <= strpos($format, '%l');
    }

    /**
     * Whether the lists of users are sorted by first name in the current language.
     */
    public function isSortedByFirstName(): bool
    {
        return self::getLanguageConvention($this->requestStack->getCurrentRequest()?->getLocale() ?? 'en_US')['sort_by_first_name'];
    }

    /**
     * Order of the names in a language: the exact isocode first, then the language part alone, or its first
     * regional variant. An unknown language puts the first name first.
     *
     * @return array{format: string, sort_by_first_name: bool} the format uses %t, %f and %l
     */
    public static function getLanguageConvention(string $isocode): array
    {
        if (null === self::$languageConventions) {
            self::$languageConventions = [];
            foreach (LanguageFixtures::getLanguages() as $language) {
                $format = str_replace(['FIRST_NAME', 'LAST_NAME', 'TITLE'], ['%F', '%L', '%T'], (string) $language['format']);
                $format = str_ireplace(['first_name', 'last_name', 'title'], ['%f', '%l', '%t'], $format);
                $format = self::cleanPersonName(str_replace('%', ' %', $format));
                self::$languageConventions[$language['isocode']] = [
                    'format' => false === stripos($format, '%f') || false === stripos($format, '%l') ? '%t %f %l' : $format,
                    'sort_by_first_name' => 'last_name' !== strtolower((string) $language['sort_by']),
                ];
            }
        }

        $requested = str_replace('-', '_', $isocode);
        if (isset(self::$languageConventions[$requested])) {
            return self::$languageConventions[$requested];
        }

        if ('' !== $requested) {
            $base = strtolower(explode('_', $requested)[0]);
            if (isset(self::$languageConventions[$base])) {
                return self::$languageConventions[$base];
            }
            foreach (self::$languageConventions as $code => $convention) {
                if (str_starts_with((string) $code, $base.'_')) {
                    return $convention;
                }
            }
        }

        return ['format' => '%t %f %l', 'sort_by_first_name' => true];
    }

    /**
     * Tidies a name built from a format whose parts can be empty (no title, no first name...): collapses the
     * spaces, merges the commas left between empty parts and drops the ones left at either end, so
     * "Doe, " becomes "Doe" and " , John" becomes "John".
     */
    public static function cleanPersonName(string $personName): string
    {
        // Unicode-aware when the name is valid UTF-8, byte-wise otherwise, so a badly encoded name is never blanked.
        $u = mb_check_encoding($personName, 'UTF-8') ? 'u' : '';
        $personName = (string) preg_replace('/\s+/'.$u, ' ', $personName);
        $personName = (string) preg_replace('/\s*,[\s,]*/'.$u, ', ', $personName);

        return (string) preg_replace('/^[\s,]+|[\s,]+$/'.$u, '', $personName);
    }

    public function getFormat(): array
    {
        $locale = $this->requestStack->getCurrentRequest()?->getLocale() ?? (string) $this->parameterBag->get('locale');

        $format = $this->getDefaultList()[$locale] ?? null;
        if (null === $format) {
            // English as default
            $format = $this->getDefaultList()['en'];
        }

        return $format;
    }

    public function getSortBy(): string
    {
        return $this->getFormat()['sort_by'];
    }

    public function getDefaultList(): array
    {
        return [
            'ast_ES' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'bs' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'pt_BR' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            // 'breton' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'bg' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'ca_ES' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'hr' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'cs' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'da' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'fa_AF' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'nl' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'en' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'eo' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'et' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'eu_ES' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            // basque
            'fi' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'fr' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            // 'frisian' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'fur_IT' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'gl_ES' => [
                'format' => 'title last_name first_name',
                'sort_by' => 'last_name',
            ],
            'ka' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'de' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'el' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            // 'hawaiian' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'he' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'hi' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'hu' => [
                'format' => 'title last_name first_name',
                'sort_by' => 'last_name',
            ],
            // Eastern order
            // 'icelandic' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'id' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            // 'irish' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'it' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'ja' => [
                'format' => 'title last_name first_name',
                'sort_by' => 'last_name',
            ],
            // Eastern order
            'ko' => [
                'format' => 'title last_name first_name',
                'sort_by' => 'last_name',
            ],
            // Eastern order
            // 'latin' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'lv' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'lt' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'mk' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'ms' => [
                'format' => 'title last_name first_name',
                'sort_by' => 'last_name',
            ],
            // Eastern order
            // 'manx' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            // 'marathi' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            // 'middle_frisian' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            // 'mingo' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            // 'nepali' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'nn' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'oc_FR' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'ps' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'fa' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'pl' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'pt' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'qu' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'ro' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            // 'rumantsch' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'ru' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            // 'sanskrit' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'sr' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            // 'serbian_cyrillic' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'zh_CN' => [
                'format' => 'title last_name first_name',
                'sort_by' => 'last_name',
            ],
            // Eastern order
            'sk' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'sl' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'es' => [
                'format' => 'title last_name, first_name',
                'sort_by' => 'last_name',
            ],
            'sw' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'sv' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'tl' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            // 'tamil' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'th' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'zh_TW' => [
                'format' => 'title last_name first_name',
                'sort_by' => 'last_name',
            ],
            // Eastern order
            'tr' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'uk' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
            'vi' => [
                'format' => 'title last_name first_name',
                'sort_by' => 'last_name',
            ],
            // Eastern order
            // 'welsh' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            // 'yiddish' => ['format' => 'title first_name last_name', 'sort_by' => 'first_name'],
            'yo' => [
                'format' => 'title first_name last_name',
                'sort_by' => 'first_name',
            ],
        ];
    }
}
