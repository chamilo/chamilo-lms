<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Gradebook;

use Chamilo\CoreBundle\Component\Mpdf\CertificatePdfLayout;
use Chamilo\CoreBundle\Component\Mpdf\SafeMpdfHttpClient;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use PHPUnit\Framework\TestCase;

final class CertificatePdfLayoutTest extends TestCase
{
    public function testCustomTemplateIsUnchanged(): void
    {
        $custom = '<style>@page { size: A4 landscape; margin: 0; }</style><div style="margin-top:54px;text-align:center;">Custom</div>';
        self::assertSame($custom, CertificatePdfLayout::prepare($custom));
    }

    public function testBuiltInCertificateFitsOnePagePerLearner(): void
    {
        $template = file_get_contents(\dirname(__DIR__, 4).'/public/main/gradebook/certificate_template/template.html');
        self::assertIsString($template);
        $image = '<img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=" style="width:96px;height:96px;" />';
        $link = '<a href="https://example.org/verify">Verify signed certificate credential</a>';
        $html = strtr($template, [
            '((user_firstname))' => str_repeat('a', 28),
            '((user_lastname))' => str_repeat('b', 28),
            '((course_title))' => 'AI Act',
            '((course_code))' => 'AIACT',
            '((gradebook_sitename))' => 'Chamilo',
            '((gradebook_institution))' => 'School',
            '((date_certificate_no_time))' => 'December 21, 2026',
            '((gradebook_grade))' => '95%',
            '((teacher_firstname))' => 'Jane',
            '((teacher_lastname))' => 'Doe',
            '((official_code))' => 'QA',
            '((certificate_barcode))' => $image,
            '((certificate_link))' => 'https://example.org/certificate',
            '((certificate_link_html))' => '<a href="https://example.org/certificate">Online link to certificate</a>',
            '</body>' => '<div style="font-size:10px;text-align:center">'.$link.'</div></body>',
        ]);
        $print = CertificatePdfLayout::prepare($html);
        self::assertStringContainsString($image, $print);
        self::assertStringContainsString($link, $print);
        self::assertSame($print, CertificatePdfLayout::prepare($print));

        foreach (['A4-L', 'A4'] as $format) {
            $pdf = new Mpdf([
                'format' => $format,
                'margin_left' => 0,
                'margin_right' => 0,
                'margin_top' => 0,
                'margin_bottom' => 0,
                'margin_header' => 0,
                'margin_footer' => 0,
                'tempDir' => sys_get_temp_dir(),
            ], SafeMpdfHttpClient::container());
            $pdf->WriteHTML($print);
            self::assertSame(1, $pdf->page);
            $pdf->AddPage();
            $pdf->WriteHTML($print);
            $pdf->Output('', Destination::STRING_RETURN);
            self::assertSame(2, $pdf->page);
        }
    }
}
