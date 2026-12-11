<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Admin\UserExportFile;
use Chamilo\CoreBundle\Service\Admin\UserExportService;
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
final class UserExportController extends AbstractController
{
    public function __construct(
        private readonly UserExportService $export,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlRepository $accessUrls,
        private readonly SettingsManager $settings,
    ) {}

    #[Route('/admin/user-export-data', name: 'admin_user_export_data', methods: ['GET'], priority: 10)]
    public function options(Request $request): JsonResponse
    {
        [, $portalId] = $this->scope($request);
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        return $this->json($this->export->options($portalId), headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/admin/user-export-data', name: 'admin_user_export_download', methods: ['POST'], priority: 10)]
    public function download(Request $request): StreamedResponse
    {
        [$url, $portalId] = $this->scope($request);
        $format = $request->request->getString('format', 'csv');
        $courseId = $request->request->getInt('courseId', 0);
        $sessionId = $request->request->getInt('sessionId', 0);
        $header = $request->request->getBoolean('header');
        $includeLastLogin = $request->request->getBoolean('includeLastLogin');
        if (!\in_array($format, ['csv', 'xml', 'xlsx'], true)
            || $courseId < 0 || $sessionId < 0 || ($sessionId > 0 && 0 === $courseId)) {
            throw new BadRequestHttpException('Invalid export options.');
        }
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        $this->export->assertScope($portalId, $courseId, $sessionId);
        $fields = $this->export->fields();
        $columns = $this->export->columns($fields, $includeLastLogin);
        if ('xml' === $format) {
            UserExportFile::validateXmlColumns($columns);
        }
        $filename = 'export_users_'.($courseId > 0 ? 'course_'.$courseId.'_' : '')
            .($sessionId > 0 ? 'session_'.$sessionId.'_' : '')
            .(new DateTimeImmutable())->format('Ymd_His').'.'.$format;
        // Build the complete file before sending headers. A failed query must not look like a successful export.
        $stream = tmpfile();
        if (false === $stream) {
            throw new RuntimeException('Unable to open a private temporary export file.');
        }

        try {
            $rows = $this->export->rows($url, $portalId, $courseId, $sessionId, $fields, $includeLastLogin);
            if ('xlsx' === $format) {
                UserExportFile::writeXlsx(stream_get_meta_data($stream)['uri'], $columns, $rows, $header);
            } elseif ('xml' === $format) {
                UserExportFile::writeXml($stream, $columns, $rows);
            } else {
                UserExportFile::writeCsv($stream, $columns, $rows, $header);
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
     * @return array{AccessUrl, int|null}
     */
    private function scope(Request $request): array
    {
        $user = $this->getUser();
        if (!$user instanceof User || ('true' === $this->settings->getSetting('security.security_block_inactive_users_immediately') && !$user->isActive())) {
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

            return [$url, $url->getId()];
        }

        return [$url, null];
    }
}
