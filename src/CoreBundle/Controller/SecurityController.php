<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Legal;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\ValidationToken;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\ChamiloHelper;
use Chamilo\CoreBundle\Helpers\LogoutUrlHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Helpers\ValidationTokenHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\TrackELoginRecordRepository;
use Chamilo\CoreBundle\Repository\TrackELoginRepository;
use Chamilo\CoreBundle\Repository\TrackEOnlineRepository;
use Chamilo\CoreBundle\Repository\ValidationTokenRepository;
use Chamilo\CoreBundle\Security\Authenticator\Ldap\LdapAuthenticator;
use Chamilo\CoreBundle\Security\Authenticator\LoginTokenAuthenticator;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\AbstractAuthenticator as OAuth2Authenticator;
use Chamilo\CoreBundle\Security\LoginRedirectResolver;
use Chamilo\CoreBundle\Security\RememberMeLifetime;
use Chamilo\CoreBundle\Security\TemporaryPasswordPolicy;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorCredentials;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorPolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use const FILTER_VALIDATE_BOOLEAN;
use const JSON_THROW_ON_ERROR;

class SecurityController extends AbstractController
{
    private const int SESSION_EXPIRATION_WARNING_SECONDS = 180;
    private const string SESSION_KEEP_ALIVE_KEY = '_session_keep_alive_at';
    private const int PENDING_2FA_MAX_ATTEMPTS = 5;

    public function __construct(
        private SerializerInterface $serializer,
        private TrackELoginRecordRepository $trackELoginRecordRepository,
        private EntityManagerInterface $entityManager,
        private SettingsManager $settingsManager,
        private TokenStorageInterface $tokenStorage,
        private AuthorizationCheckerInterface $authorizationChecker,
        private readonly UserHelper $userHelper,
        private readonly RouterInterface $router,
        private readonly AccessUrlRepository $accessUrlRepo,
        private readonly RememberMeLifetime $rememberMeLifetime,
        private readonly ClockInterface $clock,
        private readonly LoginRedirectResolver $loginRedirectResolver,
        private readonly TwoFactorCredentials $twoFactorCredentials,
        private readonly TwoFactorPolicy $twoFactorPolicy,
        private readonly LogoutUrlHelper $logoutUrlHelper,
    ) {}

    #[Route('/login_json', name: 'login_json', methods: ['POST'])]
    public function loginJson(
        Request $request,
        TokenStorageInterface $tokenStorage,
        TranslatorInterface $translator,
        #[Autowire(service: 'limiter.two_factor_challenge')]
        RateLimiterFactory $totpLimiter,
    ): Response {
        // This endpoint is expected to be reached only after successful authentication.
        // If not authenticated, return a controlled JSON error instead of exposing exception details.
        if (!$this->isGranted('IS_AUTHENTICATED_FULLY')) {
            return $this->json([
                'error' => $translator->trans('Invalid login request.'),
            ], Response::HTTP_UNAUTHORIZED);
        }

        $dataRequest = json_decode($request->getContent(), true);
        if (!\is_array($dataRequest)) {
            $dataRequest = [];
        }

        $rememberRequested = filter_var($dataRequest['_remember_me'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $user = $this->userHelper->getCurrent();

        // Safety guard: avoid fatal errors if the security token is missing unexpectedly.
        if (!$user instanceof User) {
            $tokenStorage->setToken(null);
            if ($request->hasSession()) {
                $request->getSession()->invalidate();
            }

            return $this->json([
                'error' => $translator->trans('Authentication failed.'),
            ], Response::HTTP_UNAUTHORIZED);
        }

        if (TemporaryPasswordPolicy::expiredAt($user, $this->clock->now())) {
            $tokenStorage->setToken(null);
            $request->getSession()->invalidate();

            return $this->json([
                'error' => $translator->trans('This temporary password has expired. Contact an administrator or request a password reset.'),
            ], Response::HTTP_UNAUTHORIZED);
        }

        if (User::ACTIVE !== $user->getActive()) {
            if (User::INACTIVE === $user->getActive()) {
                $message = $translator->trans('Your account has not been activated.');
            } else {
                $message = $translator->trans('Invalid credentials. Please try again or contact support if you continue to experience issues.');
            }

            $tokenStorage->setToken(null);
            $request->getSession()->invalidate();

            return $this->json([
                'error' => $message,
            ], Response::HTTP_FORBIDDEN);
        }

        if ($user->getMfaEnabled()) {
            $totpCode = $dataRequest['totp'] ?? null;

            if (null === $totpCode) {
                $tokenStorage->setToken(null);
                $request->getSession()->invalidate();

                return $this->json(['requires2FA' => true], Response::HTTP_OK);
            }

            // Per-user limit on TOTP verification attempts.
            if (!$totpLimiter->create((string) $user->getId())->consume()->isAccepted()) {
                $tokenStorage->setToken(null);
                $request->getSession()->invalidate();

                return $this->json(['error' => 'Too many authentication attempts. Try again later.'], Response::HTTP_TOO_MANY_REQUESTS);
            }

            if (!$this->isTOTPValid($user, $totpCode)) {
                $tokenStorage->setToken(null);
                $request->getSession()->invalidate();

                return $this->json(['error' => 'Invalid 2FA code.'], Response::HTTP_UNAUTHORIZED);
            }
            if (null !== ($token = $tokenStorage->getToken())) {
                $this->twoFactorPolicy->markVerified($user, $token);
            }
        }

        if (null !== $user->getExpirationDate() && $user->getExpirationDate() <= new DateTime()) {
            $message = $translator->trans('Your account has expired.');

            $tokenStorage->setToken(null);
            $request->getSession()->invalidate();

            return $this->json([
                'error' => $message,
            ], Response::HTTP_FORBIDDEN);
        }

        $extraFieldValuesRepository = $this->entityManager->getRepository(ExtraFieldValues::class);
        $legalTermsRepo = $this->entityManager->getRepository(Legal::class);
        if (
            $user->isStudent()
            && 'true' === $this->settingsManager->getSetting('allow_terms_conditions', true)
            && 'login' === $this->settingsManager->getSetting('workflows.load_term_conditions_section', true)
        ) {
            // Do not block login if there is no usable legal content to display.
            if (!ChamiloHelper::hasRenderableTermsConditionsContent()) {
                $request->getSession()->remove('term_and_condition');
            } else {
                $termAndConditionStatus = false;
                $extraValue = $extraFieldValuesRepository->findLegalAcceptByItemId($user->getId());

                if (!empty($extraValue['value'])) {
                    $result = $extraValue['value'];
                    $userConditions = explode(':', $result);
                    $version = $userConditions[0] ?? 0;
                    $langId = (int) ($userConditions[1] ?? 0);
                    $realVersion = $legalTermsRepo->getLastVersion($langId);
                    $termAndConditionStatus = ($version >= $realVersion);
                }

                if (false === $termAndConditionStatus) {
                    $tempTermAndCondition = ['user_id' => $user->getId()];

                    $this->tokenStorage->setToken(null);
                    $request->getSession()->invalidate();
                    $request->getSession()->start();
                    $request->getSession()->set('term_and_condition', $tempTermAndCondition);

                    $afterLogin = $this->loginRedirectResolver->resolve($user);

                    return $this->json([
                        'load_terms' => true,
                        'redirect' => '/main/auth/tc.php?return='.urlencode($afterLogin),
                    ]);
                }

                $request->getSession()->remove('term_and_condition');
            }
        }

        if ($user->mustChangePassword()) {
            return $this->json([
                'force_password_change' => true,
                'temporary_password' => true,
                'redirect' => $this->generateUrl('chamilo_core_account_change_password'),
            ]);
        }

        if ($this->mustRenewPasswordAtFirstLogin($user)) {
            return $this->json([
                'force_password_change' => true,
                'first_login' => true,
                'message' => $translator->trans(
                    'This is your first login. Please update your password to something you will remember.'
                ),
                'redirect' => $this->generateUrl('chamilo_core_account_change_password', [
                    'first_login' => 1,
                ]),
            ]);
        }

        if ($this->mustRenewPasswordOnRequest($user)) {
            return $this->json([
                'force_password_change' => true,
                'redirect' => $this->generateUrl('chamilo_core_account_change_password'),
            ]);
        }

        if ($this->mustRotatePassword($user)) {
            return $this->json([
                'force_password_change' => true,
                'rotate_password' => true,
                'redirect' => $this->generateUrl('chamilo_core_account_change_password', [
                    'rotate' => 1,
                ]),
            ]);
        }

        if (null !== ($token = $tokenStorage->getToken()) && $this->twoFactorPolicy->restricted($user, $token)) {
            return $this->json([
                'requires2FAEnrolment' => !$this->twoFactorPolicy->enrolled($user),
                'redirect' => $this->generateUrl($this->twoFactorPolicy->enrolled($user) ? 'account_two_factor_verify' : 'account_two_factor_setup'),
            ]);
        }

        $data = json_decode(
            $this->serializer->serialize($user, 'jsonld', ['groups' => ['user_json:read']]),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        // The client goes there: only the server reads the redirect settings.
        $data['afterLogin'] = $this->loginRedirectResolver->resolve($user);

        return $this->withRememberMeCookie(new JsonResponse($data), $request, $user, $rememberRequested);
    }

    /**
     * Add a persistent cookie to successful login responses, including
     * course-based redirects. Do not call before MFA, terms or password checks.
     */
    private function withRememberMeCookie(
        Response $response,
        Request $request,
        User $user,
        bool $rememberRequested,
    ): Response {
        // Remember Me: only on HTTPS and only when enabled in Security settings.
        $ttlSeconds = $rememberRequested && $request->isSecure() && !$this->twoFactorPolicy->required($user)
            ? $this->rememberMeLifetime->getSeconds()
            : 0;
        if ($ttlSeconds > 0) {
            // Opportunistic cleanup of expired remember-me tokens.
            /** @var ValidationTokenRepository $validationTokenRepo */
            $validationTokenRepo = $this->entityManager->getRepository(ValidationToken::class);
            $validationTokenRepo->deleteExpiredRememberMeTokens((new DateTimeImmutable())->modify('-'.$ttlSeconds.' seconds'));

            $rawToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $hash = hash('sha256', $rawToken);

            $tokenEntity = new ValidationToken(ValidationTokenHelper::TYPE_REMEMBER_ME, (int) $user->getId(), $hash);
            $validationTokenRepo->save($tokenEntity, true);

            $secret = (string) $this->getParameter('kernel.secret');
            $sigRaw = hash_hmac('sha256', (string) $user->getId().'|'.$rawToken, $secret, true);
            $sig = rtrim(strtr(base64_encode($sigRaw), '+/', '-_'), '=');

            $cookieValue = $user->getId().':'.$rawToken.':'.$sig;
            $expiresAt = (new DateTimeImmutable())->modify('+'.$ttlSeconds.' seconds');

            $cookie = new Cookie(
                'ch_remember_me',
                $cookieValue,
                $expiresAt->getTimestamp(),
                '/',
                null,
                true,  // Secure
                true,  // HttpOnly
                false,
                Cookie::SAMESITE_STRICT
            );

            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/check-session', name: 'check_session', methods: ['GET'])]
    public function checkSession(): JsonResponse
    {
        $user = $this->userHelper->getCurrent();
        $data = $this->serializer->serialize($user, 'jsonld', ['groups' => ['user_json:read']]);

        return new JsonResponse([
            'isAuthenticated' => true,
            'user' => json_decode($data),
            'contextRoles' => $this->getCurrentContextRoles(),
        ], Response::HTTP_OK);
    }

    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    #[Route('/session/online-presence', name: 'session_online_presence', methods: ['POST'])]
    public function updateOnlinePresence(
        Request $request,
        TrackEOnlineRepository $trackEOnlineRepository,
        TrackELoginRepository $trackELoginRepository,
    ): JsonResponse {
        $user = $this->userHelper->getCurrent();

        if (!$user instanceof User) {
            return new JsonResponse(
                ['isAuthenticated' => false],
                Response::HTTP_UNAUTHORIZED
            );
        }

        $trackEOnlineRepository->touchOnlineSession(
            $user,
            (string) $request->getClientIp()
        );

        // Extends the connection time (track_e_login), as every page view did in 1.11.x.
        // An admin logged in as this user is not the user spending time on the platform.
        if (!$this->isGranted('IS_IMPERSONATOR')) {
            $trackELoginRepository->touchLastConnection(
                $user,
                (string) $request->getClientIp(),
                $this->getSessionLifetime($request)
            );
        }

        $response = new JsonResponse(['updated' => true]);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    #[Route('/session/expiration', name: 'session_expiration_status', methods: ['GET'])]
    public function sessionExpirationStatus(Request $request): JsonResponse
    {
        return $this->createSessionExpirationResponse($request);
    }

    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    #[Route('/session/keep-alive', name: 'session_keep_alive', methods: ['POST'])]
    public function sessionKeepAlive(Request $request): JsonResponse
    {
        return $this->createSessionExpirationResponse($request);
    }

    private function createSessionExpirationResponse(Request $request): JsonResponse
    {
        $featureEnabled = 'true' === $this->settingsManager->getSetting(
            'security.session_expiration_warning_enabled',
            true
        );

        if (!$featureEnabled) {
            $response = new JsonResponse([
                'enabled' => false,
                'isAuthenticated' => true,
                'lifetime' => 0,
                'warningSeconds' => 0,
                'expiresAt' => 0,
                'logoutUrl' => $this->logoutUrlHelper->getPath(),
            ]);

            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');

            return $response;
        }

        $session = $request->getSession();

        if (!$session->isStarted()) {
            $session->start();
        }

        $now = time();
        $session->set(self::SESSION_KEEP_ALIVE_KEY, $now);

        $lifetime = $this->getSessionLifetime($request);

        $configuredWarningSeconds = (int) $this->settingsManager->getSetting(
            'security.session_expiration_warning_seconds',
            true
        );

        if ($configuredWarningSeconds <= 0) {
            $configuredWarningSeconds = self::SESSION_EXPIRATION_WARNING_SECONDS;
        }

        $warningSeconds = $lifetime > 1
            ? min($configuredWarningSeconds, $lifetime - 1)
            : 0;

        $response = new JsonResponse([
            'enabled' => $lifetime > 1 && $warningSeconds > 0,
            'isAuthenticated' => true,
            'lifetime' => $lifetime,
            'warningSeconds' => $warningSeconds,
            'expiresAt' => $lifetime > 0 ? $now + $lifetime : 0,
            'logoutUrl' => $this->logoutUrlHelper->getPath(),
        ]);

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    /**
     * Returns the contextual ROLE_CURRENT_COURSE_* roles the current user holds
     * for the course/session/group context resolved from the cid/sid/gid query
     * parameters. CidReqListener resolves the context into the session and
     * CourseContextRoleListener publishes the roles on the token before this
     * controller runs, so we only expose the contextual subset of the token roles.
     */
    #[Route('/course-context-roles', name: 'course_context_roles', methods: ['GET'])]
    public function courseContextRoles(): JsonResponse
    {
        return new JsonResponse(['roles' => $this->getCurrentContextRoles()], Response::HTTP_OK);
    }

    /**
     * @return list<string>
     */
    private function getCurrentContextRoles(): array
    {
        $token = $this->tokenStorage->getToken();

        return null !== $token
            ? array_values(array_intersect($token->getRoleNames(), User::CONTEXT_ROLES))
            : [];
    }

    #[Route('/login/token/request', name: 'login_token_request', methods: ['GET'])]
    public function loginTokenRequest(
        JWTTokenManagerInterface $jwtManager,
        Security $security,
    ): JsonResponse {
        $user = $this->userHelper->getCurrent();

        if (!$user) {
            throw $this->createAccessDeniedException();
        }

        $token = $jwtManager->create($user);

        // Logout the current user in the login-only Access URL
        $security->logout(false);

        return new JsonResponse([
            'token' => $token,
        ]);
    }

    /**
     * @see LoginTokenAuthenticator
     */
    #[Route('/login/token/check', name: 'login_token_check', methods: ['POST'])]
    public function loginTokenCheck(): Response
    {
        // this response was managed in LoginTokenAuthenticator class
        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @see LdapAuthenticator
     */
    #[Route('/login/ldap/check', name: 'login_ldap_check', methods: ['POST'], format: 'json')]
    public function ldapLoginCheck(AuthenticationConfigHelper $authConfigHelper): Response
    {
        $ldapConfig = $authConfigHelper->getLdapConfig();

        if (!$ldapConfig['enabled']) {
            throw $this->createAccessDeniedException();
        }

        // this response was managed in LdapAuthenticator class
        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * TOTP step of a login that the identity provider already confirmed, for users who
     * turned on 2FA. The session stays anonymous until a valid code is entered.
     *
     * @see OAuth2Authenticator::onAuthenticationSuccess()
     */
    #[Route('/login/2fa', name: 'login_2fa', methods: ['GET', 'POST'])]
    public function loginTwoFactor(
        Request $request,
        Security $security,
        UserRepository $userRepository,
        CsrfTokenManagerInterface $csrfTokenManager,
        TranslatorInterface $translator,
    ): Response {
        $session = $request->getSession();
        $pending = $session->get(OAuth2Authenticator::PENDING_2FA_SESSION_KEY);

        $user = null;
        if (\is_array($pending) && (int) ($pending['expires_at'] ?? 0) >= time()) {
            $user = $userRepository->find((int) ($pending['user_id'] ?? 0));
        }

        if (!$user instanceof User || !$user->isActive() || !$user->getMfaEnabled()) {
            $session->remove(OAuth2Authenticator::PENDING_2FA_SESSION_KEY);

            return new RedirectResponse($this->router->generate('login'));
        }

        $error = null;

        if ($request->isMethod('POST')) {
            $submittedToken = (string) $request->request->get('_token', '');
            $code = trim((string) $request->request->get('totp', ''));

            if ($csrfTokenManager->isTokenValid(new CsrfToken('login_2fa', $submittedToken))
                && '' !== $code
                && $this->isTOTPValid($user, $code)
            ) {
                $session->remove(OAuth2Authenticator::PENDING_2FA_SESSION_KEY);
                $security->login($user, 'json_login', 'main');
                if (null !== ($token = $this->tokenStorage->getToken())) {
                    $token->setAttribute(TwoFactorPolicy::SSO, $user->getId());
                    $this->twoFactorPolicy->markVerified($user, $token);
                }

                return new RedirectResponse($this->loginRedirectResolver->resolve($user));
            }

            $pending['attempts'] = (int) ($pending['attempts'] ?? 0) + 1;

            if ($pending['attempts'] >= self::PENDING_2FA_MAX_ATTEMPTS) {
                $session->remove(OAuth2Authenticator::PENDING_2FA_SESSION_KEY);

                return new RedirectResponse($this->router->generate('login'));
            }

            $session->set(OAuth2Authenticator::PENDING_2FA_SESSION_KEY, $pending);
            $error = $translator->trans('The 2FA code is invalid or expired.');
        }

        return $this->render('@ChamiloCore/Security/login_2fa.html.twig', [
            'error' => $error,
        ]);
    }

    private function isTOTPValid(User $user, mixed $totpCode): bool
    {
        return $this->twoFactorCredentials->verify($user, $totpCode, $this->twoFactorPolicy->enabled());
    }

    private function mustRenewPasswordAtFirstLogin(User $user): bool
    {
        return 'true' === $this->settingsManager->getSetting('security.force_renew_password_at_first_login', true)
            && null !== $user->getPasswordRequestedAt()
            && null === $user->getConfirmationToken();
    }

    private function mustRenewPasswordOnRequest(User $user): bool
    {
        $userId = $user->getId();
        if (null === $userId) {
            return false;
        }

        $value = $this->entityManager
            ->getRepository(ExtraFieldValues::class)
            ->getValueByVariableAndItem(
                'ask_new_password',
                $userId,
                ExtraField::USER_FIELD_TYPE,
            )
        ;

        return $value instanceof ExtraFieldValues && 1 === (int) $value->getFieldValue();
    }

    private function mustRotatePassword(User $user): bool
    {
        $days = (int) $this->settingsManager->getSetting('security.password_rotation_days', true);
        if ($days <= 0) {
            return false;
        }

        $lastUpdate = $user->getPasswordUpdatedAt() ?? $user->getCreatedAt();
        if (!$lastUpdate instanceof DateTimeInterface) {
            return false;
        }

        $diffDays = (new DateTimeImmutable())->diff($lastUpdate)->days;

        return $diffDays > $days;
    }

    private function getSessionLifetime(Request $request): int
    {
        $lifetime = max(0, (int) $request->getSession()->getMetadataBag()->getLifetime());

        // A cookie lifetime of 0 means "until the browser closes" and does not
        // describe the server-side inactivity limit. In that standard Symfony
        // configuration, use PHP's session retention lifetime instead.
        if ($lifetime <= 1) {
            $lifetime = max(0, (int) \ini_get('session.gc_maxlifetime'));
        }

        return $lifetime;
    }
}
