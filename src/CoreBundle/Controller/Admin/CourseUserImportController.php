<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Admin\CourseUserImportFile;
use Chamilo\CoreBundle\Service\Admin\CourseUserImportService;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

use const JSON_THROW_ON_ERROR;

#[IsGranted('ROLE_ADMIN')]
final class CourseUserImportController extends AbstractController
{
    public function __construct(
        private readonly CourseUserImportService $import,
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
        private readonly CidReqHelper $cidReqHelper,
    ) {}

    #[Route('/admin/course-user-import-data', name: 'admin_course_user_import_data', methods: ['POST'], priority: 10)]
    public function upload(Request $request): JsonResponse
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || null === $url || 1 !== $url->getActive() || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || api_get_user_id() !== $actor->getId() || api_get_current_access_url_id() !== $url->getId()) {
            throw $this->createAccessDeniedException();
        }
        if (0 !== (int) $this->cidReqHelper->getSessionId()) {
            return $this->response(['error' => 'Leave the course session before enrolling users.'], 409);
        }
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile || !$file->isValid() || 'csv' !== strtolower($file->getClientOriginalExtension())) {
            return $this->response(['error' => 'You must import a file corresponding to the selected format'], 400);
        }

        try {
            $records = CourseUserImportFile::read($file->getPathname());
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $exception->getMessage()], 400);
        }
        $subscribe = $request->request->getBoolean('subscribe');
        $unsubscribe = $request->request->getBoolean('unsubscribe');
        $mode = $request->request->getString('mode');
        if ((!$subscribe && !$unsubscribe) || !\in_array($mode, ['preview', 'apply'], true)) {
            return $this->response(['error' => 'Select at least one import action.'], 400);
        }
        $fileHash = hash_file('sha256', $file->getPathname());
        if (false === $fileHash) {
            return $this->response(['error' => 'Invalid import state.'], 400);
        }
        // Use the same bulk enrollment lock as CourseEnrollmentController (04C).
        // Other enrollment entrypoints do not participate in this lock.
        $connection = $this->em->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $key = hash('sha256', 'chamilo:admin-course-enrollment:'.($mysql ? (string) $connection->fetchOne('SELECT DATABASE()') : serialize($connection->getParams())));
        $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
        $acquired = $mysql ? 1 === (int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire();
        if (!$acquired) {
            return $this->response(['error' => 'Another course enrollment is in progress. Please try again later.'], 409);
        }

        try {
            // The legacy lifecycle needs the authenticated session and may write to it.
            // Keep the session open; there is no automatic retry or background job.
            set_time_limit(0);

            $plan = $this->import->plan($records, $url->getId(), $subscribe, $unsubscribe);
            if (!$plan['validated']) {
                if ('apply' === $mode) {
                    return $this->response(['error' => 'Enrollment state changed. Preview the file again.'], 409);
                }

                return $this->response($plan);
            }
            // This is an approval token, not a CSRF token. Bind the exact file, actions,
            // plan, authenticated actor, portal and session to a short-lived signature.
            $context = [$actor->getId(), $url->getId(), $request->getSession()->getId(), $fileHash, $subscribe, $unsubscribe, $plan['results']];
            if ('preview' === $mode) {
                $expires = time() + 900;
                $plan['token'] = $expires.'.'.$this->sign($context, $expires);

                return $this->response($plan);
            }
            $token = $request->request->getString('token');
            $parts = explode('.', $token, 2);
            if (2 !== \count($parts) || !preg_match('/^[0-9]{10}$/D', $parts[0]) || !preg_match('/^[a-f0-9]{64}$/D', $parts[1])) {
                return $this->response(['error' => 'Enrollment state changed. Preview the file again.'], 409);
            }
            $expires = (int) $parts[0];
            if ($expires < time() || $expires > time() + 900 || !hash_equals($this->sign($context, $expires), $parts[1])) {
                return $this->response(['error' => 'Enrollment state changed. Preview the file again.'], 409);
            }

            return $this->response(['validated' => true, 'results' => $this->import->apply($plan['results'], $url->getId())]);
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $exception->getMessage()], 400);
        } catch (Throwable $exception) {
            $this->logger->error('Course user CSV import failed.', ['exception' => $exception]);

            return $this->response(['error' => 'Enrollment failed. Check the course list before retrying.'], 500);
        } finally {
            if ($mysql) {
                $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            } else {
                $lock->release();
            }
        }
    }

    private function sign(array $context, int $expires): string
    {
        return hash_hmac('sha256', json_encode(['chamilo.admin.course-user-import.v1', $expires, $context], JSON_THROW_ON_ERROR), $this->secret);
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
