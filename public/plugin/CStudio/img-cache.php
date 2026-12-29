<?php

declare(strict_types=1);

require_once __DIR__.'/../../main/inc/global.inc.php';

require_once __DIR__.'/0_dal/dal.save.php';

use Chamilo\CoreBundle\Framework\Container;
use enshrined\svgSanitize\Sanitizer as SvgSanitizer;

if (api_is_anonymous()) {
    http_response_code(403);

    exit;
}

$requestedPath = $_GET['path'] ?? '';

if ('' === $requestedPath || str_contains($requestedPath, "\0")) {
    http_response_code(400);

    exit;
}

$requestedPath = ltrim(str_replace('\\', '/', $requestedPath), '/');

foreach (explode('/', $requestedPath) as $segment) {
    if ('' === $segment || '.' === $segment || '..' === $segment) {
        http_response_code(400);

        exit;
    }
}

// Authorization gate: being logged in is not being related to THIS project - without this,
// any authenticated user (a student in a different course, even the platform admin) could open
// another project's cached assets just by guessing/observing its folder name.
$localFolder = explode('/', $requestedPath)[0];
if (!oel_can_view_page_project_by_folder($localFolder)) {
    http_response_code(403);

    exit;
}

$allowedExtensions = [
    // Imágenes
    'jpg' => ['image/jpeg', ['image/jpeg'], false],
    'jpeg' => ['image/jpeg', ['image/jpeg'], false],
    'png' => ['image/png', ['image/png'], false],
    'gif' => ['image/gif', ['image/gif'], false],
    'svg' => ['image/svg+xml', ['image/svg+xml', 'text/html', 'text/xml', 'text/plain'], false],
    'webp' => ['image/webp', ['image/webp'], false],
    'bmp' => ['image/bmp', ['image/bmp', 'image/x-bmp', 'image/x-ms-bmp'], false],
    'ico' => ['image/x-icon', ['image/x-icon', 'image/vnd.microsoft.icon'], false],
    // Audio / Vídeo
    'mp3' => ['audio/mpeg', ['audio/mpeg'], false],
    'mp4' => ['video/mp4', ['video/mp4'], false],
    // Documentos inline
    'pdf' => ['application/pdf', ['application/pdf'], false],
    'html' => ['text/html; charset=utf-8', ['text/html', 'text/plain'], false],
    'css' => ['text/css', ['text/plain', 'text/css'], false],
    'js' => ['application/javascript', ['text/plain', 'application/javascript'], false],
    'json' => ['application/json', ['text/plain', 'application/json'], false],
    'txt' => ['text/plain', ['text/plain'], false],
    // Office OpenXML (son ZIPs internamente)
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], true],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ['application/zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'], true],
    'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ['application/zip', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'], true],
    // OpenDocument
    'odt' => ['application/vnd.oasis.opendocument.text',
        ['application/zip', 'application/vnd.oasis.opendocument.text'], true],
    'ods' => ['application/vnd.oasis.opendocument.spreadsheet',
        ['application/zip', 'application/vnd.oasis.opendocument.spreadsheet'], true],
    'odp' => ['application/vnd.oasis.opendocument.presentation',
        ['application/zip', 'application/vnd.oasis.opendocument.presentation'], true],
    'otp' => ['application/vnd.oasis.opendocument.presentation-template',
        ['application/zip'], true],
];

$ext = strtolower(pathinfo($requestedPath, \PATHINFO_EXTENSION));
if (!isset($allowedExtensions[$ext])) {
    http_response_code(403);

    exit;
}

$fsPath = 'CStudio/editor/img_cache/'.$requestedPath;
$pluginFileSystem = Container::getPluginsFileSystem();

if (!$pluginFileSystem->fileExists($fsPath)) {
    if ('css' === $ext && 'customcode.css' === basename($requestedPath)) {
        header('Content-Type: text/css; charset=utf-8');
        header('Content-Length: 0');
        header('Cache-Control: private, max-age=60');
        header('X-Content-Type-Options: nosniff');

        exit;
    }

    http_response_code(404);

    exit;
}

$stream = $pluginFileSystem->readStream($fsPath);
$headerBytes = fread($stream, 8192);
fclose($stream);

$finfo = new finfo(\FILEINFO_MIME_TYPE);
$detectedMime = $finfo->buffer($headerBytes);

[$contentType, $allowedMimes, $forceDownload] = $allowedExtensions[$ext];

if (!in_array($detectedMime, $allowedMimes, true)) {
    http_response_code(403);

    exit;
}

header('Content-Type: '.$contentType);
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');

if ($forceDownload) {
    header('Content-Disposition: attachment; filename="'.basename($requestedPath).'"');
}

if ('svg' === $ext) {
    // Defense in depth: an SVG is already sanitized at upload/copy time, but it is sanitized
    // again here, and a strict CSP is sent, so a direct navigation to this URL cannot run a
    // <script> even if something upstream missed it (keeping the response inline, not
    // Content-Disposition: attachment, since these are rendered as <img> inside CStudio pages).
    header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'");
    $svgContent = (string) $pluginFileSystem->read($fsPath);
    $sanitized = (new SvgSanitizer())->sanitize($svgContent);
    $output = (false !== $sanitized) ? $sanitized : '';
    header('Content-Length: '.strlen($output));

    echo $output;

    exit;
}

$fileSize = $pluginFileSystem->fileSize($fsPath);
header('Content-Length: '.$fileSize);

$stream = $pluginFileSystem->readStream($fsPath);

fpassthru($stream);
fclose($stream);
