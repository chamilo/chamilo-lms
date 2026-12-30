<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\RuntimeLimitsHelper;
use Chamilo\CoreBundle\Helpers\SpecialDocumentExportHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Repository\TrackEDownloadsRepository;
use ChamiloSession;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

use const PHP_SESSION_ACTIVE;

final class SpecialExportsController extends AbstractController
{
    public function __construct(
        private readonly CourseRepository $courses,
        private readonly AccessUrlScopeHelper $scope,
        private readonly SpecialDocumentExportHelper $export,
        private readonly TrackEDownloadsRepository $downloads,
        private readonly SessionRepository $sessions,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    #[Route('/admin/special-exports-data', name: 'admin_special_exports_data', methods: ['GET'], priority: 10)]
    public function options(): JsonResponse
    {
        $courses = $this->allowedCourses($this->actor());
        $items = [];
        foreach ($courses as $course) {
            $sessions = [];
            foreach ($course['sessions'] as $id => $title) {
                $sessions[] = ['id' => $id, 'title' => $title];
            }
            $items[] = ['id' => $course['id'], 'title' => $course['title'], 'code' => $course['code'], 'sessions' => $sessions];
        }

        return $this->json(['courses' => $items], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/admin/special-exports-data', name: 'admin_special_exports_download', methods: ['POST'], priority: 10)]
    public function download(Request $request): Response
    {
        $user = $this->actor();
        $courses = $this->allowedCourses($user);
        $mode = $request->request->getString('scope');
        $items = json_decode($request->request->getString('selection', '[]'));
        if (!\is_array($items) || !array_is_list($items) || !\in_array($mode, ['all', 'selected'], true)) {
            throw new BadRequestHttpException('Invalid export options.');
        }
        $selection = null;
        if ('selected' === $mode) {
            $selection = [];
            foreach ($items as $item) {
                if (!\is_object($item) || !\is_int($item->courseId ?? null) || !\is_int($item->sessionId ?? null)) {
                    throw new BadRequestHttpException('Invalid export selection.');
                }
                $courseId = $item->courseId;
                $sessionId = $item->sessionId;
                if (!isset($courses[$courseId]) || (0 !== $sessionId && !isset($courses[$courseId]['sessions'][$sessionId]))) {
                    throw $this->createAccessDeniedException();
                }
                $selection[$courseId] ??= [];
                if (0 !== $sessionId) {
                    $selection[$courseId][] = $sessionId;
                }
            }
        } elseif ([] !== $items) {
            throw new BadRequestHttpException('Invalid export selection.');
        }
        if ([] === $courses || [] === $selection) {
            throw new BadRequestHttpException('No documents to export.');
        }

        $impersonating = (bool) ChamiloSession::read('login_as');
        RuntimeLimitsHelper::raiseFor(1800, '256M');
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        $entries = $this->export->collectEntries($courses, $selection);
        if ([] === $entries) {
            throw new BadRequestHttpException('No documents to export.');
        }
        $stream = tmpfile();
        if (false === $stream) {
            throw new RuntimeException('Unable to open a private temporary export file.');
        }
        $filename = 'full_export_'.date('Ymd').'.zip';

        try {
            if (0 === $this->export->writeZip($stream, $entries)) {
                throw new BadRequestHttpException('No documents to export.');
            }
            if (!fflush($stream) || !rewind($stream)) {
                throw new RuntimeException('Unable to prepare export for download.');
            }
            if (!$impersonating) {
                $this->downloads->saveDownload($user, null, $filename.' (folder)');
            }
        } catch (Throwable $exception) {
            fclose($stream);

            throw $exception;
        }
        $response = new StreamedResponse(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        });
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function actor(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$user->isActive() || (!$user->isAdmin() && !$user->isSuperAdmin() && !$user->isSessionAdmin())) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function allowedCourses(User $user): array
    {
        $sessionIds = null;
        if (!$user->isAdmin() && !$user->isSuperAdmin()) {
            $sessionIds = $this->sessions->filterIdsByUrl(
                array_map(static fn (Session $session): int => (int) $session->getId(), array_values($user->getSessionsAsAdmin())),
                $this->accessUrlHelper->getCurrentId()
            );
        }
        $courses = $this->courses->getCoursesWithSessionsForExport($sessionIds);
        $courses = array_intersect_key($courses, array_flip($this->scope->filterManagedCourseIds($user, array_keys($courses))));
        foreach ($courses as $id => $course) {
            $allowed = $this->scope->filterManagedSessionIds($user, array_keys($course['sessions']));
            $courses[$id]['sessions'] = array_intersect_key($course['sessions'], array_flip($allowed));
        }

        return $courses;
    }
}
