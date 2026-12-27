<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Admin\CourseCsvImportFile;
use Chamilo\CoreBundle\Service\Admin\CourseCsvImportService;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

#[IsGranted('ROLE_ADMIN')]
final class CourseImportController extends AbstractController
{
    public function __construct(
        private readonly CourseCsvImportService $import,
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly LoggerInterface $logger,
        private readonly CidReqHelper $cidReqHelper,
    ) {}

    #[Route('/admin/course-import-data', name: 'admin_course_import_data', methods: ['POST'], priority: 10)]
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
            return $this->response(['error' => 'Leave the course session before importing courses.'], 409);
        }
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile || !$file->isValid() || 'csv' !== strtolower($file->getClientOriginalExtension())) {
            return $this->response(['error' => 'You must import a file corresponding to the selected format'], 400);
        }

        try {
            $records = CourseCsvImportFile::read($file->getPathname());
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $exception->getMessage()], 400);
        }
        $addMe = $request->request->getBoolean('add_me_as_teacher');
        // Serialize CSV imports across portals: course and category codes are global.
        // Match the existing course request lock pattern; other creation entrypoints are not locked here.
        $connection = $this->em->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $key = hash('sha256', 'chamilo:course-csv-import:'.($mysql ? (string) $connection->fetchOne('SELECT DATABASE()') : serialize($connection->getParams())));
        $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
        $acquired = $mysql ? 1 === (int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire();
        if (!$acquired) {
            return $this->response(['error' => 'Another course import is in progress. Please try again later.'], 409);
        }

        try {
            // The legacy lifecycle needs the authenticated session and may write to it.
            // Keep the session open; there is no automatic retry or background job.
            set_time_limit(0);

            return $this->response($this->import->import($records, $actor, $url, $addMe));
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $exception->getMessage()], 400);
        } catch (Throwable $exception) {
            $this->logger->error('Course CSV import failed.', ['exception' => $exception]);

            return $this->response(['error' => 'Course import failed. Check the course list before retrying.'], 500);
        } finally {
            if ($mysql) {
                $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            } else {
                $lock->release();
            }
        }
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
