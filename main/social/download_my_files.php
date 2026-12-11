<?php
/* For licensing terms, see /license.txt */

require_once __DIR__.'/../inc/global.inc.php';

/**
 * Checks whether the current user may review the given exercise attempt.
 *
 * @param int $exeId   Exercise attempt id
 * @param int $ownerId User who took the attempt
 *
 * @return bool
 */
function isAllowedToReviewExerciseAttempt($exeId, $ownerId)
{
    $exeId = (int) $exeId;
    $ownerId = (int) $ownerId;
    $table = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
    $sql = "SELECT c_id, session_id
            FROM $table
            WHERE exe_id = $exeId AND exe_user_id = $ownerId";
    $result = Database::query($sql);

    if (Database::num_rows($result) === 0) {
        return false;
    }

    $attempt = Database::fetch_assoc($result);
    $courseId = (int) $attempt['c_id'];
    $sessionId = (int) $attempt['session_id'];
    $courseInfo = api_get_course_info_by_id($courseId);

    if (empty($courseInfo)) {
        return false;
    }

    if (CourseManager::is_course_teacher(api_get_user_id(), $courseInfo['code'])) {
        return true;
    }

    return !empty($sessionId) && api_is_coach($sessionId, $courseId, false);
}

/**
 * Checks whether the current user may download a file stored in the personal
 * folder (my_files) of another user.
 *
 * @param int    $ownerId      Owner of the my_files folder
 * @param string $relativePath Requested file, relative to the my_files folder
 *
 * @return bool
 */
function isAllowedToDownloadMyFile($ownerId, $relativePath)
{
    $ownerId = (int) $ownerId;
    $currentUserId = api_get_user_id();

    // The owner always has access to their own personal files.
    if ($currentUserId === $ownerId) {
        return true;
    }

    // Platform and session administrators manage every user account.
    if (api_is_platform_admin(true)) {
        return true;
    }

    // Files attached to an exercise answer must stay readable by the teachers
    // and coaches allowed to correct that attempt.
    if (strpos($relativePath, '..') === false
        && preg_match('#^/?upload_answer/(\d+)/\d+/#', $relativePath, $matches)
        && isAllowedToReviewExerciseAttempt($matches[1], $ownerId)
    ) {
        return true;
    }

    // Teachers and HR managers already follow the content produced by their students.
    if (UserManager::isTeacherOfStudent($currentUserId, $ownerId)
        || UserManager::userIsBossOfStudent($currentUserId, $ownerId)
    ) {
        return true;
    }

    return false;
}

// Restores the pre-1.11.42 behaviour: anyone, even anonymous users, can read the
// personal files of every user (see "restore_access_my_file_for_all" in configuration.php).
$allowAccessForAll = true === api_get_configuration_value('restore_access_my_file_for_all');

// Personal files are private: anonymous access is not allowed.
// Answer with a plain 403 instead of the "not allowed" login page: that page stores the
// requested URL as the redirection after login, so a my_files image embedded in a public
// page (e.g. the homepage) would send users to this file after an SSO login.
if (!$allowAccessForAll && api_is_anonymous()) {
    http_response_code(403);
    exit;
}

$userId = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
$file = $_GET['file'] ?? '';

if (empty($userId) || empty($file)) {
    exit;
}

$dir = UserManager::getUserPathById($userId, 'system');
if (empty($dir)) {
    exit;
}

// The "user_id" parameter is attacker controlled: never trust it to grant access.
if (!$allowAccessForAll && !isAllowedToDownloadMyFile($userId, $file)) {
    api_not_allowed(true);
}

$file = $dir.'/my_files/'.$file;

if (Security::check_abs_path($file, $dir.'my_files/')) {
    // The browser would run the scripts of an HTML, SVG or XML file in the Chamilo origin,
    // with the session of whoever opens it: deliver those files as a download.
    $mimeType = DocumentManager::file_get_mime_type(basename($file));
    $forceDownload = false !== stripos($mimeType, 'html') || false !== stripos($mimeType, 'xml');

    $result = DocumentManager::file_send_for_download($file, $forceDownload);
    if ($result === false) {
        exit;
    }
}
