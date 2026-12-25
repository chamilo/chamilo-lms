<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\User;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * New data of an account. All of it is saved, except what is null in the password and in the authentication sources.
 */
#[Exclude]
final readonly class UserChanges
{
    /**
     * @param string                  $locale         isocode; the one of the platform when it is not available
     * @param string|null             $expirationDate in the time zone of the current user; null to never expire
     * @param string|null             $password       null to keep the current one
     * @param array<int, string>|null $authSources    how the user logs in on the current URL; null to keep the current ones
     * @param bool                    $isTemporary    true when somebody else chose the password: the platform may ask the
     *                                                user to change it
     * @param array<string, mixed>    $extraFields    values of the extra fields, by their variable
     * @param bool                    $sendMail       true to send the login data to the user
     * @param int                     $senderId       user who gets the delivery errors of that e-mail
     * @param array<string, string>   $mailTemplates  ids of the templates to use in place of the default ones, by type
     */
    public function __construct(
        public string $firstname,
        public string $lastname,
        public string $username,
        public string $email,
        public int $status,
        public int $active,
        public string $locale,
        public ?string $officialCode = null,
        public ?string $phone = null,
        public ?string $address = null,
        public ?string $expirationDate = null,
        public int $hrDeptId = 0,
        public ?string $password = null,
        public ?array $authSources = null,
        public bool $isTemporary = false,
        public array $extraFields = [],
        public bool $sendMail = false,
        public int $senderId = 0,
        public array $mailTemplates = [],
    ) {}
}
