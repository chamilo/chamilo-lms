<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Certificate;
use Chamilo\CoreBundle\Component\Mpdf\CertificatePdfLayout;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdfHttpClient;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\GradebookCertificateCredential;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\GradebookCertificateRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Service\Gradebook\CertificatePdfExporter;
use Chamilo\CoreBundle\Service\Gradebook\GradebookCertificateGenerator;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemException;
use Mpdf\MpdfException;
use Mpdf\Output\Destination;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

use const DIRECTORY_SEPARATOR;
use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const PHP_URL_HOST;

#[Route('/certificates')]
class CertificateController extends AbstractController
{
    public function __construct(
        private readonly GradebookCertificateRepository $certificateRepository,
        private readonly SettingsManager $settingsManager,
        private readonly GradebookCertificateGenerator $certificateGenerator,
        private readonly UserHelper $userHelper,
        private readonly ResourceNodeRepository $resourceNodeRepository,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly AccessUrlHelper $accessUrlHelper,
        #[Autowire('%kernel.cache_dir%')]
        private readonly string $cacheDir,
    ) {}

    #[Route('/index.php', name: 'chamilo_certificate_legacy_public_view', methods: ['GET'])]
    public function legacyView(Request $request): Response
    {
        $certificateId = $request->query->getInt('id');
        if ($certificateId <= 0) {
            throw new NotFoundHttpException('The requested certificate does not exist.');
        }

        $connection = $this->entityManager->getConnection();
        $schemaManager = $connection->createSchemaManager();

        if (!$schemaManager->tablesExist(['gradebook_certificate_legacy_reference'])) {
            throw new NotFoundHttpException('The requested certificate does not exist.');
        }

        $legacyReference = $connection->fetchAssociative(
            <<<'SQL'
SELECT
    certificate_id,
    legacy_user_id,
    cat_id,
    path_certificate,
    html_content
FROM gradebook_certificate_legacy_reference
WHERE certificate_id = :certificateId
LIMIT 1
SQL,
            ['certificateId' => $certificateId]
        );

        if (false === $legacyReference) {
            throw new NotFoundHttpException('The requested certificate does not exist.');
        }

        $certificate = $this->certificateRepository->find($certificateId);

        if ($certificate instanceof GradebookCertificate) {
            $this->assertCertificateAccess($certificate);

            $fileName = basename(
                ltrim(trim((string) $certificate->getPathCertificate()), '/')
            );

            if (
                '' === $fileName
                || !str_ends_with(strtolower($fileName), '.html')
            ) {
                throw new NotFoundHttpException('The requested certificate does not exist.');
            }

            $hash = substr($fileName, 0, -5);

            if ('' === $hash) {
                throw new NotFoundHttpException('The requested certificate does not exist.');
            }

            $html = $this->readCertificateHtml($certificate, $hash);
        } else {
            $this->assertArchivedCertificateAccess(
                (int) $legacyReference['legacy_user_id'],
                (int) ($legacyReference['cat_id'] ?? 0),
            );

            $html = (string) ($legacyReference['html_content'] ?? '');

            if ('' === trim($html)) {
                throw new NotFoundHttpException('The historical certificate content is not available.');
            }
        }

        $html = str_replace(' media="screen"', '', $html);

        if ('export' === strtolower(
            trim((string) $request->query->get('action', ''))
        )) {
            return $this->renderCertificatePdfFromHtml($html, $request);
        }

        return new Response(
            '<!DOCTYPE html>'.$html,
            200,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }

    /**
     * Whether the current user has a general certificate, the one of no assessment.
     */
    #[IsGranted('ROLE_USER')]
    #[Route('/general', name: 'chamilo_certificate_general_status', methods: ['GET'])]
    public function generalStatus(): JsonResponse
    {
        return $this->json(
            ['hasCustomCertificate' => null !== $this->getGeneralCertificate()],
            Response::HTTP_OK,
            ['Cache-Control' => 'private, no-store']
        );
    }

    /**
     * The general certificate of the current user, updated with what he has achieved until now.
     */
    #[IsGranted('ROLE_USER')]
    #[Route('/general.pdf', name: 'chamilo_certificate_general_pdf', methods: ['GET'], priority: 10)]
    public function generalPdf(Request $request, CertificatePdfExporter $pdfExporter): Response
    {
        if (null === $this->getGeneralCertificate()) {
            throw new NotFoundHttpException('The requested certificate does not exist.');
        }
        // The PDF takes a while: do not block the other requests of the user.
        $request->getSession()->save();

        // Its constructor writes the certificate again.
        new Certificate(0, (int) $this->userHelper->getCurrent()?->getId(), false, false);
        $certificate = $this->getGeneralCertificate();
        $pdf = null === $certificate ? null : $pdfExporter->export([$certificate], $request->getHost());
        if (null === $pdf) {
            throw new NotFoundHttpException('The certificate could not be generated.');
        }

        return new Response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="certificate.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function getGeneralCertificate(): ?GradebookCertificate
    {
        $userId = (int) $this->userHelper->getCurrent()?->getId();

        return $this->certificateRepository->getCertificateByUserId(null, $userId);
    }

    #[Route('/{hash}.html', name: 'chamilo_certificate_public_view', methods: ['GET'])]
    public function view(string $hash, Request $request): Response
    {
        // Resolve certificate row (keeps legacy path logic working)
        [$certificate] = $this->resolveCertificateByHash($hash);

        // Permission checks
        $this->assertCertificateAccess($certificate);

        // Read HTML from resource storage (new) or personal-file (legacy)
        $html = $this->readCertificateHtml($certificate, $hash);
        $html = $this->appendCredentialMetadata($certificate, $html, $request);
        $html = str_replace(' media="screen"', '', $html);

        return new Response('<!DOCTYPE html>'.$html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    #[Route('/{hash}.pdf', name: 'chamilo_certificate_public_pdf', methods: ['GET'])]
    public function downloadPdf(string $hash, Request $request): Response
    {
        // Resolve certificate row
        [$certificate] = $this->resolveCertificateByHash($hash);

        // Permission checks
        $this->assertCertificateAccess($certificate);

        // Read HTML and render PDF
        $html = $this->readCertificateHtml($certificate, $hash);
        $html = $this->appendCredentialMetadata($certificate, $html, $request);
        $html = str_replace(' media="screen"', '', $html);

        return $this->renderCertificatePdfFromHtml($html, $request);
    }

    private function appendCredentialMetadata(GradebookCertificate $certificate, string $html, Request $request): string
    {
        if (null === $certificate->getUserPublicationApprovalDate()
            || 'sepolia-hash-only-v1' !== $certificate->getUserPublicationConsentScope()) {
            return $html;
        }
        $proof = $this->entityManager->getRepository(GradebookCertificateCredential::class)->findOneBy(
            ['certificate' => $certificate],
            ['issuedAt' => 'DESC']
        );
        if (!$proof instanceof GradebookCertificateCredential || null !== $proof->getRevokedAt()) {
            return $html;
        }
        $url = htmlspecialchars($request->getSchemeAndHttpHost().'/certificates/verify/'.$proof->getToken(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $meta = '<meta name="chamilo-credential-verification" content="'.$url.'">';
        $link = '<div style="font-size:10px;text-align:center"><a href="'.$url.'">Verify signed certificate credential</a></div>';
        // PDF generators do not universally retain custom metadata; include a link as well.
        if (false !== stripos($html, '</head>')) {
            $html = preg_replace('~</head>~i', $meta.'</head>', $html, 1) ?? $html;
        }
        if (false !== stripos($html, '</body>')) {
            return preg_replace('~</body>~i', $link.'</body>', $html, 1) ?? $html;
        }

        return $html.$link;
    }

    private function renderCertificatePdfFromHtml(
        string $html,
        Request $request
    ): Response {
        $html = $this->localizePublicAssetsForPdf($html, $request);

        try {
            $mpdf = new SafeMpdf([
                'format' => 'A4-L',
                'margin_left' => 0,
                'margin_right' => 0,
                'margin_top' => 0,
                'margin_bottom' => 0,
                'margin_header' => 0,
                'margin_footer' => 0,
                'tempDir' => $this->cacheDir.'/mpdf/',
            ], SafeMpdfHttpClient::container());

            $mpdf->WriteHTML(CertificatePdfLayout::prepare($html));
            $pdfBinary = $mpdf->Output('', Destination::STRING_RETURN);

            return new Response(
                $pdfBinary,
                200,
                [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="certificate.pdf"',
                ]
            );
        } catch (MpdfException $e) {
            throw new RuntimeException('Failed to generate PDF: '.$e->getMessage(), 500, $e);
        }
    }

    /**
     * Rewrites same-platform public asset URLs to verified local files before
     * mPDF renders the certificate. This keeps the SSRF-safe HTTP client in
     * place while allowing images from the local Chamilo installation.
     */
    private function localizePublicAssetsForPdf(string $html, Request $request): string
    {
        $publicPath = realpath($this->projectDir.'/public');

        if (false === $publicPath) {
            return $html;
        }

        $allowedHosts = [strtolower($request->getHost()) => true];
        $configuredHost = parse_url($this->accessUrlHelper->getRequestBaseUrl(), PHP_URL_HOST);

        if (\is_string($configuredHost) && '' !== $configuredHost) {
            $allowedHosts[strtolower($configuredHost)] = true;
        }

        $requestBasePath = rtrim($request->getBaseUrl(), '/');
        $publicPrefix = $publicPath.DIRECTORY_SEPARATOR;
        $resourceImageDataUri = $this->getResourceImageDataUri(...);

        $localizeUrl = static function (array $matches) use (
            $allowedHosts,
            $publicPath,
            $publicPrefix,
            $requestBasePath,
            $resourceImageDataUri,
        ): string {
            $url = html_entity_decode($matches['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $urlPath = $url;

            if (preg_match('~^https?://~i', $url)) {
                $parts = parse_url($url);

                if (!\is_array($parts) || !isset($parts['host'], $parts['path'])) {
                    return $matches[0];
                }

                if (!isset($allowedHosts[strtolower((string) $parts['host'])])) {
                    return $matches[0];
                }

                $urlPath = (string) $parts['path'];
            }

            $urlPath = rawurldecode($urlPath);

            if ('' !== $requestBasePath && str_starts_with($urlPath, $requestBasePath.'/')) {
                $urlPath = substr($urlPath, \strlen($requestBasePath));
            }

            // An image of a resource (a personal file, a document) needs the session, which mPDF does not have.
            $dataUri = $resourceImageDataUri($urlPath);
            if (null !== $dataUri) {
                return $matches['prefix'].$dataUri.$matches['suffix'];
            }

            $localPath = realpath($publicPath.'/'.ltrim($urlPath, '/'));

            if (false === $localPath || !is_file($localPath) || !str_starts_with($localPath, $publicPrefix)) {
                return $matches[0];
            }

            return $matches['prefix']
                .str_replace(DIRECTORY_SEPARATOR, '/', $localPath)
                .$matches['suffix'];
        };

        $localizedHtml = preg_replace_callback(
            '~(?P<prefix>\b(?:src|poster|background)\s*=\s*["\\\'])(?P<url>https?://[^"\\\']+|/(?!/)[^"\\\']+)(?P<suffix>["\\\'])~i',
            $localizeUrl,
            $html,
        ) ?? $html;

        return preg_replace_callback(
            '~(?P<prefix>url\(\s*["\\\']?)(?P<url>https?://[^"\\\')\s]+|/(?!/)[^"\\\')\s]+)(?P<suffix>["\\\']?\s*\))~i',
            $localizeUrl,
            $localizedHtml,
        ) ?? $localizedHtml;
    }

    /**
     * The image behind a resource address (/r/{tool}/{type}/{uuid}/view) as a data URI, when the
     * current user may view it; null otherwise, so that the address is left as it is.
     */
    private function getResourceImageDataUri(string $urlPath): ?string
    {
        if (!preg_match('~^/r/[^/]+/[^/]+/([0-9a-fA-F-]{32,36})/view/?$~', $urlPath, $matches)) {
            return null;
        }

        try {
            $resourceNode = $this->resourceNodeRepository->findOneBy(['uuid' => $matches[1]]);
            if (null === $resourceNode || !$this->isGranted(ResourceNodeVoter::VIEW, $resourceNode)) {
                return null;
            }

            $resourceFile = $resourceNode->getResourceFiles()->first();
            $mimeType = $resourceFile ? (string) $resourceFile->getMimeType() : '';
            if (!str_starts_with($mimeType, 'image/') || str_contains($mimeType, 'svg')) {
                return null;
            }

            $content = $this->resourceNodeRepository->getResourceNodeFileContent($resourceNode, $resourceFile);
        } catch (Throwable) {
            return null;
        }

        return '' === $content ? null : 'data:'.$mimeType.';base64,'.base64_encode($content);
    }

    /**
     * Resolve the certificate row via path.
     *
     * @return array{0: GradebookCertificate, 1: string}
     *
     * @throws NotFoundHttpException
     */
    private function resolveCertificateByHash(string $hash): array
    {
        $filename = $hash.'.html';
        $candidates = [$filename, '/'.$filename, $hash, '/'.$hash];

        $certificate = null;
        $matchedPath = '';

        foreach ($candidates as $cand) {
            $row = $this->certificateRepository->findOneBy(['pathCertificate' => $cand]);
            if ($row) {
                $certificate = $row;
                $matchedPath = $cand;

                break;
            }
        }

        if (!$certificate instanceof GradebookCertificate) {
            throw new NotFoundHttpException('The requested certificate does not exist.');
        }

        return [$certificate, $matchedPath];
    }

    /**
     * Allow the certificate owner, platform administrators and managers of the
     * certificate course/session to access private certificates. Anonymous or
     * unrelated users may only access certificates explicitly published by a
     * course that allows public certificates.
     *
     * @throws AccessDeniedHttpException
     */
    private function assertCertificateAccess(GradebookCertificate $certificate): void
    {
        $allowPublic = $this->isSettingEnabled('certificate.allow_public_certificates');
        $allowSessionAdmin = $this->isSettingEnabled(
            'certificate.session_admin_can_download_all_certificates',
        );

        $currentUser = $this->userHelper->getCurrent(); // ?User (can be null for anonymous)
        $securityUser = $this->getUser();               // ?UserInterface

        // Owner (must match certificate->getUser()).
        $ownerId = (int) $certificate->getUser()->getId();
        $securityUserId = ($securityUser instanceof User) ? (int) $securityUser->getId() : 0;

        if ($securityUserId > 0 && $securityUserId === $ownerId) {
            return;
        }

        // Platform admin.
        if ($currentUser && $currentUser->isAdmin()) {
            return;
        }

        // Session admin (existing platform-wide certificate setting).
        if ($allowSessionAdmin && $currentUser && $currentUser->isSessionAdmin()) {
            return;
        }

        $category = $certificate->getCategory();
        if ($currentUser instanceof User && $category instanceof GradebookCategory) {
            $course = $category->getCourse();
            $session = $category->getSession();

            // A teacher managing the exact certificate course may inspect its
            // private learner certificates from the Gradebook certificate list.
            if ($course->hasUserAsTeacher($currentUser)) {
                return;
            }

            // Session coaches follow the same edit setting used by the modern
            // course/session management flows.
            if ($session instanceof Session
                && $this->isSettingEnabled('session.allow_coach_to_edit_course_session')
                && ($session->hasUserAsGeneralCoach($currentUser)
                    || $session->hasCourseCoachInCourse($currentUser, $course))
            ) {
                return;
            }
        }

        // Public + published (anonymous allowed), but only when both the
        // platform and the certificate course permit public certificates.
        if ($allowPublic
            && $certificate->getPublish()
            && $category instanceof GradebookCategory
            && $this->certificateGenerator->isPublicCertificateEnabledForCourse($category->getCourse())
        ) {
            return;
        }

        throw new AccessDeniedHttpException('The requested certificate is not accessible.');
    }

    /**
     * Archived certificates come from 1.11.x and are addressed by a sequential id, without any publish flag,
     * so anonymous visitors never get them: only the owner, admins, course teachers and staff of the
     * certificate session do.
     */
    private function assertArchivedCertificateAccess(int $ownerId, int $categoryId): void
    {
        $currentUser = $this->userHelper->getCurrent();

        if (!$currentUser instanceof User) {
            throw new AccessDeniedHttpException('The requested certificate is not accessible.');
        }

        $category = $categoryId > 0 ? $this->entityManager->find(GradebookCategory::class, $categoryId) : null;
        $course = $category instanceof GradebookCategory ? $category->getCourse() : null;

        if ((int) $currentUser->getId() === $ownerId || $this->isGranted('ROLE_ADMIN')) {
            return;
        }

        if (null !== $course && $course->hasUserAsTeacher($currentUser)) {
            return;
        }

        $session = $category instanceof GradebookCategory ? $category->getSession() : null;

        if ($session instanceof Session) {
            if ($session->hasCourseCoachInCourse($currentUser, $course) || $session->hasUserAsGeneralCoach($currentUser)) {
                return;
            }

            if ($this->isGranted('ROLE_SESSION_MANAGER')
                && ($this->isSettingEnabled('session.allow_session_admins_to_manage_all_sessions')
                    || $session->hasUserAsSessionAdmin($currentUser))
            ) {
                return;
            }
        }

        throw new AccessDeniedHttpException('The requested certificate is not accessible.');
    }

    private function isSettingEnabled(string $name): bool
    {
        $value = $this->settingsManager->getSetting($name, true);

        return true === $value || 'true' === strtolower((string) $value) || '1' === (string) $value;
    }

    /**
     * Returns certificate HTML from resource-node (new flow) or personal file (legacy).
     *
     * It tries multiple physical paths to accommodate different storage layouts:
     *  1) node->getPath() + ResourceFile->title
     *  2) node->getPath() + ResourceFile->original_name
     *  3) sharded path "resource/<a>/<b>/<c>/<file>" using title
     *  4) sharded path "resource/<a>/<b>/<c>/<file>" using original_name
     *  5) final fallback: generic getResourceNodeFileContent()
     *  6) legacy fallback: PersonalFile by title
     *
     * @throws NotFoundHttpException
     */
    private function readCertificateHtml(GradebookCertificate $certificate, string $hash): string
    {
        // Preferred flow: read from ResourceNode
        if ($certificate->hasResourceNode()) {
            $node = $certificate->getResourceNode();
            $fs = $this->resourceNodeRepository->getFileSystem();

            if ($fs) {
                $basePath = rtrim((string) $node->getPath(), '/');

                // Helper to create sharded path: 7/4/3/<filename>
                // No "resource/" prefix: $fs is already rooted at the resource storage
                // directory (see oneup_flysystem.yaml's resource_adapter), matching how
                // FlysystemStorage::resolveUri() resolves the same file when it was written.
                $sharded = static function (string $filename): string {
                    $a = $filename[0] ?? '_';
                    $b = $filename[1] ?? '_';
                    $c = $filename[2] ?? '_';

                    return \sprintf('%s/%s/%s/%s', $a, $b, $c, $filename);
                };

                try {
                    // Try via ResourceFile->title first (this is usually the stored physical filename)
                    foreach ($node->getResourceFiles() as $rf) {
                        $title = (string) $rf->getTitle();
                        if ('' !== $title) {
                            if ('' !== $basePath) {
                                $p = $basePath.'/'.$title;
                                if ($fs->fileExists($p)) {
                                    $content = $fs->read($p);
                                    if (false !== $content && null !== $content) {
                                        return $content;
                                    }
                                }
                            }

                            $p2 = $sharded($title);
                            if ($fs->fileExists($p2)) {
                                $content = $fs->read($p2);
                                if (false !== $content && null !== $content) {
                                    return $content;
                                }
                            }
                        }
                    }

                    // Try via ResourceFile->original_name
                    foreach ($node->getResourceFiles() as $rf) {
                        $orig = (string) $rf->getOriginalName();
                        if ('' !== $orig) {
                            if ('' !== $basePath) {
                                $p = $basePath.'/'.$orig;
                                if ($fs->fileExists($p)) {
                                    $content = $fs->read($p);
                                    if (false !== $content && null !== $content) {
                                        return $content;
                                    }
                                }
                            }

                            $p2 = $sharded($orig);
                            if ($fs->fileExists($p2)) {
                                $content = $fs->read($p2);
                                if (false !== $content && null !== $content) {
                                    return $content;
                                }
                            }
                        }
                    }
                } catch (FilesystemException) {
                    // Corrupted/invalid stored filename (e.g. control characters from
                    // legacy migrated data) - fall through to the resource fallback below.
                }
            }

            // Final resource fallback (may still fail if no default file is set)
            try {
                return $this->resourceNodeRepository->getResourceNodeFileContent($node);
            } catch (Throwable $e) {
                // Continue to legacy fallback
            }
        }

        // Legacy flow: PersonalFile by title
        $filename = $hash.'.html';
        $candidates = [$filename, '/'.$filename, $hash, '/'.$hash];

        $personalFileRepo = Container::getPersonalFileRepository();
        $pf = null;
        foreach ($candidates as $cand) {
            $row = $personalFileRepo->findOneBy(['title' => $cand]);
            if ($row) {
                $pf = $row;

                break;
            }
        }

        if (!$pf) {
            throw new NotFoundHttpException('The certificate file was not found.');
        }

        return $personalFileRepo->getResourceFileContent($pf);
    }
}
