<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Service\CourseInvitation\CourseInvitationRegistrationGate;
use Chamilo\CoreBundle\Service\Registration\RegistrationIntroPageService;
use Chamilo\CoreBundle\Service\Registration\RegistrationRedirectService;
use Chamilo\CoreBundle\Service\Registration\RegistrationRules;
use Chamilo\CoreBundle\Service\Registration\RegistrationRulesProvider;
use Chamilo\CoreBundle\Service\Registration\RegistrationService;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Data and action endpoints of the public registration page (/register), replacing
 * public/main/auth/registration.php. The page itself is the Vue SPA route /register.
 */
final class RegistrationController extends AbstractController
{
    public function __construct(
        private readonly RegistrationRulesProvider $rulesProvider,
        private readonly RegistrationService $registration,
        private readonly RegistrationRedirectService $redirects,
        private readonly RegistrationIntroPageService $introPage,
        private readonly CourseInvitationRegistrationGate $invitationGate,
        private readonly UserExtraFieldFormService $extraFieldForm,
        private readonly TranslatorInterface $translator,
        private readonly RateLimiterFactoryInterface $registrationAttemptLimiter,
        private readonly RateLimiterFactoryInterface $registrationSuccessLimiter,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
    ) {}

    #[Route('/register-data', name: 'registration_data', methods: ['GET'])]
    public function data(Request $request): JsonResponse
    {
        if (!$this->userHelper->isAnonymous()) {
            $redirectUrl = $this->redirects->redirectForLoggedInVisitor($request);
            if (null !== $redirectUrl) {
                return $this->json(['redirectUrl' => $redirectUrl]);
            }
        } else {
            $this->redirects->rememberDirectLinks($request);
        }

        $invitation = $this->invitationGate->resolveFromRequest($request);
        $canCreateIntroPage = $request->query->has('create_intro_page') && $this->isGranted('ROLE_ADMIN');

        if ($this->registration->isTermsAcceptancePending()) {
            return $this->json(['termsPending' => true, 'termsUrl' => '/main/auth/tc.php']);
        }

        if (!$this->registration->isOpen($invitation) && !$this->registration->hasTermsSession() && !$canCreateIntroPage) {
            return $this->json(['closed' => true, 'message' => $this->closedMessage()]);
        }

        $rules = $this->rulesProvider->create();
        $conditionVariables = array_column($rules->conditions, 'variable');
        $extraFields = [];
        foreach ($this->extraFieldForm->buildDefinitions($rules->extraFieldVariables) as $definition) {
            if (\in_array($definition['variable'], $conditionVariables, true)) {
                continue;
            }
            $definition['required'] = \in_array($definition['variable'], $rules->requiredExtraFields, true);
            $extraFields[] = $definition;
        }

        $legalTerms = $this->purifyLegalTerms($this->registration->getLegalTerms());
        $mode = (string) $this->settingsManager->getSetting('allow_registration', true);

        return $this->json([
            'canCreateIntroPage' => $canCreateIntroPage,
            'mode' => $mode,
            'approvalNotice' => 'approval' === $mode ? $this->translator->trans('Your account has to be approved') : null,
            'introHtml' => $this->purifyHtml($this->introPage->findContent()),
            'hideHeaders' => $request->query->has('hide_headers'),
            'westernNameOrder' => $rules->westernNameOrder,
            'loginIsEmail' => $rules->loginIsEmail,
            'usernameMaxLength' => User::USERNAME_MAX_LENGTH,
            'firstnameRequired' => $rules->firstnameRequired,
            'twoNamesHelp' => $rules->twoNamesHelp,
            'allowTeacher' => $rules->allowTeacher,
            'email' => ['required' => $rules->emailRequired, 'readonly' => null !== $invitation],
            'phone' => ['visible' => $rules->phoneVisible, 'required' => $rules->phoneRequired],
            'language' => ['visible' => $rules->languageVisible, 'required' => $rules->languageRequired],
            'officialCode' => ['visible' => $rules->officialCodeVisible, 'required' => $rules->officialCodeRequired],
            'dateOfBirthVisible' => $rules->dateOfBirthVisible,
            'addressVisible' => $rules->addressVisible,
            'extendedProfile' => $this->buildExtendedProfile($rules),
            'extraFields' => $extraFields,
            'conditions' => $rules->conditions,
            'password' => [
                'strengthChecker' => $rules->strengthChecker,
                'rules' => $rules->passwordRules,
                'policy' => $rules->strengthChecker ? Security::getPasswordRequirements()['min'] : null,
            ],
            'legal' => $legalTerms,
            'captcha' => 'true' === $this->settingsManager->getSetting('allow_captcha', true),
            'doubleValidation' => $rules->doubleValidation,
            'invitation' => null === $invitation ? null : (string) $request->query->get('invitation', $request->request->get('invitation', '')),
            'defaults' => $this->buildDefaults($request, $invitation),
        ]);
    }

    #[Route('/register-submit', name: 'registration_submit', methods: ['POST'])]
    public function submit(Request $request): JsonResponse
    {
        // Per client IP (Request::getClientIp() honours TRUSTED_PROXIES). Checked before any work is done.
        $clientKey = RegistrationService::clientKey($request->getClientIp());
        $attempt = $this->registrationAttemptLimiter->create($clientKey)->consume();
        if (!$attempt->isAccepted()) {
            return $this->tooManyRegistrations($attempt);
        }

        // Too many mistyped CAPTCHAs from this network: refuse before the form is even evaluated.
        $blockedFor = $this->registration->captchaBlockedSeconds($request);
        if ($blockedFor > 0) {
            return $this->json(
                ['error' => $this->translator->trans('Too many registration attempts from your network. Please try again later.')],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $blockedFor]
            );
        }

        $invitation = $this->invitationGate->resolveFromRequest($request);

        // Defense in depth: registration stays closed whatever the page showed.
        if (!$this->registration->isOpen($invitation)) {
            return $this->json(['error' => $this->closedMessage()], Response::HTTP_FORBIDDEN);
        }

        $rules = $this->rulesProvider->create(true);
        $extraDefinitions = $this->extraFieldForm->buildDefinitions($rules->extraFieldVariables);
        $legalTerms = $this->registration->getLegalTerms();

        $errors = $this->registration->validate($request, $rules, $invitation, $extraDefinitions, $legalTerms);
        if ([] !== $errors) {
            return $this->json([
                'error' => $this->translator->trans('One or more fields contain invalid values.'),
                'fieldErrors' => $errors,
            ], Response::HTTP_BAD_REQUEST);
        }

        // The submission is valid and is about to create an account: this is what the per-IP budget counts.
        $created = $this->registrationSuccessLimiter->create($clientKey)->consume();
        if (!$created->isAccepted()) {
            return $this->tooManyRegistrations($created);
        }

        $outcome = $this->registration->register($request, $rules, $invitation, $extraDefinitions, $legalTerms);
        if ('error' === $outcome['status']) {
            return $this->json(['error' => $outcome['error']], Response::HTTP_BAD_REQUEST);
        }

        return $this->json($outcome);
    }

    /**
     * Platform administrators only: opens the introduction page in the page editor, creating a starter page first.
     */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/register-intro-page', name: 'registration_intro_page', methods: ['POST'])]
    public function introPage(): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json(['editorUrl' => $this->introPage->createOrGetEditorUrl($user)]);
    }

    /**
     * The page and the terms are authored by administrators, but they are shown to every anonymous visitor and
     * injected as HTML: purify them on the way out rather than rely on how they were saved.
     */
    private function purifyHtml(?string $html): ?string
    {
        return null === $html ? null : Security::remove_XSS($html);
    }

    /**
     * @param array<string, mixed>|null $legal
     *
     * @return array<string, mixed>|null
     */
    private function purifyLegalTerms(?array $legal): ?array
    {
        if (null === $legal) {
            return null;
        }

        foreach ($legal['sections'] as $i => $section) {
            $legal['sections'][$i]['content'] = (string) $this->purifyHtml((string) $section['content']);
        }

        return $legal;
    }

    private function tooManyRegistrations(RateLimit $limit): JsonResponse
    {
        $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());

        return $this->json(
            ['error' => $this->translator->trans('Too many registration attempts from your network. Please try again later.')],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $retryAfter]
        );
    }

    private function closedMessage(): string
    {
        return $this->translator->trans('Sorry, you are trying to access the registration page for this portal, but registration is currently disabled. Please contact the administrator (see contact information in the footer). If you already have an account on this site.');
    }

    /**
     * @return list<array{key: string, required: bool}>
     */
    private function buildExtendedProfile(RegistrationRules $rules): array
    {
        $fields = [];
        foreach ($rules->extendedProfile as $key => $required) {
            $fields[] = ['key' => $key, 'required' => $required];
        }

        return $fields;
    }

    /**
     * @param array<string, mixed>|null $invitation
     *
     * @return array<string, mixed>
     */
    private function buildDefaults(Request $request, ?array $invitation): array
    {
        $session = $request->getSession();
        $language = (string) $session->get('user_language_choice', '');
        if ('' === $language) {
            $language = (string) $this->settingsManager->getSetting('platformLanguage', true);
        }

        return [
            'language' => $language,
            // Prefill from the query string; plain text only (the Vue form escapes on render).
            'username' => $this->queryText($request, 'username'),
            // The invited address is authoritative, not whatever ?email= claims.
            'email' => null !== $invitation ? (string) $invitation['invitation']->getEmail() : $this->queryText($request, 'email'),
            'phone' => $this->queryText($request, 'phone'),
        ];
    }

    private function queryText(Request $request, string $key): string
    {
        $value = $request->query->get($key, '');

        return \is_string($value) ? UserExtraFieldFormService::sanitizePlainText($value) : '';
    }
}
