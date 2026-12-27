<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Admin\UserImportFile;
use Chamilo\CoreBundle\Service\Admin\UserImportJobCodec;
use Chamilo\CoreBundle\Service\Admin\UserImportService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use InvalidArgumentException;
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

use const FILTER_VALIDATE_BOOL;
use const JSON_THROW_ON_ERROR;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
final class UserImportController extends AbstractController
{
    private const int BATCH_SIZE = 50;
    private const int STATE_LIFETIME = 7200;

    public function __construct(
        private readonly UserImportService $import,
        private readonly UserImportJobCodec $codec,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlRepository $urls,
        private readonly UserRepository $users,
        private readonly AuthenticationConfigHelper $auth,
        private readonly SettingsManager $settings,
        private readonly TranslatorInterface $translator,
        private readonly CidReqHelper $cidReqHelper,
    ) {}

    #[Route('/admin/user-import-data', name: 'admin_user_import_data', methods: ['GET'], priority: 10)]
    public function data(Request $request): JsonResponse
    {
        [$actor, $url, $key] = $this->scope($request);
        $options = $this->settings->getDecodedSetting('profile.user_import_settings');
        $sendMail = \is_array($options) && \is_array($options['options'] ?? null) && filter_var($options['options']['send_mail_default_option'] ?? false, FILTER_VALIDATE_BOOL);
        $job = $this->load($request, $key, $actor, $url);

        return $this->response([
            'sendMailDefault' => $sendMail,
            'firstnameRequired' => !\in_array($this->settings->getSetting('registration.firstname_required'), [false, 'false', 0, '0'], true),
            'emailRequired' => $this->import->emailRequired(),
            'authSources' => $this->auth->getAuthSourceAuthentications($url),
            'extraFields' => array_keys($this->import->extraFields($this->isGranted('ROLE_ADMIN'))),
            'redirectionEnabled' => $this->isGranted('ROLE_ADMIN') && $this->import->enabled('workflows.plugin_redirection_enabled'),
            'job' => null === $job ? null : $this->summary($job),
        ]);
    }

    #[Route('/admin/user-import-data', name: 'admin_user_import_start', methods: ['POST'], priority: 10)]
    public function start(Request $request): JsonResponse
    {
        [$actor, $url, $key] = $this->scope($request);
        $this->assertParameters($request, ['file_type', 'sendMail', 'check_unique_email', 'resume_import']);
        $previous = $this->load($request, $key, $actor, $url);
        if (null !== $previous && [] !== $previous['pending']) {
            return $this->error('Finish or cancel the previous import before starting a new one.', 409);
        }
        $format = $request->request->getString('file_type', 'csv');
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile || !$file->isValid() || !\in_array($format, ['csv', 'xml'], true) || strtolower($file->getClientOriginalExtension()) !== $format) {
            return $this->error('You must import a file corresponding to the selected format');
        }

        try {
            $rows = UserImportFile::read($file->getPathname(), $format);
        } catch (InvalidArgumentException $exception) {
            return $this->error($exception->getMessage());
        }

        try {
            $rows = $this->import->prepare($rows);
            $pending = [];
            $seen = [];
            foreach ($rows as $row) {
                $canonical = $this->users->canonicalize($row['UserName'] ?? '');
                $duplicate = '' !== $canonical && isset($seen[$canonical]);
                $seen[$canonical] = true;
                $pending[] = ['row' => $row, 'duplicate' => $duplicate];
            }
            if (\strlen(json_encode($pending, JSON_THROW_ON_ERROR)) > UserImportFile::MAX_BYTES) {
                return $this->error('The import data is too large. Split the file into smaller batches.');
            }
        } catch (Throwable) {
            return $this->error('An error occurred. Please try again.', 500);
        }
        $job = [
            'id' => bin2hex(random_bytes(16)),
            'actor' => $actor->getId(),
            'portal' => $url->getId(),
            'filename' => mb_substr($file->getClientOriginalName(), 0, 255),
            'date' => gmdate('c'),
            'expiresAt' => time() + self::STATE_LIFETIME,
            'sendMail' => $request->request->getBoolean('sendMail'),
            'uniqueEmail' => $request->request->getBoolean('check_unique_email'),
            'resume' => $request->request->getBoolean('resume_import'),
            'total' => \count($pending),
            'cursor' => 0,
            'pending' => $pending,
            'results' => [],
            'cancelled' => false,
            'paused' => false,
        ];
        // Commit the stable usernames to the session before a subsequent request can create accounts.
        $this->store($request, $key, $job);

        return $this->response(['job' => $this->summary($job)]);
    }

    #[Route('/admin/user-import-process', name: 'admin_user_import_process', methods: ['POST'], priority: 10)]
    public function process(Request $request): JsonResponse
    {
        [$actor, $url, $key] = $this->scope($request);
        $this->assertParameters($request, ['jobId', 'cursor']);
        $job = $this->load($request, $key, $actor, $url);
        if (null === $job || $job['id'] !== $request->request->getString('jobId')) {
            return $this->error('The import session has expired. Please select the file again.', 409);
        }
        // The native/PDO session handler serializes requests for this session. A stale
        // click or repeated request must not advance another batch or send another mail.
        if ($job['cursor'] !== $request->request->getInt('cursor', -1) || [] === $job['pending']) {
            return $this->response(['job' => $this->summary($job)]);
        }
        if (0 !== (int) $this->cidReqHelper->getSessionId()) {
            throw new BadRequestHttpException('Unexpected course session context.');
        }
        $admin = $this->isGranted('ROLE_ADMIN');
        $fields = $this->import->extraFields($admin);
        $batch = \array_slice($job['pending'], 0, self::BATCH_SIZE);
        $job['paused'] = false;
        foreach ($batch as $record) {
            $row = $record['row'];
            if ($record['duplicate']) {
                $result = [
                    'username' => mb_substr($row['UserName'] ?? '', 0, 255),
                    'name' => mb_substr(trim(($row['FirstName'] ?? '').' '.($row['LastName'] ?? '')), 0, 511),
                    'email' => mb_substr($row['Email'] ?? '', 0, 255),
                    'status' => 'error',
                    'messages' => [$this->translator->trans('Login is used twice')],
                    'userId' => null,
                ];
            } else {
                $result = $this->import->importRow($row, $url, $actor, $admin, $job['sendMail'], $job['uniqueEmail'], $fields);
            }
            $job['cursor']++;
            $result['record'] = $job['cursor'];
            $job['results'][] = $result;
            array_shift($job['pending']);
            if ('uncertain' === $result['status']) {
                $job['paused'] = true;

                break;
            }
        }
        $this->store($request, $key, $job);

        return $this->response(['job' => $this->summary($job)]);
    }

    #[Route('/admin/user-import-dismiss', name: 'admin_user_import_dismiss', methods: ['POST'], priority: 10)]
    public function dismiss(Request $request): JsonResponse
    {
        [$actor, $url, $key] = $this->scope($request);
        $this->assertParameters($request, ['jobId']);
        $job = $this->load($request, $key, $actor, $url);
        if (null === $job) {
            return $this->response(['job' => null]);
        }
        if ($job['id'] !== $request->request->getString('jobId') || [] !== $job['pending']) {
            return $this->error('The import session has changed. Reload the page.', 409);
        }
        $request->getSession()->remove($key);

        return $this->response(['job' => null]);
    }

    #[Route('/admin/user-import-cancel', name: 'admin_user_import_cancel', methods: ['POST'], priority: 10)]
    public function cancel(Request $request): JsonResponse
    {
        [$actor, $url, $key] = $this->scope($request);
        $this->assertParameters($request, ['jobId', 'cursor']);
        $job = $this->load($request, $key, $actor, $url);
        if (null === $job || $job['id'] !== $request->request->getString('jobId') || $job['cursor'] !== $request->request->getInt('cursor', -1)) {
            return $this->error('The import session has changed. Reload the page.', 409);
        }
        $job['pending'] = [];
        $job['cancelled'] = true;
        $this->store($request, $key, $job);

        return $this->response(['job' => $this->summary($job)]);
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
        if (!$this->isGranted('ROLE_ADMIN') && $this->import->enabled('session.limit_session_admin_role')) {
            throw $this->createAccessDeniedException();
        }
        if ($this->accessUrlHelper->isMultiple() && ($url->getUrl() !== $request->getSchemeAndHttpHost().'/' || $url->getId() !== (int) api_get_current_access_url_id())) {
            throw $this->createAccessDeniedException();
        }

        return [$actor, $url, 'admin_user_import_'.$actor->getId().'_'.$url->getId()];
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

    /** @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function summary(array $job): array
    {
        // Explicit allowlist. The encrypted state contains the pending upload and must never be returned.
        return [
            'id' => $job['id'],
            'filename' => $job['filename'],
            'date' => $job['date'],
            'sendMail' => $job['sendMail'],
            'uniqueEmail' => $job['uniqueEmail'],
            'resume' => $job['resume'],
            'total' => $job['total'],
            'cursor' => $job['cursor'],
            'created' => \count(array_filter($job['results'], static fn (array $result): bool => null !== $result['userId'])),
            'complete' => [] === $job['pending'],
            'cancelled' => $job['cancelled'],
            'paused' => $job['paused'] ?? false,
            'results' => $job['results'],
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
