<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authenticator;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\LoginRedirectResolver;
use Exception;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

class LoginTokenAuthenticator extends AbstractAuthenticator
{
    public const string SOURCE = 'login_token_check';

    public function __construct(
        protected readonly UserRepository $userRepository,
        protected readonly RouterInterface $router,
        protected readonly JWTTokenManagerInterface $jwtManager,
        protected readonly LoginRedirectResolver $loginRedirectResolver,
    ) {}

    public function supports(Request $request): ?bool
    {
        return 'login_token_check' === $request->attributes->get('_route')
            && $request->headers->has('Authorization');
    }

    public function authenticate(Request $request): Passport
    {
        $authHeader = $request->headers->get('Authorization');

        if (!$authHeader || !str_starts_with($authHeader, 'Bearer ')) {
            throw new AuthenticationException('Missing token.');
        }

        $jwt = substr($authHeader, 7);

        try {
            $payload = $this->jwtManager->parse($jwt);
            $username = $payload['username'] ?? $payload['sub'] ?? null;

            if (!$username) {
                throw new AuthenticationException('Token does not contain a username.');
            }
        } catch (Exception $e) {
            throw new AuthenticationException('Invalid JWT token: '.$e->getMessage());
        }

        $passport = new SelfValidatingPassport(
            new UserBadge(
                $username,
                function (string $username): ?User {
                    $user = $this->userRepository->findOneBy(['username' => $username]);
                    if ($user instanceof User && $user->mustChangePassword()) {
                        throw new AuthenticationException('Password change required.');
                    }

                    return $user;
                }
            )
        );
        $passport->setAttribute('source', self::SOURCE);

        return $passport;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // Returning a response stops the authenticator chain: otherwise the firewall's JWT
        // authenticator would also handle this bearer token and re-check the user's auth
        // source without the login-token exemption (see UserAuthSourceListener).
        $user = $token->getUser();

        // The login-only URL sends the user to this portal: tell it where to land, from this portal's own
        // settings (registration.redirect_after_login, workflows.go_to_course_after_login), as a direct login does.
        return new JsonResponse([
            'afterLogin' => $user instanceof User ? $this->loginRedirectResolver->resolve($user) : null,
        ]);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $message = strtr($exception->getMessage(), $exception->getMessageData());

        return new Response($message, Response::HTTP_FORBIDDEN);
    }
}
