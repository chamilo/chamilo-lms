<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security;

use Chamilo\CoreBundle\Exception\ActiveSessionException;
use Chamilo\CoreBundle\Helpers\ForcedLoginRedirectHelper;
use Chamilo\CoreBundle\Helpers\RequestExpectsJsonHelper;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class AuthenticationEntryPoint implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ForcedLoginRedirectHelper $forcedLoginRedirectHelper,
        private readonly TranslatorInterface $translator,
    ) {}

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        $hasActiveSession = $authException instanceof ActiveSessionException;

        // Symfony's own text ("Full authentication is required...") has no translation anywhere.
        // The visitor is not logged in, so the request locale is the one LocaleSubscriber chose
        // for anonymous visitors: the platform language, or the browser's when allowed.
        $message = $this->translator->trans(
            $hasActiveSession ? $authException->getMessageKey() : 'Please try to login again using the form below'
        );

        // XHR/JSON consumers get a status code they can act on. Redirecting them
        // would answer 200 with the login page, which they cannot tell apart from
        // a valid payload: that is why an expired session used to go unnoticed on
        // /check-session and /session/*. No flash is queued here either, since
        // nothing consumes it in this branch and it would surface later, out of
        // context, on the next HTML navigation.
        if (RequestExpectsJsonHelper::expectsJson($request)) {
            return new JsonResponse(['error' => $message], Response::HTTP_UNAUTHORIZED);
        }

        // A provider with force_redirect owns the sign-in, so the visitor goes straight
        // there. No flash either: the next page belongs to the provider. Not after a login that
        // another active session blocked: the provider would repeat it, in a loop.
        $forcedRedirectUrl = $hasActiveSession ? null : $this->forcedLoginRedirectHelper->resolveRedirectUrl($request);

        if (null !== $forcedRedirectUrl) {
            return new RedirectResponse($forcedRedirectUrl);
        }

        $session = $request->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $message);
        }

        return new RedirectResponse($this->urlGenerator->generate(
            'login',
            $hasActiveSession ? [ForcedLoginRedirectHelper::ESCAPE_PARAMETER => 1] : []
        ));
    }
}
