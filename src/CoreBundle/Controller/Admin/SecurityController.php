<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Controller\BaseController;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\FileIntegrityChecker;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\WeakPasswordCheckerHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\TrackEDefaultRepository;
use Chamilo\CoreBundle\Repository\TrackELoginRecordRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\SecurityReportVoter;
use Chamilo\CoreBundle\Security\TemporaryPasswordPolicy;
use Chamilo\CoreBundle\Service\Mailer\MassMailingTransportSelector;
use Chamilo\CoreBundle\Service\Reporting\FileIntegrityReportView;
use Chamilo\CoreBundle\Service\Reporting\IdsSecurityReport;
use Chamilo\CoreBundle\Service\Reporting\SecurityReportFilters;
use Chamilo\CoreBundle\Service\Reporting\SharedSecurityReportIpVisibility;
use Chamilo\CoreBundle\Service\Security\WeakPasswordAccountDisabler;
use Chamilo\CoreBundle\Service\Security\WeakPasswordResetTransaction;
use Chamilo\CoreBundle\Service\Security\WeakPasswordScanProgress;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeImmutable;
use RuntimeException;
use Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const PHP_SESSION_ACTIVE;

#[Route('/admin/security')]
final class SecurityController extends BaseController
{
    private const int PASSWORD_STRENGTH_SCAN_BATCH_SIZE = 1;
    private const string PASSWORD_STRENGTH_SCAN_FOUND_KEY = 'admin_password_strength_found_user_ids';
    private const string PASSWORD_STRENGTH_SCAN_OFFSET_KEY = 'admin_password_strength_scan_offset';
    private const string PASSWORD_STRENGTH_SCAN_TOTAL_KEY = 'admin_password_strength_scan_total';
    private const string PASSWORD_STRENGTH_SCAN_FILTER_IDS_KEY = 'admin_password_strength_scan_filter_user_ids';
    private const string PASSWORD_STRENGTH_SCAN_CURSOR_KEY = 'admin_password_strength_scan_cursor';
    private const string PASSWORD_STRENGTH_SCAN_MAX_ID_KEY = 'admin_password_strength_scan_max_id';
    private const string PASSWORD_STRENGTH_SCAN_FINISHED_KEY = 'admin_password_strength_scan_finished';
    private const string PASSWORD_STRENGTH_SCAN_OWNER_KEY = 'admin_password_strength_scan_owner';
    private const string PASSWORD_STRENGTH_SCAN_ID_KEY = 'admin_password_strength_scan_id';

    public function __construct(
        private readonly TrackELoginRecordRepository $repo,
        private readonly WeakPasswordCheckerHelper $weakPasswordChecker,
        private readonly WeakPasswordAccountDisabler $accountDisabler,
        private readonly UserRepository $userRepository,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly TranslatorInterface $translator,
        private readonly FileIntegrityChecker $fileIntegrityChecker,
        private readonly TemporaryPasswordPolicy $temporaryPasswordPolicy,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlScopeHelper $accessUrlScope,
        private readonly MassMailingTransportSelector $transportSelector,
        private readonly StudentViewHelper $studentView,
        private readonly WeakPasswordResetTransaction $passwordResetTransaction,
        #[Autowire(param: 'chamilo.ids.enabled')]
        private readonly bool $idsEnabled,
        private readonly SettingsManager $settingsManager,
    ) {}

    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted(SecurityReportVoter::VIEW)]
    #[Route('/login-attempts', name: 'admin_security_login_attempts', methods: ['GET'], priority: 20)]
    #[Route('/simple-ids', name: 'admin_security_simple_ids', methods: ['GET'], priority: 20)]
    public function securityReportPage(): Response
    {
        $response = $this->render('@ChamiloCore/Layout/no_layout.html.twig', ['content' => '']);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted(SecurityReportVoter::VIEW)]
    #[Route('/login-attempts-data', name: 'admin_security_login_attempts_data', methods: ['GET'], priority: 20)]
    public function loginAttempts(Request $request, TrackEDefaultRepository $trackEDefaultRepository, SharedSecurityReportIpVisibility $ipVisibility): JsonResponse
    {
        $hideIp = $ipVisibility->isHidden();
        $filters = SecurityReportFilters::fromRequest($request, $hideIp, false);
        $page = min(1000000, max(1, $request->query->getInt('page', 1)));
        $pageSize = min(100, max(1, $request->query->getInt('pageSize', 25)));
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        $list = $this->repo->findFailedPaginated($page, $pageSize, $filters, $hideIp);
        $stats = [
            'byDay' => $this->repo->failedByDay(7),
            'byMonth' => $this->repo->failedByMonth(12),
            'topIps' => $hideIp ? [] : $this->repo->topIps(30, 5),
            'successVsFailed' => $this->repo->successVsFailedByDay(30),
            'byHour' => $this->repo->failedByHourOfDay(7),
            'uniqueIps' => $hideIp ? [] : $this->repo->uniqueIpsByDay(30),
        ];

        return $this->json($list + [
            'hideIp' => $hideIp,
            'stats' => $stats,
            'temporaryPasswordLogins' => $trackEDefaultRepository->findTemporaryLoginCodeLogins(100, $hideIp),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted(SecurityReportVoter::VIEW)]
    #[Route('/simple-ids-data', name: 'admin_security_simple_ids_data', methods: ['GET'], priority: 20)]
    public function simpleIds(Request $request, IdsSecurityReport $report, SharedSecurityReportIpVisibility $ipVisibility): JsonResponse
    {
        $hideIp = $ipVisibility->isHidden();
        $filters = SecurityReportFilters::fromRequest($request, $hideIp, true);
        $page = min(1000000, max(1, $request->query->getInt('page', 1)));
        $pageSize = min(100, max(1, $request->query->getInt('pageSize', 25)));
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        return $this->json($report->page($page, $pageSize, $filters, $hideIp) + [
            'hideIp' => $hideIp,
            'idsEnabled' => $this->idsEnabled,
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/password-strength', name: 'admin_security_password_strength', methods: ['GET', 'POST'], priority: 20)]
    public function passwordStrength(Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            $this->passwordScanActor($request);

            return $this->securityToolPage();
        }

        $this->validateActionToken($request, 'password_strength_action');
        $admin = $this->passwordScanActor($request);
        $session = $request->getSession();
        $action = (string) $request->request->get('action', '');
        $route = 'admin_security_password_strength';
        if (!$this->matchesPasswordScan($request)) {
            return $this->actionResult($request, $route, 'warning', $this->translator->trans('Run a new scan'));
        }

        if ('scan_clear' === $action) {
            $this->clearPasswordStrengthScanSession($request);

            return $this->actionResult($request, $route, 'success', $this->translator->trans('Run a new scan'));
        }

        if (!\in_array($action, ['request_change', 'force_reset', 'disable_accounts'], true)) {
            return $this->actionResult($request, $route, 'warning', $this->translator->trans('Invalid action.'));
        }
        if ('disable_accounts' !== $action && !$this->isSecurityMailConfigured()) {
            return $this->actionResult($request, $route, 'warning', $this->translator->trans('E-mail settings need to be configured'));
        }

        $singleUserId = $request->request->getInt('user_id', 0);
        $selectedUserIds = $request->request->all('user_ids');
        $userIds = $singleUserId > 0 ? [$singleUserId] : $selectedUserIds;
        $userIds = array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): int => (\is_int($id) || \is_string($id)) && ctype_digit((string) $id) ? (int) $id : 0,
            $userIds,
        ), static fn (int $id): bool => $id > 0)));
        if ([] === $userIds) {
            return $this->actionResult($request, $route, 'warning', $this->translator->trans('No users selected.'));
        }
        // Only IDs in this completed scan may be remediated, and weakness and scope are rechecked below.
        if (!$session->get(self::PASSWORD_STRENGTH_SCAN_FINISHED_KEY, false)) {
            return $this->actionResult($request, $route, 'warning', $this->translator->trans('Run a new scan'));
        }
        $foundIds = (array) $session->get(self::PASSWORD_STRENGTH_SCAN_FOUND_KEY, []);
        $eligibleIds = array_values(array_intersect($userIds, $foundIds));
        $weakUsers = $this->weakPasswordChecker->findWeakPasswordUsers($admin, $eligibleIds);
        $processed = 0;
        $removedIds = [];

        foreach ($weakUsers as $weakUser) {
            if ('request_change' === $action && $this->accessUrlScope->canEditUser($admin, $weakUser) && $this->sendPasswordChangeRequest($weakUser)) {
                ++$processed;
            } elseif ('force_reset' === $action && $this->canResetPassword($admin, $weakUser) && $this->forcePasswordReset($admin, $weakUser)) {
                ++$processed;
                $removedIds[] = (int) $weakUser->getId();
            } elseif ('disable_accounts' === $action && $this->canChangeAccount($admin, $weakUser) && $this->accountDisabler->disable($admin, $weakUser)) {
                ++$processed;
                $removedIds[] = (int) $weakUser->getId();
            }
        }

        $session->set(self::PASSWORD_STRENGTH_SCAN_FOUND_KEY, array_values(array_diff($foundIds, $removedIds)));
        $message = \sprintf($this->translator->trans('%s user(s) processed.'), (string) $processed);
        if ($processed !== \count($userIds)) {
            $message .= ' '.$this->translator->trans('Some users were skipped or the operation failed.');
        }

        return $this->actionResult($request, $route, $processed === \count($userIds) ? 'success' : 'warning', $message);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/password-strength-data', name: 'admin_security_password_strength_data', methods: ['GET'], priority: 20)]
    public function passwordStrengthData(Request $request): JsonResponse
    {
        $admin = $this->passwordScanActor($request);
        $session = $request->getSession();
        $finished = (bool) $session->get(self::PASSWORD_STRENGTH_SCAN_FINISHED_KEY, false);
        $users = $finished ? $this->weakPasswordChecker->findUsersByIds((array) $session->get(self::PASSWORD_STRENGTH_SCAN_FOUND_KEY, []), $admin) : [];

        return $this->json([
            'users' => array_map(fn (User $user): array => $this->formatPasswordStrengthUser($user) + [
                'disableAllowed' => $this->canChangeAccount($admin, $user),
                'resetAllowed' => $this->canResetPassword($admin, $user),
                'requestAllowed' => $this->accessUrlScope->canEditUser($admin, $user),
            ], $users),
            'has_scanned' => $finished,
            'scanned_count' => (int) $session->get(self::PASSWORD_STRENGTH_SCAN_OFFSET_KEY, 0),
            'scan_total' => (int) $session->get(self::PASSWORD_STRENGTH_SCAN_TOTAL_KEY, 0),
            'weak_count' => \count($users),
            'csrf_token' => $this->csrfTokenManager->getToken('password_strength_action')->getValue(),
            'scan_filter_user_ids' => implode(',', $this->getPasswordStrengthScanFilterUserIds($request)),
            'mailerConfigured' => $this->isSecurityMailConfigured(),
            'scanId' => $session->get(self::PASSWORD_STRENGTH_SCAN_ID_KEY),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/password-strength/scan-batch', name: 'admin_security_password_strength_scan_batch', methods: ['POST'])]
    public function passwordStrengthScanBatch(Request $request): JsonResponse
    {
        $this->validateActionToken($request, 'password_strength_action');
        $admin = $this->passwordScanActor($request);
        $session = $request->getSession();

        if ($request->request->getBoolean('restart')) {
            $filterUserIds = WeakPasswordScanProgress::parseFilter((string) $request->request->get('user_ids_filter', ''));
            if (null === $filterUserIds) {
                return $this->json(['error' => $this->translator->trans('Invalid user IDs.')], 400, ['Cache-Control' => 'private, no-store']);
            }
            $this->clearPasswordStrengthScanSession($request);
            $session->set(self::PASSWORD_STRENGTH_SCAN_FILTER_IDS_KEY, $filterUserIds);
            $session->set(self::PASSWORD_STRENGTH_SCAN_ID_KEY, bin2hex(random_bytes(16)));
            $bounds = $this->weakPasswordChecker->getScanBounds($admin, $filterUserIds);
            $session->set(self::PASSWORD_STRENGTH_SCAN_TOTAL_KEY, $bounds['total']);
            $session->set(self::PASSWORD_STRENGTH_SCAN_MAX_ID_KEY, $bounds['maxId']);
        } elseif (!$this->matchesPasswordScan($request)) {
            return $this->json(['error' => $this->translator->trans('Run a new scan')], 409, ['Cache-Control' => 'private, no-store']);
        }
        if (!$session->has(self::PASSWORD_STRENGTH_SCAN_MAX_ID_KEY)) {
            return $this->json(['error' => $this->translator->trans('Run a new scan')], 409, ['Cache-Control' => 'private, no-store']);
        }

        $filterUserIds = $this->getPasswordStrengthScanFilterUserIds($request);
        $total = (int) $session->get(self::PASSWORD_STRENGTH_SCAN_TOTAL_KEY, 0);
        $count = (int) $session->get(self::PASSWORD_STRENGTH_SCAN_OFFSET_KEY, 0);
        $cursor = (int) $session->get(self::PASSWORD_STRENGTH_SCAN_CURSOR_KEY, 0);
        $maxId = (int) $session->get(self::PASSWORD_STRENGTH_SCAN_MAX_ID_KEY, 0);
        $foundIds = (array) $session->get(self::PASSWORD_STRENGTH_SCAN_FOUND_KEY, []);
        $finished = (bool) $session->get(self::PASSWORD_STRENGTH_SCAN_FINISHED_KEY, false);
        $scanned = [];
        $weak = [];

        if (!$finished && $cursor < $maxId) {
            $result = $this->weakPasswordChecker->scanUsersAfterId($admin, $filterUserIds, $cursor, $maxId, self::PASSWORD_STRENGTH_SCAN_BATCH_SIZE);
            $scanned = $result['scanned_users'];
            $weak = $result['weak_users'];
            foreach ($weak as $user) {
                $foundIds[] = (int) $user->getId();
            }
        }
        $progress = WeakPasswordScanProgress::advance($total, $count, $cursor, $maxId, $finished, array_map(static fn (User $user): int => (int) $user->getId(), $scanned));
        $cursor = $progress['cursor'];
        $count = $progress['count'];
        $total = $progress['total'];
        $finished = $progress['finished'];
        $foundIds = array_values(array_unique($foundIds));
        $session->set(self::PASSWORD_STRENGTH_SCAN_CURSOR_KEY, $cursor);
        $session->set(self::PASSWORD_STRENGTH_SCAN_OFFSET_KEY, $count);
        $session->set(self::PASSWORD_STRENGTH_SCAN_TOTAL_KEY, $total);
        $session->set(self::PASSWORD_STRENGTH_SCAN_FOUND_KEY, $foundIds);
        $session->set(self::PASSWORD_STRENGTH_SCAN_FINISHED_KEY, $finished);

        return $this->json([
            'finished' => $finished,
            'scanId' => $session->get(self::PASSWORD_STRENGTH_SCAN_ID_KEY),
            'scanned_count' => $count,
            'scan_total' => $total,
            'weak_count' => \count($foundIds),
            'filter_user_ids' => $filterUserIds,
            'scanned_users' => array_map([$this, 'formatPasswordStrengthUser'], $scanned),
            'weak_users' => array_map([$this, 'formatPasswordStrengthUser'], $weak),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted(SecurityReportVoter::VIEW)]
    #[Route('/file-integrity', name: 'admin_security_file_integrity', methods: ['GET'], priority: 20)]
    public function fileIntegrity(): Response
    {
        return $this->securityToolPage();
    }

    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted(SecurityReportVoter::VIEW)]
    #[Route('/file-integrity-data', name: 'admin_security_file_integrity_data', methods: ['GET'], priority: 20)]
    public function fileIntegrityData(): JsonResponse
    {
        $csrfToken = $this->csrfTokenManager->getToken('file_integrity_action')->getValue();
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        $report = $this->fileIntegrityChecker->getLastReport();

        return $this->json([
            'report' => null === $report ? null : FileIntegrityReportView::report($report),
            'has_baseline' => $this->fileIntegrityChecker->hasBaseline(),
            'is_snoozed' => $this->fileIntegrityChecker->isSnoozed(),
            'snooze_until' => $this->fileIntegrityChecker->getSnoozeUntil(),
            'run_status' => FileIntegrityReportView::runStatus($this->fileIntegrityChecker->getRunStatus()),
            'history' => array_map(static fn (array $entry): array => FileIntegrityReportView::report($entry, true), $this->fileIntegrityChecker->getHistory()),
            'is_global_admin' => $this->isGranted('ROLE_GLOBAL_ADMIN'),
            'csrf_token' => $csrfToken,
            'settings_search_url' => $this->generateUrl('chamilo_platform_settings_search', ['keyword' => 'file_integrity_check_notify_admins']),
            'cef_log_url' => $this->generateUrl('admin_security_file_integrity_cef_log'),
            'has_cef_log' => is_file($this->fileIntegrityChecker->getCefLogPath()),
            'project_dir' => $this->getParameter('kernel.project_dir'),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted(SecurityReportVoter::VIEW)]
    #[Route('/file-integrity/cef-log', name: 'admin_security_file_integrity_cef_log', methods: ['GET'])]
    public function fileIntegrityCefLog(): BinaryFileResponse
    {
        $path = $this->fileIntegrityChecker->getCefLogPath();
        if (!is_file($path)) {
            throw $this->createNotFoundException('No file integrity events have been logged yet.');
        }
        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'file_integrity.log');
        $response->headers->set('Content-Type', 'text/plain');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    #[IsGranted('ROLE_GLOBAL_ADMIN')]
    #[IsGranted(SecurityReportVoter::VIEW)]
    #[Route('/file-integrity/action', name: 'admin_security_file_integrity_action', methods: ['POST'])]
    public function fileIntegrityAction(Request $request): Response
    {
        $this->validateActionToken($request, 'file_integrity_action');
        $route = 'admin_security_file_integrity';
        $action = (string) $request->request->get('action', '');
        $currentUser = $this->getUser();
        if (!\in_array($action, ['scan', 'rebaseline', 'pause'], true) || !$currentUser instanceof User) {
            return $this->actionResult($request, $route, 'warning', $this->translator->trans('Invalid action.'));
        }
        if (\in_array($action, ['pause', 'rebaseline'], true)) {
            $password = (string) $request->request->get('admin_password', '');
            if ('' === $password || !$this->userRepository->isPasswordValid($currentUser, $password)) {
                return $this->actionResult($request, $route, 'warning', $this->translator->trans('Incorrect password.'));
            }
        }
        if ('pause' === $action) {
            $this->fileIntegrityChecker->snooze(3600);

            return $this->actionResult($request, $route, 'success', $this->translator->trans('File integrity alerting paused for 1 hour.'));
        }
        if ($this->fileIntegrityChecker->isRunInProgress()) {
            return $this->actionResult($request, $route, 'warning', $this->translator->trans('A scan is already running. Please wait for it to finish before starting another one.'));
        }
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        set_time_limit(0);

        try {
            if ('rebaseline' === $action) {
                $count = $this->fileIntegrityChecker->generateBaseline();

                return $this->actionResult($request, $route, 'success', \sprintf($this->translator->trans('New baseline established: %s files.'), (string) $count));
            }
            $report = $this->fileIntegrityChecker->scan((int) $currentUser->getId());
        } catch (RuntimeException) {
            return $this->actionResult($request, $route, 'warning', $this->translator->trans('An error occurred'));
        }
        if ($report['scanIncomplete']) {
            return $this->actionResult($request, $route, 'warning', $this->translator->trans('The scan stopped early because a subdirectory could not be read (check file permissions). Results below may be partial.'));
        }
        if ($this->fileIntegrityChecker->hasDrift($report) || $report['gitConfigChanged']) {
            return $this->actionResult($request, $route, 'warning', $this->translator->trans('Scan complete: changes were detected.'));
        }

        return $this->actionResult($request, $route, 'success', $this->translator->trans('Scan complete: no changes were detected.'));
    }

    private function securityToolPage(): Response
    {
        $response = $this->render('@ChamiloCore/Layout/no_layout.html.twig', ['content' => '']);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private function validateActionToken(Request $request, string $id): void
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken($id, (string) $request->request->get('_token', '')))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    private function actionResult(Request $request, string $route, string $severity, string $message): Response
    {
        if ($request->isXmlHttpRequest()) {
            return $this->json(['severity' => $severity, 'message' => $message], 200, ['Cache-Control' => 'private, no-store']);
        }
        $this->addFlash($severity, $message);

        return new RedirectResponse($this->generateUrl($route), Response::HTTP_SEE_OTHER);
    }

    private function passwordScanActor(Request $request): User
    {
        $actor = $this->getUser();
        if (!$actor instanceof User || !$actor->isActive() || $actor->getLocked() || $actor->getExpired()
            || (!$actor->isAdmin() && !$actor->isSuperAdmin()) || $this->studentView->isActive()) {
            throw $this->createAccessDeniedException();
        }
        $url = $this->accessUrlHelper->getCurrent();
        if (null === $url || null === $url->getId() || 1 !== $url->getActive() || $url->isLoginOnly()
            || ($this->accessUrlHelper->isMultiple() && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')) {
            throw $this->createAccessDeniedException();
        }
        $owner = $actor->getId().':'.$url->getId();
        if ($owner !== $request->getSession()->get(self::PASSWORD_STRENGTH_SCAN_OWNER_KEY)) {
            $this->clearPasswordStrengthScanSession($request);
            $request->getSession()->set(self::PASSWORD_STRENGTH_SCAN_OWNER_KEY, $owner);
        }

        return $actor;
    }

    private function matchesPasswordScan(Request $request): bool
    {
        $id = $request->getSession()->get(self::PASSWORD_STRENGTH_SCAN_ID_KEY);

        return \is_string($id) && '' !== $id && hash_equals($id, (string) $request->request->get('scan_id', ''));
    }

    private function canChangeAccount(User $actor, User $target): bool
    {
        if (!$this->accountDisabler->canDisable($actor, $target)) {
            return false;
        }
        // Credentials and activation are global to the account. An overlapping portal is not enough.
        $managed = $actor->hasRole('ROLE_GLOBAL_ADMIN') ? $this->accessUrlScope->getManagedUrlIds($actor) : [];
        if (null === $managed) {
            return true;
        }
        if (!$actor->hasRole('ROLE_GLOBAL_ADMIN')) {
            foreach ($actor->getPortals() as $relation) {
                $managed[] = (int) $relation->getUrl()?->getId();
            }
        }
        foreach ($target->getPortals() as $relation) {
            if (!\in_array((int) $relation->getUrl()?->getId(), $managed, true)) {
                return false;
            }
        }

        return !$target->getPortals()->isEmpty();
    }

    private function canResetPassword(User $actor, User $target): bool
    {
        $url = $this->accessUrlHelper->getCurrent();

        return $this->canChangeAccount($actor, $target) && null !== $url
            && \in_array(UserAuthSource::PLATFORM, $target->getAuthSourcesAuthentications($url), true);
    }

    private function isSecurityMailConfigured(): bool
    {
        return 'null://null' !== $this->transportSelector->getMainDsn();
    }

    /**
     * @return array{id: int, name: string, username: string, email: string}
     */
    private function formatPasswordStrengthUser(User $user): array
    {
        return [
            'id' => (int) $user->getId(),
            'name' => trim($user->getFirstname().' '.$user->getLastname()),
            'username' => (string) $user->getUsername(),
            'email' => (string) $user->getEmail(),
        ];
    }

    private function sendPasswordChangeRequest(User $user): bool
    {
        if (empty($user->getEmail())) {
            return false;
        }

        $platformTitle = $this->getPlatformTitle();
        $adminName = $this->getCurrentAdminName();
        $resetUrl = $this->generateUrl(
            'app_forgot_password_request',
            [],
            UrlGeneratorInterface::ABSOLUTE_URL
        );

        $subject = \sprintf(
            $this->translator->trans('[%s] Please change your password'),
            $platformTitle
        );

        $body = \sprintf(
            $this->translator->trans("Dear %s,\n\nOur security enforcing process shows you use a password that is commonly used on the internet, which means your account could easily be stolen. It is probably a simple sequence or a very common word, we don't really know (we cannot see your password), but we ask you to please connect to the platform and request a password change. You can follow the link here: %s to do that now.\n\nPlease note we will never ask for your password in this process. You just enter your username or e-mail and we send you a link. If you are asked to introduce your existing password to do that, someone is probably trying to do Phishing on your account. Be safe, change your password now!\n\n%s\n%s"),
            $user->getFirstname(),
            $resetUrl,
            $adminName,
            $platformTitle
        );

        return $this->sendSecurityMail($user, $subject, $body);
    }

    private function forcePasswordReset(User $actor, User $user): bool
    {
        if (empty($user->getEmail()) || !$this->isSecurityMailConfigured()) {
            return false;
        }

        return $this->passwordResetTransaction->run($user, function () use ($actor, $user): bool {
            if (!$this->canResetPassword($actor, $user) || [] === $this->weakPasswordChecker->findWeakPasswordUsers($actor, [(int) $user->getId()])) {
                return false;
            }
            $newPassword = $this->generateSecurePassword();
            $user->setPlainPassword($newPassword)->setPasswordUpdatedAt(new DateTimeImmutable());
            $this->temporaryPasswordPolicy->issue($user);
            $this->userRepository->updateUser($user);

            $platformTitle = $this->getPlatformTitle();
            $adminName = $this->getCurrentAdminName();

            $subject = \sprintf(
                $this->translator->trans('[%s] Your password has been reset'),
                $platformTitle
            );

            $body = \sprintf(
                $this->translator->trans("Dear %s,\n\nOur security enforcing process flagged you as using a password that is commonly used on the internet, which means your account could easily be stolen. As a prevention measure, we have decided to initiate a password reset process. Your new, automatically generated password is now:\n\n%s\n\nPlease login to the platform soon (using this new password) to set your own, personal and secure, password.\n\nBe safe.\n\n%s\n%s"),
                $user->getFirstname(),
                $newPassword,
                $adminName,
                $platformTitle
            );

            return $this->sendSecurityMail($user, $subject, $body);
        });
    }

    private function sendSecurityMail(User $user, string $subject, string $body): bool
    {
        $recipientName = trim($user->getFirstname().' '.$user->getLastname());
        $safeBody = nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));

        $senderName = $this->settingsManager->getSetting('mail.mailer_from_name', true);
        $senderEmail = $this->settingsManager->getSetting('mail.mailer_from_email', true);

        try {
            return api_mail_html(
                $recipientName,
                $user->getEmail(),
                $subject,
                $safeBody,
                $senderName,
                $senderEmail
            );
        } catch (Throwable) {
            return false;
        }
    }

    private function generateSecurePassword(): string
    {
        $requirements = Security::getPasswordRequirements()['min'];

        $lowercaseCharacters = 'abcdefghijkmnopqrstuvwxyz';
        $uppercaseCharacters = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $digitCharacters = '23456789';
        $specialCharacters = '!@#$%&*-_?';
        $allCharacters = $lowercaseCharacters.$uppercaseCharacters.$digitCharacters.$specialCharacters;

        $characters = [];

        $this->addRequiredCharacters(
            $characters,
            $lowercaseCharacters,
            max(1, (int) $requirements['lowercase'])
        );
        $this->addRequiredCharacters(
            $characters,
            $uppercaseCharacters,
            max(1, (int) $requirements['uppercase'])
        );
        $this->addRequiredCharacters(
            $characters,
            $digitCharacters,
            max(1, (int) $requirements['numeric'])
        );
        $this->addRequiredCharacters(
            $characters,
            $specialCharacters,
            max(1, (int) $requirements['specials'])
        );

        $minimumLength = max(16, (int) $requirements['length'], \count($characters));

        while (\count($characters) < $minimumLength) {
            $characters[] = $this->pickRandomCharacter($allCharacters);
        }

        for ($i = \count($characters) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$characters[$i], $characters[$j]] = [$characters[$j], $characters[$i]];
        }

        return implode('', $characters);
    }

    /**
     * @param string[] $characters
     */
    private function addRequiredCharacters(array &$characters, string $source, int $amount): void
    {
        for ($i = 0; $i < $amount; $i++) {
            $characters[] = $this->pickRandomCharacter($source);
        }
    }

    private function pickRandomCharacter(string $characters): string
    {
        return $characters[random_int(0, \strlen($characters) - 1)];
    }

    private function getCurrentAdminName(): string
    {
        $admin = $this->getUser();

        if ($admin instanceof User) {
            $name = trim($admin->getFirstname().' '.$admin->getLastname());

            if ('' !== $name) {
                return $name;
            }
        }

        $senderName = (string) $this->settingsManager->getSetting('mail.mailer_from_name', true);

        return '' !== trim($senderName) ? $senderName : 'Administrator';
    }

    private function getPlatformTitle(): string
    {
        $platformTitle = (string) $this->settingsManager->getSetting('platform.site_name', true);

        if ('' === trim($platformTitle)) {
            $platformTitle = (string) $this->settingsManager->getSetting('siteName', true);
        }

        return '' !== trim($platformTitle) ? $platformTitle : 'Chamilo';
    }

    /**
     * @return int[]
     */
    private function getPasswordStrengthScanFilterUserIds(Request $request): array
    {
        return $request->getSession()->get(self::PASSWORD_STRENGTH_SCAN_FILTER_IDS_KEY, []);
    }

    private function clearPasswordStrengthScanSession(Request $request): void
    {
        $session = $request->getSession();
        $session->remove(self::PASSWORD_STRENGTH_SCAN_FOUND_KEY);
        $session->remove(self::PASSWORD_STRENGTH_SCAN_OFFSET_KEY);
        $session->remove(self::PASSWORD_STRENGTH_SCAN_TOTAL_KEY);
        $session->remove(self::PASSWORD_STRENGTH_SCAN_FILTER_IDS_KEY);
        $session->remove(self::PASSWORD_STRENGTH_SCAN_CURSOR_KEY);
        $session->remove(self::PASSWORD_STRENGTH_SCAN_MAX_ID_KEY);
        $session->remove(self::PASSWORD_STRENGTH_SCAN_FINISHED_KEY);
        $session->remove(self::PASSWORD_STRENGTH_SCAN_ID_KEY);
    }
}
