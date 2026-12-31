<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\ThemeHelper;
use PDF;
use RuntimeException;
use Twig\Environment;

/**
 * Writes the certificates of the learner reports as PDF files, with the letterhead and the footer of the other PDF
 * exports of the platform.
 */
final readonly class LearnerReportPdf
{
    public function __construct(
        private Environment $twig,
        private ThemeHelper $themeHelper,
    ) {}

    /**
     * @param string               $template the name of a template of @ChamiloCore/GlobalReporting
     * @param array<string, mixed> $context
     *
     * @return string the path of a temporary file, that the caller deletes
     */
    public function write(string $template, User $learner, array $context): string
    {
        $html = $this->twig->render('@ChamiloCore/GlobalReporting/'.$template, [
            ...$context,
            'learnerName' => $learner->getFullName(),
            'logo' => $this->themeHelper->getAssetBase64Encoded('images/header-logo.png'),
        ]);

        $path = tempnam(sys_get_temp_dir(), 'learner_report_');
        if (false === $path) {
            throw new RuntimeException('Unable to create the PDF file.');
        }

        $pdf = new PDF('A4', 'P', ['course_info' => '', 'session_info' => '', 'pdf_date' => '']);
        $pdf->setBackground('');
        $pdf->set_footer();
        $pdf->content_to_pdf($html, null, '', null, 'F', true, $path, false, true, false);

        return $path;
    }
}
