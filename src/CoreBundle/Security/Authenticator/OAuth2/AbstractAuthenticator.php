<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\Authenticator\OAuth2;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\FederatedIdentityHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use KnpU\OAuth2ClientBundle\Security\Authenticator\OAuth2Authenticator;
use League\OAuth2\Client\Token\AccessToken;
use LogicException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\BadgeInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Contracts\Service\Attribute\Required;

abstract class AbstractAuthenticator extends OAuth2Authenticator implements AuthenticationEntryPointInterface
{
    /**
     * Session key holding a login that still has to pass the TOTP step.
     *
     * @see \Chamilo\CoreBundle\Controller\SecurityController::loginTwoFactor()
     */
    public const PENDING_2FA_SESSION_KEY = '_chamilo_oauth2_pending_2fa';

    /**
     * Seconds the user has to enter the TOTP code after the provider sent them back.
     */
    public const PENDING_2FA_LIFETIME = 300;

    protected string $providerName = '';

    protected OAuth2ClientInterface $client;

    protected FederatedIdentityHelper $federatedIdentityHelper;

    private ?SettingsManager $settingsManager = null;

    private ?TokenStorageInterface $tokenStorage = null;

    public function __construct(
        protected readonly ClientRegistry $clientRegistry,
        protected readonly RouterInterface $router,
        protected readonly UserRepository $userRepository,
        protected readonly AuthenticationConfigHelper $authenticationConfigHelper,
        protected readonly AccessUrlHelper $accessUrlHelper,
        protected readonly EntityManagerInterface $entityManager,
    ) {
        $this->client = $this->clientRegistry->getClient($this->providerName);
    }

    #[Required]
    public function setFederatedIdentityHelper(FederatedIdentityHelper $federatedIdentityHelper): void
    {
        $this->federatedIdentityHelper = $federatedIdentityHelper;
    }

    #[Required]
    public function setTwoFactorServices(SettingsManager $settingsManager, TokenStorageInterface $tokenStorage): void
    {
        $this->settingsManager = $settingsManager;
        $this->tokenStorage = $tokenStorage;
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        $targetUrl = $this->router->generate('login');

        return new RedirectResponse($targetUrl);
    }

    abstract public function supports(Request $request): ?bool;

    public function authenticate(Request $request): Passport
    {
        $accessToken = $this->fetchAccessToken($this->client);

        $user = $this->userLoader($accessToken);

        $passport = new SelfValidatingPassport(
            new UserBadge(
                $user->getUserIdentifier()
            ),
        );

        if ($customBadge = $this->getCustomBadge()) {
            $passport->addBadge($customBadge);
        }

        return $passport;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        $targetUrl = $this->router->generate('index');

        $user = $token->getUser();
        if ($user instanceof User && $this->requiresTotpStep($user)) {
            // The provider vouches for the identity only: users who turned on 2FA must
            // still enter their TOTP code. Until then the session stays anonymous.
            if (null === $this->tokenStorage) {
                throw new LogicException('The token storage is required to hold the login until the TOTP step.');
            }

            $this->tokenStorage->setToken(null);

            if ($request->hasSession()) {
                $request->getSession()->set(self::PENDING_2FA_SESSION_KEY, [
                    'user_id' => $user->getId(),
                    'expires_at' => time() + self::PENDING_2FA_LIFETIME,
                    'attempts' => 0,
                ]);
                $targetUrl = $this->router->generate('login_2fa');
            } else {
                $targetUrl = $this->router->generate('login');
            }
        }

        return new RedirectResponse($targetUrl);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $message = strtr($exception->getMessageKey(), $exception->getMessageData());

        if ($request->hasSession()) {
            $request->getSession()->getFlashBag()->add('error', $message);
        }

        return new RedirectResponse($this->router->generate('index'));
    }

    private function requiresTotpStep(User $user): bool
    {
        if (!$user->getMfaEnabled()) {
            return false;
        }

        // Without the settings, fail closed.
        return null === $this->settingsManager
            || 'true' === $this->settingsManager->getSetting('security.2fa_enable', true);
    }

    /**
     * Find or create and save the new user.
     */
    abstract protected function userLoader(AccessToken $accessToken): User;

    abstract protected function getCustomBadge(): ?BadgeInterface;
}
