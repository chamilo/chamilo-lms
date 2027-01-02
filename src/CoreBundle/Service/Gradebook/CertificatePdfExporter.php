<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Gradebook;

use Chamilo\CoreBundle\Component\Mpdf\CertificatePdfLayout;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdf;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdfHttpClient;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Repository\GradebookCertificateRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Mpdf\MpdfException;
use Mpdf\Output\Destination;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

use const DIRECTORY_SEPARATOR;
use const ENT_HTML5;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;

/**
 * Puts the generated certificates together in one PDF.
 */
final class CertificatePdfExporter
{
    public function __construct(
        private readonly GradebookCertificateRepository $certificateRepository,
        private readonly SettingsManager $settingsManager,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%kernel.cache_dir%')]
        private readonly string $cacheDir,
    ) {}

    /**
     * @param iterable<GradebookCertificate> $certificates
     * @param string                         $host         of the portal, whose images are read from the disk
     *
     * @return string|null null when none of them has content
     */
    public function export(iterable $certificates, string $host): ?string
    {
        $htmlDocuments = [];
        foreach ($certificates as $certificate) {
            try {
                $html = $this->certificateRepository->getResourceFileContent($certificate);
            } catch (Throwable) {
                continue;
            }
            if ('' !== trim($html)) {
                $htmlDocuments[] = $this->localizePublicAssets($html, $host);
            }
        }

        if ([] === $htmlDocuments) {
            return null;
        }

        $orientation = strtolower($this->getSettingString('certificate.certificate_pdf_orientation'));
        if (!\in_array($orientation, ['portrait', 'landscape'], true)) {
            $orientation = 'landscape';
        }
        $tempDir = $this->cacheDir.'/mpdf';
        if (!is_dir($tempDir) && !mkdir($tempDir, 0775, true) && !is_dir($tempDir)) {
            throw new RuntimeException('Unable to initialize the PDF temporary directory.');
        }

        try {
            $mpdf = new SafeMpdf([
                'format' => 'landscape' === $orientation ? 'A4-L' : 'A4',
                'margin_left' => 0,
                'margin_right' => 0,
                'margin_top' => 0,
                'margin_bottom' => 0,
                'margin_header' => 0,
                'margin_footer' => 0,
                'tempDir' => $tempDir,
            ], SafeMpdfHttpClient::container());

            if ($this->isSettingEnabled('certificate.add_certificate_pdf_footer')) {
                $siteName = htmlspecialchars(
                    $this->getSettingString('platform.site_name'),
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8',
                );
                $mpdf->SetHTMLFooter('<div style="text-align:center;font-size:8pt">'.$siteName.'</div>');
            }

            foreach ($htmlDocuments as $index => $html) {
                if ($index > 0) {
                    $mpdf->AddPage();
                }
                $html = str_replace(' media="screen"', '', $html);
                $mpdf->WriteHTML(CertificatePdfLayout::prepare($html));
            }

            return $mpdf->Output('', Destination::STRING_RETURN);
        } catch (MpdfException $exception) {
            throw new RuntimeException('Failed to export Gradebook certificates: '.$exception->getMessage(), 0, $exception);
        }
    }

    private function localizePublicAssets(string $html, string $host): string
    {
        $publicPath = realpath($this->projectDir.'/public');
        if (false === $publicPath) {
            return $html;
        }

        $requestHost = strtolower($host);
        $publicPrefix = $publicPath.DIRECTORY_SEPARATOR;

        return preg_replace_callback(
            '~(?P<prefix>\b(?:src|poster|background)\s*=\s*["\'])(?P<url>[^"\']+)(?P<suffix>["\'])~i',
            static function (array $matches) use ($publicPath, $publicPrefix, $requestHost): string {
                $url = html_entity_decode((string) $matches['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $urlPath = $url;

                if (preg_match('~^https?://~i', $url)) {
                    $parts = parse_url($url);
                    if (!\is_array($parts) || !isset($parts['host'], $parts['path'])) {
                        return $matches[0];
                    }
                    if ($requestHost !== strtolower((string) $parts['host'])) {
                        return $matches[0];
                    }

                    $urlPath = (string) $parts['path'];
                } elseif (!str_starts_with($urlPath, '/')) {
                    return $matches[0];
                }

                $candidate = rawurldecode($urlPath);
                $localPath = realpath($publicPath.'/'.ltrim($candidate, '/'));
                if (false === $localPath || !is_file($localPath) || !str_starts_with($localPath, $publicPrefix)) {
                    return $matches[0];
                }

                return $matches['prefix']
                    .str_replace(DIRECTORY_SEPARATOR, '/', $localPath)
                    .$matches['suffix'];
            },
            $html,
        ) ?? $html;
    }

    private function isSettingEnabled(string $name): bool
    {
        $value = $this->settingsManager->getSetting($name, true);

        return true === $value || 'true' === strtolower((string) $value) || '1' === (string) $value;
    }

    private function getSettingString(string $name): string
    {
        $value = $this->settingsManager->getSetting($name, true);

        return \is_scalar($value) ? trim((string) $value) : '';
    }
}
