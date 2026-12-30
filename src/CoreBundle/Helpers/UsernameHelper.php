<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use URLify;

/**
 * Rules of the usernames: allowed characters, length, and names built from a first and a last name.
 */
final class UsernameHelper
{
    private const string NOT_ALLOWED = '/[^0-9A-Za-z_\.@\$-]/';
    private const string NOT_ALLOWED_IN_EMAIL = '/[^0-9A-Za-z_\.@]/';

    public function __construct(
        private readonly SettingsManager $settingsManager,
        private readonly UserRepository $userRepository,
    ) {}

    public function isValid(string $username): bool
    {
        // "0" is refused too, as it always was.
        return !empty($username) && $username === $this->purify($username);
    }

    /**
     * Removes every character a username cannot hold and cuts it to its maximum length.
     */
    public function purify(string $username): string
    {
        $loginIsEmail = 'true' === $this->settingsManager->getSetting('profile.login_is_email', true);
        $username = (string) preg_replace($loginIsEmail ? self::NOT_ALLOWED_IN_EMAIL : self::NOT_ALLOWED, '', $username);
        $username = URLify::transliterate(substr($username, 0, User::USERNAME_MAX_LENGTH));

        // transliterate() turns "@" into " (at) ".
        return str_replace(' (at) ', '@', $username);
    }

    /**
     * Removes only the white space and cuts the username to its maximum length.
     */
    public static function removeSpaces(string $username): string
    {
        return substr((string) preg_replace('/\s/', '', $username), 0, User::USERNAME_MAX_LENGTH);
    }

    /**
     * First letter of the first name and first word of the last name, "" when both are empty.
     */
    public static function createFromName(string $firstname, string $lastname): string
    {
        if (empty($firstname) && empty($lastname)) {
            return '';
        }

        $initial = substr((string) preg_replace(self::NOT_ALLOWED, '', $firstname), 0, 1);
        $username = $initial.preg_replace(self::NOT_ALLOWED, '', explode(' ', $lastname, 2)[0]);
        if (empty($username)) {
            $username = 'user';
        }

        return strtolower(substr(URLify::transliterate($username), 0, User::USERNAME_MAX_LENGTH - 3));
    }

    /**
     * Same as createFromName(), with a number at the end when the username is taken.
     */
    public function createUniqueFromName(string $firstname, string $lastname): string
    {
        $username = $candidate = self::createFromName($firstname, $lastname);
        for ($i = 2; !$this->userRepository->isUsernameAvailable($candidate); $i++) {
            $candidate = substr($username, 0, User::USERNAME_MAX_LENGTH - \strlen((string) $i)).$i;
        }

        return URLify::transliterate($candidate);
    }
}
