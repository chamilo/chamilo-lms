<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Builds the logout URL carrying the CSRF token the logout firewall requires.
 */
final readonly class LogoutUrlHelper
{
    public const string TOKEN_ID = 'logout';

    public function __construct(
        private UrlGeneratorInterface $router,
        private CsrfTokenManagerInterface $csrfTokenManager,
    ) {}

    public function getPath(): string
    {
        return $this->router->generate('logout', [
            '_csrf_token' => $this->csrfTokenManager->getToken(self::TOKEN_ID)->getValue(),
        ]);
    }
}
