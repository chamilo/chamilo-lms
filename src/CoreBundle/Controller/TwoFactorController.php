<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorCredentials;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorPolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelHigh;
use Endroid\QrCode\Writer\PngWriter;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Authentication\Token\JWTUserToken;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Authenticator\Token\JWTPostAuthenticationToken;
use OTPHP\TOTP;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_USER')]
#[Route('/account/2fa')]
final class TwoFactorController extends AbstractController
{
    public function __construct(
        private readonly TwoFactorPolicy $policy,
        private readonly TwoFactorCredentials $credentials,
        private readonly TokenStorageInterface $tokens,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SettingsManager $settings,
        private readonly ClockInterface $clock,
        private readonly TranslatorInterface $translator,
        #[Autowire(service: 'limiter.two_factor_challenge')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {}

    #[Route('/setup', name: 'account_two_factor_setup', methods: ['GET', 'POST'])]
    public function setup(Request $request): Response
    {
        $user = $this->current($request);
        $token = $this->tokens->getToken();
        // Voluntary enrolment stays on the existing password-confirmed profile form.
        if (!$this->policy->required($user, $token)) {
            return $this->redirectToRoute('chamilo_core_account_change_password');
        }
        if ($user->getMfaEnabled()) {
            return $this->redirectToRoute('account_two_factor_verify');
        }
        if ($request->isMethod('POST') && !$this->validCsrf($request, 'setup')) {
            throw $this->createAccessDeniedException();
        }
        $session = $request->getSession();
        $pending = $session->get('_chamilo_required_mfa_setup');
        if (!\is_array($pending) || ($pending['id'] ?? null) !== $user->getId() || ($pending['expires'] ?? 0) <= $this->clock->now()->getTimestamp()) {
            $pending = ['id' => $user->getId(), 'secret' => TOTP::create(clock: $this->clock)->getSecret(), 'expires' => $this->clock->now()->getTimestamp() + 600];
            $session->set('_chamilo_required_mfa_setup', $pending);
        }
        $error = null;
        if ($request->isMethod('POST')) {
            if ('postpone' === $request->request->get('action') && $this->policy->mayPostpone($user)) {
                $token->setAttribute(TwoFactorPolicy::POSTPONED, $this->policy->urlId());

                return $this->redirectToRoute('chamilo_core_account_home');
            }
            if (!$this->allowAttempt($user)) {
                $error = 'Too many authentication attempts. Try again later.';
            } elseif (null !== ($codes = $this->credentials->enrol($user, $pending['secret'], (string) $request->request->get('code', '')))) {
                $session->remove('_chamilo_required_mfa_setup');
                $this->policy->markVerified($user, $token);

                return $this->page('codes', ['codes' => $codes]);
            } else {
                $error = 'The 2FA code is invalid or expired.';
            }
        }
        $totp = TOTP::create($pending['secret'], clock: $this->clock);
        $institution = (string) $this->settings->getSetting('platform.institution');
        $totp->setIssuer(str_replace(':', ' ', $institution));
        $totp->setLabel(str_replace(':', ' ', $user->getEmail() ?: $user->getUserIdentifier()));
        $qr = Builder::create()->writer(new PngWriter())->data($totp->getProvisioningUri())->encoding(new Encoding('UTF-8'))->errorCorrectionLevel(new ErrorCorrectionLevelHigh())->size(260)->margin(10)->build();

        return $this->page('setup', ['error' => $error, 'qr' => base64_encode($qr->getString()), 'secret' => implode(' ', str_split($pending['secret'], 4)), 'may_postpone' => $this->policy->mayPostpone($user), 'deadline' => $this->policy->graceDeadline($user)]);
    }

    #[Route('/verify', name: 'account_two_factor_verify', methods: ['GET', 'POST'])]
    public function verify(Request $request): Response
    {
        $user = $this->current($request);
        $token = $this->tokens->getToken();
        if (!$this->policy->required($user, $token) || $this->policy->verified($user, $token)) {
            return $this->redirectToRoute('chamilo_core_account_home');
        }
        if (!$user->getMfaEnabled()) {
            return $this->redirectToRoute('account_two_factor_setup');
        }
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->validCsrf($request, 'verify')) {
                throw $this->createAccessDeniedException();
            }
            if (!$this->allowAttempt($user)) {
                $error = 'Too many authentication attempts. Try again later.';
            } elseif ($this->credentials->verify($user, (string) $request->request->get('code', ''))) {
                $this->policy->markVerified($user, $token);

                return $this->redirectToRoute('chamilo_core_account_home');
            } else {
                $error = 'The 2FA code is invalid or expired.';
            }
        }

        return $this->page('verify', ['error' => $error]);
    }

    #[Route('/recovery-codes', name: 'account_two_factor_recovery', methods: ['GET', 'POST'])]
    public function recovery(Request $request): Response
    {
        $user = $this->current($request);
        if (!$this->policy->enabled() || !$this->policy->enrolled($user)) {
            throw $this->createAccessDeniedException();
        }
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->validCsrf($request, 'recovery')) {
                throw $this->createAccessDeniedException();
            }
            if (!$this->allowAttempt($user)) {
                $error = 'Too many authentication attempts. Try again later.';
            } elseif ($this->credentials->verify($user, (string) $request->request->get('code', ''), false)) {
                return $this->page('codes', ['codes' => $this->credentials->generateCodes($user)]);
            } else {
                $error = 'The 2FA code is invalid or expired.';
            }
        }

        return $this->page('recovery', ['error' => $error]);
    }

    private function current(Request $request): User
    {
        $user = $this->getUser();
        $token = $this->tokens->getToken();
        if (!$user instanceof User || !$token || $user->mustChangePassword() || $token instanceof SwitchUserToken
            || $token instanceof JWTUserToken || $token instanceof JWTPostAuthenticationToken
            || '' !== trim((string) $request->headers->get('Authorization', ''))
            || '' !== trim((string) $request->headers->get('X-Chamilo-Api-Key', ''))) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function validCsrf(Request $request, string $action): bool
    {
        return $this->csrf->isTokenValid(new CsrfToken('account_two_factor_'.$action, (string) $request->request->get('_token', '')));
    }

    private function allowAttempt(User $user): bool
    {
        return $this->limiter->create((string) $user->getId())->consume()->isAccepted();
    }

    private function page(string $mode, array $data): Response
    {
        $response = $this->render('@ChamiloCore/Account/two_factor.html.twig', ['mode' => $mode] + $data);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
