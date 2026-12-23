<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Exception;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Login with valid credentials, rejected by prevent_multiple_simultaneous_login.
 */
final class ActiveSessionException extends AuthenticationException
{
    public function getMessageKey(): string
    {
        return 'This user already has an active session.';
    }
}
