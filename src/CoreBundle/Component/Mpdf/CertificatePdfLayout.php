<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Mpdf;

final class CertificatePdfLayout
{
    /**
     * Adapt stored copies of the built-in completion certificate only at print time.
     */
    public static function prepare(string $html): string
    {
        if (!str_contains($html, 'max-width:1120px;min-height:720px;margin:0 auto;background:#fff;border:12px solid #203e61;')
            || !str_contains($html, 'width:110px;height:4px;margin:20px auto 0;background:#f26722;')
        ) {
            return $html;
        }

        // The exporter already sets the paper size and margins. mPDF misreads
        // the browser's two-token size declaration and fragments the page.
        $html = preg_replace('/@page\s*\{\s*size:\s*A4 landscape;\s*margin:\s*0;\s*\}/i', '', $html, 1) ?? $html;

        // Leave room for a two-line learner name, QR code and verification link.
        return strtr($html, [
            'box-shadow:0 12px 34px rgba(32,62,97,.14);' => '',
            'position:absolute;left:0;right:0;bottom:0;height:8px;' => 'height:8px;',
            'style="margin-top:54px;text-align:center;' => 'style="margin-top:32px;text-align:center;',
            'margin-top:16px;font-size:46px;line-height:1.15;' => 'margin-top:16px;font-size:38px;line-height:1.15;',
            'width:100%;margin-top:52px;border-collapse:separate;' => 'width:100%;margin-top:32px;border-collapse:separate;',
            'width:100%;margin-top:38px;border-collapse:collapse;' => 'width:100%;margin-top:22px;border-collapse:collapse;',
        ]);
    }
}
