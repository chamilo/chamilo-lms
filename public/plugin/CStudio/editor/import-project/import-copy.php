<?php

declare(strict_types=1);

use Chamilo\CoreBundle\Framework\Container;
use enshrined\svgSanitize\Sanitizer as SvgSanitizer;
use League\Flysystem\FilesystemException;

require_once __DIR__.'/../../0_dal/dal.global_lib.php';

error_reporting(\E_ERROR | \E_PARSE);

ini_set('max_execution_time', 700);

require_once __DIR__.'/../../inc/tranformSource.php';

require_once __DIR__.'/../../ajax/inc/functions.php';

require_once __DIR__.'/../../0_dal/dal.vdatabase.php';

$VDB = new VirtualDatabase();

require_once __DIR__.'/../../0_dal/dal.save.php';

require_once __DIR__.'/../../0_dal/dal.insert.php';

require_once __DIR__.'/../../0_dal/dal.getpaths.php';

require_once __DIR__.'/../../inc/csrf_token.php';

$version = '3209';
$idPage = 0;
$action = isset($_GET['action']) ? $VDB->remove_XSS($_GET['action']) : 'step1';
$log = isset($_GET['log']) ? $VDB->remove_XSS($_GET['log']) : 0;

$oel_token = isset($_GET['cotk']) ? $_GET['cotk'] : '';
$cotk = $oel_token;
$iduser = $VDB->w_api_get_user_id();

if (false == validateCSRFToken($oel_token, $iduser)) {
    echo json_encode(['status' => 'error', 'message' => 'CSRF token is not valid or has expired.']);

    exit;
}

if ($VDB->w_api_is_anonymous() || !$VDB->w_api_is_allowed_to_edit()) {
    echo json_encode(['status' => 'error', 'message' => 'User rejected.']);

    exit;
}

if ('copyimages' == $action || 'copydocuments' == $action || 'copyvideos' == $action) {
    $idPage = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    $fold = isset($_GET['fold']) ? (string) $_GET['fold'] : '';
    $oldFolder = isset($_GET['oldFolder']) ? $_GET['oldFolder'] : '';

    // Authorization gate: id names the project these files are copied into. Without this check
    // any teacher could copy files into ANY other teacher's project by supplying its page id.
    if (!oel_can_edit_page_project($idPage)) {
        echo json_encode(['status' => 'error', 'message' => 'User rejected.']);

        exit;
    }

    // The destination is derived server-side from the validated project id instead of trusting
    // the client-supplied filePathNg, which previously let the caller copy into ANY directory.
    $objectIdTop = (int) get_top_page_id($idPage);
    if (0 === $objectIdTop) {
        $objectIdTop = $idPage;
    }
    $localFolder = get_local_folder($objectIdTop);
    $filePathNg = "CStudio/editor/img_cache/$localFolder";

    // The source is the current import's own temp extraction directory. fold's own folder name
    // (idPage + a timestamp, see import.php) is guessable, so it is not enough on its own: fold
    // must also match the session entry import.php's 'present' action recorded for THIS user
    // when it extracted that folder - otherwise one teacher could use another teacher's
    // in-progress import as the source copied into their own (authorized) project.
    $foldIsSafe = 1 === preg_match('/^[A-Za-z0-9_-]+$/', $fold)
        && ($_SESSION['cstudio_import_tmp_folders'][$fold] ?? null) === $iduser;
    $tmpImgCache = $foldIsSafe ? api_get_folder_importmp().$fold.'/img_cache/' : '';

    if ($foldIsSafe && '' !== $oldFolder && '' !== $localFolder) {
        $sourceDir = $tmpImgCache.'/';
        $result = recurseCopyFolderTmp($sourceDir, $filePathNg, $action);

        echo $sourceDir.'<br>';
        echo $filePathNg.'<br>';

        $message = '';

        switch ($action) {
            case 'copyimages':
                $message = 'Images copied successfully';

                break;

            case 'copydocuments':
                $message = 'PDF and MP3 files copied successfully';

                break;

            case 'copyvideos':
                $message = 'MP4 videos copied successfully';

                break;
        }

        if ('copyvideos' === $action) {
            // The import's temp extraction folder (images, documents, videos and page content
            // alike) is only needed while the three copy steps run: copyvideos is always the
            // last of them, so once it completes there is nothing left to read from it.
            $pluginFileSystem = Container::getPluginsFileSystem();
            $pluginFileSystem->deleteDirectory(api_get_folder_importmp().$fold);
            unset($_SESSION['cstudio_import_tmp_folders'][$fold]);
        }

        echo json_encode(['status' => 'success', 'message' => $message, 'details' => $result]);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Missing parameters']);
    }

    exit;
}

function recurseCopyFolderTmp(string $src, string $dst, string $action = 'copyimages'): array
{
    $pluginFileSystem = Container::getPluginsFileSystem();
    $result = ['copied' => 0, 'skipped' => 0, 'errors' => []];

    $allowedExtensions = match ($action) {
        'copydocuments' => ['pdf', 'mp3'],
        'copyvideos' => ['mp4'],
        default => ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'svg', 'ico', 'tiff', 'tif'],
    };

    if (!$pluginFileSystem->directoryExists($src)) {
        $result['errors'][] = "Source path does not exist: $src";

        return $result;
    }

    if (!$pluginFileSystem->directoryExists($dst)) {
        $pluginFileSystem->createDirectory($dst);
    }

    foreach ($pluginFileSystem->listContents($src, true) as $item) {
        if ($item->isDir() || 'Thumbs.db' === basename($item->path())) {
            continue;
        }

        $relativePath = substr($item->path(), strlen($src) + 1);
        $ext = strtolower(pathinfo($relativePath, \PATHINFO_EXTENSION));

        if (!in_array($ext, $allowedExtensions, true)) {
            $result['skipped']++;

            continue;
        }

        $dstFile = $dst.'/'.basename($item->path());

        try {
            if ('svg' === $ext) {
                // An SVG arriving through a ZIP import is only checked for a safe extension and
                // scanned by the antivirus (see cstudio_is_safe_zip_entry() in import.php), never
                // sanitized: a <script> tag or an event handler inside it would execute whenever
                // the file is later served inline (img-cache.php). Sanitize it here, the single
                // place every copied-in image passes through on its way to its final destination.
                $sanitized = (new SvgSanitizer())->sanitize((string) $pluginFileSystem->read($item->path()));
                if (false === $sanitized || '' === trim($sanitized)) {
                    $result['skipped']++;

                    continue;
                }
                $pluginFileSystem->write($dstFile, $sanitized);
            } else {
                $pluginFileSystem->copy($item->path(), $dstFile);
            }
            $result['copied']++;
        } catch (FilesystemException $e) {
            $result['errors'][] = 'Failed to copy: '.$item->path().' to '.$dstFile;
        }
    }

    return $result;
}
