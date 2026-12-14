<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Admin\CourseExportFile;
use Chamilo\CoreBundle\Service\Admin\CourseExportService;
use Chamilo\CoreBundle\Service\Admin\UserExportFile;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeImmutable;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

use const PHP_SESSION_ACTIVE;

#[IsGranted('ROLE_ADMIN')]
final class CourseExportController extends AbstractController
{
    public function __construct(
        private readonly CourseExportService $export,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlRepository $accessUrls,
        private readonly SettingsManager $settings,
    ) {}

    #[Route('/admin/course-export-data', name: 'admin_course_export_data', methods: ['GET'], priority: 10)]
    public function options(Request $request): JsonResponse
    {
        [$portalId] = $this->scope($request);
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        return $this->json(['courses' => $this->export->options($portalId)], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/admin/course-export-data', name: 'admin_course_export_download', methods: ['POST'], priority: 10)]
    public function download(Request $request): StreamedResponse
    {
        [$portalId, $multipleUrls] = $this->scope($request);
        $format = $request->request->getString('format', 'csv');
        $scope = $request->request->getString('scope', 'all');
        $ids = json_decode($request->request->getString('courseIds', '[]'));
        if (!\in_array($format, ['csv', 'xml', 'xlsx'], true)
            || !\in_array($scope, ['all', 'selected'], true)
            || !\is_array($ids) || !array_is_list($ids)) {
            throw new BadRequestHttpException('Invalid export options.');
        }
        foreach ($ids as $id) {
            if (!\is_int($id) || $id <= 0) {
                throw new BadRequestHttpException('Invalid course selection.');
            }
        }
        if (('all' === $scope && [] !== $ids) || ('selected' === $scope && [] === $ids)) {
            throw new BadRequestHttpException('Invalid course selection.');
        }
        $selected = 'selected' === $scope ? array_values(array_unique($ids)) : null;
        $allowBase = 'true' === $this->settings->getSetting('course.allow_base_course_category');
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        $columns = CourseExportService::COLUMNS;
        $filename = 'export_courses_list_'.(new DateTimeImmutable())->format('Ymd_His').'.'.$format;
        // Build the complete file before sending headers. A failed query must not look like a successful export.
        $stream = tmpfile();
        if (false === $stream) {
            throw new RuntimeException('Unable to open a private temporary export file.');
        }

        try {
            $rows = $this->export->rows($portalId, $multipleUrls, $allowBase, $selected);
            if ('xlsx' === $format) {
                UserExportFile::writeXlsx(stream_get_meta_data($stream)['uri'], $columns, $rows, true);
            } elseif ('xml' === $format) {
                CourseExportFile::writeXml($stream, $rows);
            } else {
                UserExportFile::writeCsv($stream, $columns, $rows, true);
            }
            if (!fflush($stream) || !rewind($stream)) {
                throw new RuntimeException('Unable to prepare export for download.');
            }
        } catch (Throwable $exception) {
            fclose($stream);

            throw $exception;
        }

        $response = new StreamedResponse(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                // tmpfile() removes its file on close, including on failed downloads.
                fclose($stream);
            }
        });
        $response->headers->set('Content-Type', match ($format) {
            'csv' => 'text/csv; charset=UTF-8',
            'xml' => 'application/xml; charset=UTF-8',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        });
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * @return array{int, bool}
     */
    private function scope(Request $request): array
    {
        $user = $this->getUser();
        if (!$user instanceof User || $user->isSoftDeleted() || ('true' === $this->settings->getSetting('security.security_block_inactive_users_immediately') && !$user->isActive())) {
            throw $this->createAccessDeniedException();
        }
        $url = $this->accessUrlHelper->getCurrent();
        if (null === $url || 1 !== $url->getActive() || null === $url->getId()) {
            throw $this->createAccessDeniedException();
        }
        if ($this->accessUrls->count([]) > 1) {
            // The generic helper can fall back to the first portal. Never do so for a PII export.
            if ($url->getUrl() !== $request->getSchemeAndHttpHost().'/' || !$this->accessUrls->isUrlActiveForUser($url, $user)) {
                throw $this->createAccessDeniedException();
            }

            return [$url->getId(), true];
        }

        return [$url->getId(), false];
    }
}
