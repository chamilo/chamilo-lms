<?php

/* For licensing terms, see /license.txt */

/**
 * The certificate actions of the user menu. The skills report that was here is the Vue page /skill/my-skills.
 *
 * @author Angel Fernando Quiroz Campos <angel.quiroz@beeznest.com>
 */
require_once __DIR__.'/../inc/global.inc.php';

$userId = (int) api_get_user_id();
$action = (string) ($_GET['a'] ?? '');

/**
 * IMPORTANT:
 * Handle lightweight actions BEFORE any access checks and role-based redirects.
 * These actions are used by the Vue topbar and must never be redirected.
 */
if ('has_custom_certificate' === $action) {
    header('Content-Type: application/json; charset=UTF-8');

    // We don't need the session for this read-only check.
    session_write_close();

    try {
        require_once api_get_path(SYS_CODE_PATH).'gradebook/lib/GradebookUtils.php';

        $myCertificate = GradebookUtils::get_certificate_by_user_id(0, $userId);

        echo json_encode([
            'hasCustomCertificate' => !empty($myCertificate),
        ]);
    } catch (Throwable $e) {
        // Fail-closed: do not expose errors, and do not show the link in UI.
        echo json_encode([
            'hasCustomCertificate' => false,
        ]);
    }

    exit;
}

/**
 * Handle custom certificate generation BEFORE any role-based redirects.
 */
if ('generate_custom_skill' === $action) {
    // PDF generation does not require an open session.
    session_write_close();

    $certificate = new Certificate(0, $userId, false, false);
    $certificate->generatePdfFromCustomCertificate();
    exit;
}

// The report itself is a Vue page: only its old links come here.
header('Location: '.api_get_path(WEB_PATH).'skill/my-skills');

exit;
