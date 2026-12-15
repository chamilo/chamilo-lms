<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\LogoutUrlHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\TemporaryPasswordPolicy;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

final readonly class TemporaryPasswordGuardSubscriber implements EventSubscriberInterface
{
    public const string BLOCKED_HEADER = 'X-Chamilo-Temporary-Password-Blocked';

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private TemporaryPasswordPolicy $policy,
        private UrlGeneratorInterface $router,
        private UserRepository $users,
        private LogoutUrlHelper $logoutUrl,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 6]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $token = $this->tokenStorage->getToken();
        if ($token instanceof SwitchUserToken) {
            $original = $token->getOriginalToken();
            $actor = $original->getUser();
            if ($actor instanceof User && $actor->getId()) {
                $actor = $this->users->find($actor->getId());
                if ($actor instanceof User) {
                    $original->setUser($actor);
                }
            }
            if (!$actor instanceof User) {
                $this->tokenStorage->setToken(null);
                $response = new RedirectResponse($this->logoutUrl->getPath(), 303);
                $response->headers->set(self::BLOCKED_HEADER, '1');
                $event->setResponse($response);

                return;
            }
            if ($actor->mustChangePassword()) {
                $this->tokenStorage->setToken($original);
                $token = $original;
            }
        }
        $user = $token?->getUser();
        if (!$user instanceof User || !$user->mustChangePassword()) {
            return;
        }
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        $legacy = $request->request->getBoolean('load_legacy');
        $expired = $this->policy->isExpired($user);
        // Empty forwarded headers do not authenticate an API client.
        $hasCredentialHeader = '' !== trim((string) $request->headers->get('Authorization', ''))
            || '' !== trim((string) $request->headers->get('X-Chamilo-Api-Key', ''));
        // Only allow the exact interactive form and the existing authentication controller.
        // Never allow a bearer token to use the password-change interstitial.
        if (!$legacy && !$hasCredentialHeader) {
            if ('logout' === $route || 'login_json' === $route || 'login_2fa' === $route) {
                return;
            }
            if (!$expired && 'chamilo_core_account_change_password' === $route) {
                return;
            }
            // Public theme files and the restricted platform bootstrap are needed by the form.
            // Match resolved routes and read methods, never a URL prefix or an admin theme action.
            if (!$expired && \in_array($request->getMethod(), ['GET', 'HEAD'], true)
                && \in_array($route, ['theme_asset', 'theme_logo', 'platform_config_list'], true)
            ) {
                return;
            }
        }

        if ($hasCredentialHeader || $request->isXmlHttpRequest()
            || str_starts_with($request->getPathInfo(), '/api/') || '/mcp' === $request->getPathInfo()
            || 'json' === $request->getRequestFormat() || 'json' === $request->getPreferredFormat()) {
            $response = new JsonResponse(['error' => $expired ? 'temporary_password_expired' : 'password_change_required'], 403);
        } else {
            $response = new RedirectResponse($expired ? $this->logoutUrl->getPath() : $this->router->generate('chamilo_core_account_change_password'), 303);
        }
        $response->headers->set(self::BLOCKED_HEADER, '1');
        $response->headers->set('Cache-Control', 'private, no-store');
        $event->setResponse($response);
    }
}
