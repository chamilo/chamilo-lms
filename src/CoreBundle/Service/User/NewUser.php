<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\User;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use DateTime;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The account to create.
 */
#[Exclude]
final readonly class NewUser
{
    /**
     * @param string                $password       may be empty for an account that does not log in with a password of
     *                                              the platform
     * @param int                   $status         one of the statuses of the users, STUDENT...
     * @param string                $locale         isocode; the one of the platform when it is not available
     * @param array<int, string>    $authSources    how the user logs in on the current URL
     * @param string|null           $expirationDate in the time zone of the current user
     * @param int                   $creatorId      0 for the current user
     * @param bool                  $isTemporary    true when somebody else chose the password: the platform may ask the
     *                                              user to change it
     * @param array<string, mixed>  $extraFields    values of the extra fields, by "extra_" and their variable
     * @param bool                  $sendMail       true to send the login data to the user
     * @param bool                  $notifyAdmins   true to tell all the administrators, only with $sendMail
     * @param array<string, string> $mailTemplates  ids of the templates to use in place of the default ones, by type
     * @param string                $redirectUrl    page the user is sent to after his login
     */
    public function __construct(
        public string $firstname,
        public string $lastname,
        public string $username,
        public string $email,
        public string $password,
        public int $status = STUDENT,
        public ?string $officialCode = '',
        public ?string $phone = '',
        public ?string $address = '',
        public string $locale = '',
        public array $authSources = [UserAuthSource::PLATFORM],
        public ?string $expirationDate = null,
        public int $active = User::ACTIVE,
        public int $hrDeptId = 0,
        public ?DateTime $dateOfBirth = null,
        public int $creatorId = 0,
        public bool $isAdmin = false,
        public bool $isTemporary = false,
        public array $extraFields = [],
        public bool $sendMail = false,
        public bool $notifyAdmins = false,
        public array $mailTemplates = [],
        public string $redirectUrl = '',
    ) {}
}
