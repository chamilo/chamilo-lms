<?php
/* For license terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;

require_once __DIR__.'/../../main/inc/global.inc.php';

api_block_anonymous_users();

$plugin = Justification::create();
$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if ($id <= 0) {
    api_not_allowed(true);
}

$userJustification = $plugin->getUserJustification($id);
if (!$userJustification) {
    api_not_allowed(true);
}

$ownerId = (int) $userJustification['user_id'];

if ($ownerId !== (int) api_get_user_id() && !$plugin->canManageUserJustifications($ownerId)) {
    api_not_allowed(true);
}

$filePath = $plugin->getUserJustificationFileSystemPath($userJustification);
if (!$filePath || !is_file($filePath)) {
    $personalFile = $plugin->getUserJustificationPersonalFile($userJustification);
    if (null !== $personalFile) {
        $fileContent = Container::getPersonalFileRepository()->getResourceFileContent($personalFile);

        header('Content-Type: application/octet-stream');
        header('Content-Length: '.strlen($fileContent));
        header('Content-Disposition: attachment; filename="'.str_replace('"', '', $userJustification['file_path']).'"');
        header('X-Content-Type-Options: nosniff');

        echo $fileContent;
        exit;
    }

    header('HTTP/1.1 404 Not Found');
    echo get_lang('File not found');

    exit;
}

$fileName = basename((string) $userJustification['file_path']);
$mimeType = 'application/octet-stream';

if (class_exists('finfo')) {
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detectedMimeType = $finfo->file($filePath);
    if ($detectedMimeType) {
        $mimeType = $detectedMimeType;
    }
}

header('Content-Type: '.$mimeType);
header('Content-Length: '.filesize($filePath));
header('Content-Disposition: attachment; filename="'.str_replace('"', '', $fileName).'"');
header('X-Content-Type-Options: nosniff');

readfile($filePath);
exit;
