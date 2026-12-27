<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventListener;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

/**
 * Asks the user to confirm a sign-out that another site started.
 *
 * The sign-out is a link, so CsrfProtectionListener skips it. The user may also come here from another site for a
 * good reason (a single sign-on portal), so the request gets a page with a button instead of an error.
 */
final readonly class LogoutConfirmationListener
{
    public function __construct(
        private CsrfTokenManagerInterface $csrfTokenManager,
        private Environment $twig,
    ) {}

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest()
            || !$request->isMethodSafe()
            || '/logout' !== $request->getPathInfo()
            || !$request->hasPreviousSession()
        ) {
            return;
        }

        // "none" is an address that the user typed or a bookmark.
        if ('none' === $request->headers->get('Sec-Fetch-Site')
            || $this->csrfTokenManager->isTokenValid(new CsrfToken('logout', CsrfProtectionListener::ORIGIN_CHECK_TOKEN))
        ) {
            return;
        }

        $event->setResponse(new Response(
            $this->twig->render('@ChamiloCore/Security/logout_confirmation.html.twig'),
            Response::HTTP_FORBIDDEN,
            ['Cache-Control' => 'private, no-store']
        ));
    }
}
