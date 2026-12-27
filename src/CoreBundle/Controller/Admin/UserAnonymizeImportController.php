<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Admin\UserAnonymizeImportFile;
use Chamilo\CoreBundle\Service\Admin\UserAnonymizeImportService;
use Chamilo\CoreBundle\Service\Admin\UserImportFile;
use Chamilo\CoreBundle\Service\Admin\UserImportJobCodec;
use Chamilo\CoreBundle\Settings\SettingsManager;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const JSON_THROW_ON_ERROR;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
final class UserAnonymizeImportController extends AbstractController
{
    private const int BATCH_SIZE = 10;
    private const int STATE_LIFETIME = 7200;

    public function __construct(
        private readonly UserAnonymizeImportService $anonymization,
        private readonly UserImportJobCodec $codec,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlRepository $urls,
        private readonly SettingsManager $settings,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        private readonly CidReqHelper $cidReqHelper,
    ) {}

    #[Route('/admin/user-anonymize-import-data', name: 'admin_user_anonymize_import_data', methods: ['GET'], priority: 10)]
    public function data(Request $request): JsonResponse
    {
        [$actor, $url, $key] = $this->scope($request);
        $job = $this->load($request, $key, $actor, $url);

        return $this->response(['job' => null === $job ? null : $this->summary($job)]);
    }

    #[Route('/admin/user-anonymize-import-data', name: 'admin_user_anonymize_import_preview', methods: ['POST'], priority: 10)]
    public function preview(Request $request): JsonResponse
    {
        [$actor, $url, $key] = $this->scope($request);
        $this->assertParameters($request, []);
        if (null !== $this->load($request, $key, $actor, $url)) {
            return $this->error('Finish or cancel the previous import before starting a new one.', 409);
        }
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile || !$file->isValid() || 'txt' !== strtolower($file->getClientOriginalExtension()) || ['import_file'] !== array_keys($request->files->all())) {
            return $this->error('Please select a plain text (.txt) file.');
        }

        try {
            $entries = $this->anonymization->prepare(UserAnonymizeImportFile::read($file->getPathname()), $actor, $url, $this->isGranted('ROLE_ADMIN'));
            if (\strlen(json_encode($entries, JSON_THROW_ON_ERROR)) > UserImportFile::MAX_BYTES) {
                return $this->error('The import data is too large. Split the file into smaller batches.');
            }
        } catch (InvalidArgumentException $exception) {
            return $this->error($exception->getMessage());
        } catch (Throwable) {
            return $this->error('An error occurred. Please try again.', 500);
        }
        $job = [
            'id' => bin2hex(random_bytes(16)),
            'actor' => $actor->getId(),
            'portal' => $url->getId(),
            'filename' => mb_substr($file->getClientOriginalName(), 0, 255),
            'confirmed' => false,
            'cancelled' => false,
            'blocked' => false,
            'renameSessions' => false,
            'cursor' => 0,
            'entries' => $entries,
            'submitted' => \count($entries),
            'pending' => [],
            'results' => [],
        ];
        $job['total'] = \count(array_filter($entries, static fn (array $entry): bool => 'eligible' === $entry['status']));
        $this->store($request, $key, $job);

        return $this->response(['job' => $this->summary($job)]);
    }

    #[Route('/admin/user-anonymize-import-confirm', name: 'admin_user_anonymize_import_confirm', methods: ['POST'], priority: 10)]
    public function confirm(Request $request): JsonResponse
    {
        [$actor, $url, $key] = $this->scope($request);
        $this->assertParameters($request, ['jobId', 'confirmed', 'anonymize_sessions']);
        $job = $this->load($request, $key, $actor, $url);
        if (null === $job || $job['id'] !== $request->request->getString('jobId') || $job['confirmed'] || 0 === $job['total']) {
            return $this->error('The import session has changed. Reload the page.', 409);
        }
        if ('1' !== $request->request->getString('confirmed') || !\in_array($request->request->getString('anonymize_sessions'), ['0', '1'], true)) {
            return $this->error('Please confirm the irreversible operation.');
        }
        // Confirmation never accepts usernames or user IDs from the browser.
        $job['confirmed'] = true;
        $job['pending'] = array_values(array_filter($job['entries'], static fn (array $entry): bool => 'eligible' === $entry['status']));
        $job['entries'] = [];
        $job['renameSessions'] = '1' === $request->request->getString('anonymize_sessions');
        $this->store($request, $key, $job);

        return $this->response(['job' => $this->summary($job)]);
    }

    #[Route('/admin/user-anonymize-import-process', name: 'admin_user_anonymize_import_process', methods: ['POST'], priority: 10)]
    public function process(Request $request): JsonResponse
    {
        [$actor, $url, $key] = $this->scope($request);
        $this->assertParameters($request, ['jobId', 'cursor']);
        $job = $this->load($request, $key, $actor, $url);
        if (null === $job || $job['id'] !== $request->request->getString('jobId') || !$job['confirmed'] || $job['blocked']) {
            return $this->error('The import session has changed. Reload the page.', 409);
        }
        if ($job['cursor'] !== $request->request->getInt('cursor', -1) || [] === $job['pending']) {
            return $this->response(['job' => $this->summary($job)]);
        }
        $admin = $this->isGranted('ROLE_ADMIN');
        // Existing session locking serializes requests from the same browser session.
        // Recheck target ID, username and permissions under a database lock as well.
        foreach (\array_slice($job['pending'], 0, self::BATCH_SIZE) as $entry) {
            try {
                $result = $this->anonymization->execute($entry, $actor, $url, $admin, $job['renameSessions']);
            } catch (Throwable) {
                // Do not expose exception messages, old/new identity pairs or personal data.
                $this->logger->error('Bulk user anonymization stopped after an uncertain operation.', ['actorId' => $actor->getId()]);
                $result = [
                    'line' => $entry['line'],
                    'username' => $entry['username'],
                    'status' => 'uncertain',
                    'message' => 'Anonymization failed or could not be fully verified. Check the account before continuing.',
                    'sessionsRenamed' => 0,
                    'sessionsSkipped' => 0,
                ];
                $job['blocked'] = true;
            }
            ++$job['cursor'];
            $job['results'][] = $result;
            array_shift($job['pending']);
            if ($job['blocked']) {
                break;
            }
        }
        $this->store($request, $key, $job);

        return $this->response(['job' => $this->summary($job)]);
    }

    #[Route('/admin/user-anonymize-import-cancel', name: 'admin_user_anonymize_import_cancel', methods: ['POST'], priority: 10)]
    public function cancel(Request $request): JsonResponse
    {
        [$actor, $url, $key] = $this->scope($request);
        $this->assertParameters($request, ['jobId', 'cursor']);
        $job = $this->load($request, $key, $actor, $url);
        if (null === $job || $job['id'] !== $request->request->getString('jobId') || !$job['confirmed'] || $job['cursor'] !== $request->request->getInt('cursor', -1) || [] === $job['pending']) {
            return $this->error('The import session has changed. Reload the page.', 409);
        }
        $job['pending'] = [];
        $job['cancelled'] = true;
        $this->store($request, $key, $job);

        return $this->response(['job' => $this->summary($job)]);
    }

    #[Route('/admin/user-anonymize-import-dismiss', name: 'admin_user_anonymize_import_dismiss', methods: ['POST'], priority: 10)]
    public function dismiss(Request $request): JsonResponse
    {
        [$actor, $url, $key] = $this->scope($request);
        $this->assertParameters($request, ['jobId']);
        $job = $this->load($request, $key, $actor, $url);
        if (null === $job) {
            return $this->response(['job' => null]);
        }
        if ($job['id'] !== $request->request->getString('jobId') || ($job['confirmed'] && [] !== $job['pending'])) {
            return $this->error('The import session has changed. Reload the page.', 409);
        }
        $request->getSession()->remove($key);

        return $this->response(['job' => null]);
    }

    /**
     * @return array{User, AccessUrl, string}
     */
    private function scope(Request $request): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrlHelper->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId() || 1 !== $url->getActive() || $url->isLoginOnly() || !$this->urls->isUrlActiveForUser($url, $actor) || $actor->getId() !== (int) api_get_user_id()) {
            throw $this->createAccessDeniedException();
        }
        // Anonymization requires the same delegation as individual anonymization.
        if (!$this->isGranted('ROLE_ADMIN') && 'true' !== $this->settings->getSetting('session.allow_delete_user_for_session_admin')) {
            throw $this->createAccessDeniedException();
        }
        if ($this->accessUrlHelper->isMultiple() && ($url->getUrl() !== $request->getSchemeAndHttpHost().'/' || $url->getId() !== (int) api_get_current_access_url_id())) {
            throw $this->createAccessDeniedException();
        }
        if (0 !== (int) $this->cidReqHelper->getSessionId()) {
            throw new BadRequestHttpException('Unexpected course session context.');
        }

        return [$actor, $url, 'admin_user_anonymize_import_'.$actor->getId().'_'.$url->getId()];
    }

    /**
     * @param list<string> $allowed
     */
    private function assertParameters(Request $request, array $allowed): void
    {
        if ([] !== array_diff(array_keys($request->request->all()), $allowed)) {
            throw new BadRequestHttpException('Unexpected import parameters.');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function load(Request $request, string $key, User $actor, AccessUrl $url): ?array
    {
        $session = $request->getSession();
        $value = $session->get($key);
        if (!\is_string($value)) {
            return null;
        }

        try {
            $job = $this->codec->decode($value);
        } catch (InvalidArgumentException) {
            $session->remove($key);

            return null;
        }
        if (($job['actor'] ?? null) !== $actor->getId() || ($job['portal'] ?? null) !== $url->getId() || ($job['expiresAt'] ?? 0) < time()) {
            $session->remove($key);

            return null;
        }

        return $job;
    }

    /**
     * @param array<string, mixed> $job
     */
    private function store(Request $request, string $key, array $job): void
    {
        $job['expiresAt'] = time() + self::STATE_LIFETIME;
        $request->getSession()->set($key, $this->codec->encode($job));
    }

    /**
     * @param array<string, mixed> $job
     *
     * @return array<string, mixed>
     */
    private function summary(array $job): array
    {
        // Never expose target IDs, session IDs or the new pseudonym. Keep the
        // original upload identifiers only in the temporary preview and results.
        $entries = [];
        foreach ($job['entries'] as $entry) {
            $entries[] = [
                'line' => $entry['line'],
                'username' => $entry['username'],
                'status' => $entry['status'],
                'message' => '' === $entry['message'] ? '' : $this->translator->trans($entry['message']),
                'sessionsEligible' => \count($entry['sessionIds']),
                'sessionsSkipped' => $entry['sessionsSkipped'],
            ];
        }
        $results = [];
        foreach ($job['results'] as $result) {
            $results[] = [
                'line' => $result['line'],
                'username' => $result['username'],
                'status' => $result['status'],
                'message' => $this->translator->trans($result['message']),
                'sessionsRenamed' => $result['sessionsRenamed'],
                'sessionsSkipped' => $result['sessionsSkipped'],
            ];
        }

        return [
            'id' => $job['id'],
            'filename' => $job['filename'],
            'confirmed' => $job['confirmed'],
            'cancelled' => $job['cancelled'],
            'blocked' => $job['blocked'],
            'renameSessions' => $job['renameSessions'],
            'submitted' => $job['submitted'],
            'total' => $job['total'],
            'excluded' => $job['submitted'] - $job['total'],
            'cursor' => $job['cursor'],
            'complete' => $job['confirmed'] && [] === $job['pending'],
            'anonymized' => \count(array_filter($results, static fn (array $result): bool => 'success' === $result['status'])),
            'entries' => $job['confirmed'] ? [] : $entries,
            'results' => $results,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }

    private function error(string $message, int $status = 400): JsonResponse
    {
        return $this->response(['error' => $this->translator->trans($message)], $status);
    }
}
