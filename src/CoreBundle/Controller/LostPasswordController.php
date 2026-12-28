<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Security\LoginCaptchaManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Login;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Data and action endpoints for the Vue password-recovery page (/lost-password).
 *
 * Existing recovery tokens and e-mail formats remain handled by the legacy
 * Login helpers so links sent before this migration continue to work.
 */
final class LostPasswordController extends AbstractController
{
    /**
     * Sending the recovery mail only happens for an existing account: answer no sooner than this, so the response time
     * does not tell the two cases apart.
     */
    private const int MIN_SUBMIT_MICROSECONDS = 1500000;

    public function __construct(
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly LoginCaptchaManager $loginCaptchaManager,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly UserHelper $userHelper,
    ) {}

    #[Route('/lost-password-data', name: 'lost_password_data', methods: ['GET'])]
    public function data(Request $request): JsonResponse
    {
        if ('false' === $this->settingsManager->getSetting('allow_lostpassword', true)) {
            return $this->json(['error' => $this->translator->trans('You are not allowed to see this page.')], Response::HTTP_FORBIDDEN);
        }

        if (!$this->userHelper->isAnonymous()) {
            return $this->json(['redirectUrl' => $request->getBasePath().'/']);
        }

        $customReminderLink = $this->getCustomReminderLink();
        if (null !== $customReminderLink) {
            return $this->json(['redirectUrl' => $customReminderLink]);
        }

        return $this->json([
            'captcha' => $this->isCaptchaEnabled(),
            'labels' => [
                'title' => $this->translator->trans('I lost my password'),
                'identifier' => $this->translator->trans('Username or e-mail address'),
                'identifierHelp' => $this->translator->trans('Enter the username or the e-mail address with which you registered and we will send your password.'),
                'captcha' => $this->translator->trans('Enter the letters you see.'),
                'captchaHelp' => $this->translator->trans('Click on the image to load a new one.'),
                'submit' => $this->translator->trans('Send message'),
            ],
        ]);
    }

    #[Route('/lost-password-submit', name: 'lost_password_submit', methods: ['POST'])]
    public function submit(Request $request): JsonResponse
    {
        if ('false' === $this->settingsManager->getSetting('allow_lostpassword', true)) {
            return $this->json(['error' => $this->translator->trans('You are not allowed to see this page.')], Response::HTTP_FORBIDDEN);
        }

        if (!$this->userHelper->isAnonymous()) {
            return $this->json(['redirectUrl' => $request->getBasePath().'/']);
        }

        $customReminderLink = $this->getCustomReminderLink();
        if (null !== $customReminderLink) {
            return $this->json(['redirectUrl' => $customReminderLink]);
        }

        $identifier = trim((string) $request->request->get('user', ''));
        $errors = [];

        if ('' === $identifier) {
            $errors['user'] = $this->translator->trans('Required field');
        }

        if ($this->isCaptchaEnabled()) {
            $captcha = trim((string) $request->request->get('captcha', ''));
            if ('' === $captcha) {
                $errors['captcha'] = $this->translator->trans('Required field');
            } elseif (!$this->loginCaptchaManager->validateCaptcha($request, $captcha)) {
                $errors['captcha'] = $this->translator->trans('The text you entered doesn\'t match the picture.');
            }
        }

        if ([] !== $errors) {
            return $this->json([
                'error' => $this->translator->trans('One or more fields contain invalid values.'),
                'fieldErrors' => $errors,
            ], Response::HTTP_BAD_REQUEST);
        }

        $startedAt = hrtime(true);
        $accessUrlId = $this->getCurrentAccessUrlId($request);

        // Never fall back to a platform-wide lookup when the current portal cannot be resolved exactly.
        $user = $accessUrlId > 0
            ? Login::get_user_accounts_by_username($identifier, $accessUrlId)
            : false;

        if (\is_array($user)) {
            $this->dispatchRecovery($user);
        }

        $this->waitUntil($startedAt + self::MIN_SUBMIT_MICROSECONDS * 1000);

        // Always return the same response: account existence and authentication source are private.
        return $this->json([
            'success' => true,
            'message' => $this->translator->trans('Check your e-mail and follow the instructions.'),
        ]);
    }

    private function waitUntil(int $deadline): void
    {
        $remaining = intdiv($deadline - hrtime(true), 1000);
        if ($remaining > 0) {
            // Do not keep the session locked while waiting.
            session_write_close();
            usleep($remaining);
        }
    }

    private function isCaptchaEnabled(): bool
    {
        return 'true' === $this->settingsManager->getSetting('allow_captcha', true);
    }

    private function getCustomReminderLink(): ?string
    {
        $url = trim((string) $this->settingsManager->getSetting('profile.pass_reminder_custom_link', true));

        if ('' === $url || preg_match('/[\r\n]/', $url)) {
            return null;
        }

        if (str_starts_with($url, '/')) {
            return str_starts_with($url, '//') ? null : $url;
        }

        $parts = parse_url($url);
        if (false === $parts || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        return \in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true) ? $url : null;
    }

    private function getCurrentAccessUrlId(Request $request): int
    {
        $accessUrl = $this->accessUrlHelper->getCurrent();
        if (!$accessUrl instanceof AccessUrl || null === $accessUrl->getId()) {
            return 0;
        }

        if (
            $this->accessUrlHelper->isMultiple()
            && (
                rtrim($accessUrl->getUrl(), '/') !== $request->getSchemeAndHttpHost()
                || $accessUrl->getId() !== api_get_current_access_url_id()
            )
        ) {
            // AccessUrlHelper can fall back to the first portal for an unknown host.
            // Password recovery must not use that fallback for account lookup.
            return 0;
        }

        return (int) $accessUrl->getId();
    }

    /**
     * @param array<string, mixed> $user
     */
    private function dispatchRecovery(array $user): void
    {
        if ('none' === api_get_configuration_value('password_encryption')) {
            Login::send_password_to_user($user, true);

            return;
        }

        if (\in_array(UserAuthSource::CAS, $user['auth_sources'] ?? [], true)) {
            return;
        }

        if ('true' === $this->settingsManager->getSetting('user_reset_password', true)) {
            $userEntity = api_get_user_entity((int) $user['id']);
            if (null !== $userEntity) {
                // The Vue page owns the generic success message; avoid a later duplicate flash.
                Login::sendResetEmail($userEntity, false);
            }

            return;
        }

        Login::handle_encrypted_password($user, true);
    }
}
