<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\LogoutUrlHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorAudit;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorPolicy;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Authentication\Token\JWTUserToken;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Authenticator\Token\JWTPostAuthenticationToken;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

final class TwoFactorEnforcementSubscriber implements EventSubscriberInterface
{
    public const string BLOCKED_HEADER = 'X-Chamilo-Two-Factor-Blocked';

    public function __construct(
        private readonly TwoFactorPolicy $policy,
        private readonly TokenStorageInterface $tokens,
        private readonly UrlGeneratorInterface $router,
        private readonly TwoFactorAudit $audit,
        private readonly UserRepository $users,
        private readonly LogoutUrlHelper $logoutUrl,
    ) {}

    public static function getSubscribedEvents(): array
    {
        // The second pass covers the legacy remember-me subscriber, which runs at -10.
        return [KernelEvents::REQUEST => [['onRequest', 5], ['onRequest', -11]]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $event->hasResponse()) {
            return;
        }
        $token = $this->tokens->getToken();
        $user = $token?->getUser();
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
                $this->tokens->setToken(null);
                $response = new RedirectResponse($this->logoutUrl->getPath(), 303);
                $response->headers->set(self::BLOCKED_HEADER, '1');
                $event->setResponse($response);

                return;
            }
            if (!$this->policy->restricted($actor, $original)) {
                return;
            }
            // The actor, not the impersonated user's role, must pass the interstitial.
            $this->tokens->setToken($original);
            $token = $original;
            $user = $actor;
        }
        if (!$user instanceof User || $user->mustChangePassword()) {
            // The temporary-password guard owns the first mandatory step.
            return;
        }
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        $legacy = $request->request->getBoolean('load_legacy');
        // Apache/PHP-FPM may forward an empty Authorization header for a browser session.
        $bearer = '' !== trim((string) $request->headers->get('Authorization', ''))
            || '' !== trim((string) $request->headers->get('X-Chamilo-Api-Key', ''))
            || $token instanceof JWTPostAuthenticationToken || $token instanceof JWTUserToken;
        if (!$legacy && !$bearer && \in_array($route, ['logout', 'login_json', 'login_ldap_check', 'login_2fa'], true)) {
            return;
        }
        if (!$this->policy->required($user, $bearer ? null : $token)) {
            return;
        }
        if ($bearer) {
            // Only explicitly authenticated opaque credentials can be used after enrolment.
            // JWTs do not yet carry a verified MFA claim; fail closed.
            $opaque = true === $request->attributes->get('_chamilo_external_api_key_authenticated')
                || \in_array($request->attributes->get('_chamilo_mcp_auth_source'), ['api_key', 'oauth'], true);
            if ($opaque && $this->policy->enrolled($user)) {
                return;
            }
        } elseif ('login_token_request' !== $route && ($this->policy->verified($user, $token) || $this->policy->postponed($user, $token))) {
            return;
        } elseif (!$legacy && 'login_token_request' !== $route) {
            if (\in_array($route, ['account_two_factor_setup', 'account_two_factor_verify'], true)) {
                return;
            }
            if (\in_array($request->getMethod(), ['GET', 'HEAD'], true) && \in_array($route, ['theme_asset', 'theme_logo', 'platform_config_list'], true)) {
                return;
            }
        }
        $json = $bearer || $request->isXmlHttpRequest() || str_starts_with($request->getPathInfo(), '/api') || '/mcp' === $request->getPathInfo()
            || 'login_token_request' === $route || 'json' === $request->getPreferredFormat() || 'json' === $request->getRequestFormat();
        $this->audit->throttled('user_2fa_access_blocked', (int) $user->getId(), ['surface' => $legacy ? 'legacy' : ($json ? 'api' : 'web')]);
        if ($bearer) {
            // A blocked API credential must not leave an authenticated main-firewall session behind.
            $this->tokens->setToken(null);
            if ($request->hasSession()) {
                $request->getSession()->remove('_security_main');
            }
        }
        $payload = ['error' => 'two_factor_required'];
        if ('/mcp' === $request->getPathInfo()) {
            $message = json_decode($request->getContent(), true);
            $id = \is_array($message) ? ($message['id'] ?? null) : null;
            $payload = ['jsonrpc' => '2.0', 'id' => \is_string($id) || \is_int($id) ? $id : null, 'error' => ['code' => -32001, 'message' => 'Two-factor authentication is required.', 'data' => ['error' => 'two_factor_required']]];
        }
        $response = $json
            ? new JsonResponse($payload, 403)
            : new RedirectResponse($this->router->generate($this->policy->enrolled($user) ? 'account_two_factor_verify' : 'account_two_factor_setup'), 303);
        $response->headers->set(self::BLOCKED_HEADER, '1');
        $response->headers->set('Cache-Control', 'private, no-store');
        $event->setResponse($response);
    }
}
