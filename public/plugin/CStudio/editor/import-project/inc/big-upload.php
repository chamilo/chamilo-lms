<?php

declare(strict_types=1);

require_once __DIR__.'/../../../0_dal/dal.global_lib.php';
require_once __DIR__.'/../../../inc/csrf_token.php';

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Security\Upload\AntivirusGuard;
use enshrined\svgSanitize\Sanitizer as SvgSanitizer;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BigUpload
{
    /**
     * Temporary directory for uploading files.
     */
    public const TEMP_DIRECTORY = '../files/tmp/';

    /**
     * Directory files will be moved to after the upload is completed.
     */
    public const MAIN_DIRECTORY = '../files/';

    /**
     * Max allowed filesize. This is for unsupported browsers and
     * as an additional security check in case someone bypasses the js filesize check.
     *
     * This must match the value specified in main.js
     */
    public const MAX_SIZE = 2147483648;

    /**
     * Temporary directory.
     *
     * @var string
     */
    private $tempDirectory;

    /**
     * Directory for completed uploads.
     *
     * @var string
     */
    private $mainDirectory;

    /**
     * Name of the temporary file. Used as a reference to make sure chunks get written to the right file.
     *
     * @var string
     */
    private $tempName;

    /**
     * Constructor function, sets the temporary directory and main directory.
     */
    public function __construct()
    {
        $this->setTempDirectory(Container::getCacheDir().'cstudio_upload/');
        $this->setMainDirectory('CStudio/editor/import-project/files/');
    }

    /**
     * Create a random file name for the file to use as it's being uploaded.
     *
     * @param string $value Temporary filename
     */
    public function setTempName($value = null): void
    {
        if ($value) {
            $this->tempName = $value;
        } else {
            $this->tempName = mt_rand().'.tmp';
        }
    }

    /**
     * Return the name of the temporary file.
     *
     * @return string Temporary filename
     */
    public function getTempName()
    {
        return $this->tempName;
    }

    /**
     * Set the name of the temporary directory.
     *
     * @param string $value Temporary directory
     */
    public function setTempDirectory($value)
    {
        $this->tempDirectory = $value;

        return true;
    }

    /**
     * Return the name of the temporary directory.
     *
     * @return string Temporary directory
     */
    public function getTempDirectory()
    {
        return $this->tempDirectory;
    }

    /**
     * Set the name of the main directory.
     *
     * @param string $value Main directory
     */
    public function setMainDirectory($value): void
    {
        $this->mainDirectory = $value;
    }

    /**
     * Return the name of the main directory.
     *
     * @return string Main directory
     */
    public function getMainDirectory()
    {
        return $this->mainDirectory;
    }

    /**
     * Function to upload the individual file chunks.
     *
     * @return string JSON object with result of upload
     */
    public function uploadFile()
    {
        // Make sure the total file we're writing to hasn't surpassed the file size limit
        if (file_exists($this->getTempDirectory().$this->getTempName())) {
            if (filesize($this->getTempDirectory().$this->getTempName()) > self::MAX_SIZE) {
                $this->abortUpload();

                return json_encode([
                    'errorStatus' => 1,
                    'errorText' => 'File is too large.',
                ]);
            }
        }

        if (!is_dir($this->tempDirectory)) {
            mkdir($this->tempDirectory, 0777, true);
        }

        // Open the raw POST data from php://input
        $fileData = file_get_contents('php://input');

        // Write the actual chunk to the larger file
        $handle = fopen($this->getTempDirectory().$this->getTempName(), 'a');

        fwrite($handle, $fileData);
        fclose($handle);

        return json_encode([
            'key' => $this->getTempName(),
            'errorStatus' => 0,
        ]);
    }

    /**
     * Function for cancelling uploads while they're in-progress; deletes the temp file.
     *
     * @return string JSON object with result of deletion
     */
    public function abortUpload()
    {
        if (file_exists($this->getTempDirectory().$this->getTempName())) {
            if (unlink($this->getTempDirectory().$this->getTempName())) {
                return json_encode(['errorStatus' => 0]);
            }
        }

        return json_encode([
            'errorStatus' => 1,
            'errorText' => 'Unable to delete temporary file.',
        ]);
    }

    /**
     * Function to rename and move the finished file.
     *
     * @param mixed $path
     * @param mixed $mode
     *
     * @return string JSON object with result of rename
     */
    public function rmkdir($path, $mode = 0777)
    {
        $path = rtrim(preg_replace(['/\\\/', '/\/{2,}/'], '/', $path), '/');
        $e = explode('/', ltrim($path, '/'));
        if ('/' == substr($path, 0, 1)) {
            $e[0] = '/'.$e[0];
        }
        $c = count($e);
        $cp = $e[0];
        for ($i = 1; $i < $c; $i++) {
            if (!is_dir($cp) && !@mkdir($cp, $mode)) {
                return false;
            }
            $cp .= '/'.$e[$i];
        }

        return @mkdir($path, $mode);
    }

    public function finishUpload($finalName, $scormid)
    {
        $tempFilePath = $this->getTempDirectory().$this->getTempName();

        if (!cstudio_upload_extension_allowed((string) $finalName)) {
            if (file_exists($tempFilePath)) {
                @unlink($tempFilePath);
            }

            return json_encode([
                'errorStatus' => 1,
                'errorText' => 'File extension not allowed.',
            ]);
        }

        // Stored under a server-generated, unguessable name: the caller-supplied finalName is
        // user-controlled, and two different users uploading a file with the same name would
        // otherwise collide on the same storage path, letting one user's ownership record
        // (below) silently overwrite the other's. The extension is kept so cstudio_upload_
        // extension_allowed() and the SVG branch below can still tell what kind of file it is.
        $extension = strtolower(pathinfo((string) $finalName, \PATHINFO_EXTENSION));
        $storedName = bin2hex(random_bytes(16)).('' !== $extension ? '.'.$extension : '');

        if (file_exists($tempFilePath)) {
            $guard = Container::$container->get(AntivirusGuard::class);
            $snapshot = null;
            $stream = null;
            try {
                $source = $tempFilePath;
                if ($guard->isEnabled()) {
                    $snapshot = tempnam(sys_get_temp_dir(), 'chamilo_av_');
                    if (false === $snapshot || !copy($tempFilePath, $snapshot)) {
                        throw new HttpException(503, 'File upload rejected: antivirus scan could not be completed.');
                    }
                    $source = $snapshot;
                    $guard->assertPath($source, (string) $finalName, 'cstudio');
                }
                $pluginFileSystem = Container::getPluginsFileSystem();
                $fsDest = $this->mainDirectory.$storedName;

                if ('svg' === $extension) {
                    // Uploaded SVG content is only antivirus-scanned above, never sanitized: a
                    // <script> tag or an event-handler attribute inside it would execute whenever
                    // the file is later served inline (img-cache.php). Sanitize with the same
                    // library core document uploads use (ResourceController) before the file is
                    // ever written to its destination.
                    $sanitized = (new SvgSanitizer())->sanitize((string) file_get_contents($source));
                    if (false === $sanitized || '' === trim($sanitized)) {
                        throw new HttpException(400, 'Invalid or unsafe SVG file.');
                    }
                    $pluginFileSystem->write($fsDest, $sanitized);
                } else {
                    $stream = fopen($source, 'rb');
                    if (false === $stream) {
                        throw new HttpException(400, 'Unable to read uploaded file.');
                    }
                    $pluginFileSystem->writeStream($fsDest, $stream);
                }
            } catch (HttpException $exception) {
                @unlink($tempFilePath);

                return json_encode(['errorStatus' => 1, 'errorText' => $exception->getMessage()]);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
                if (is_string($snapshot)) {
                    @unlink($snapshot);
                }
            }
            unlink($tempFilePath);

            if ($pluginFileSystem->fileExists($fsDest)) {
                // Record who uploaded this file under this exact stored name: import.php's
                // 'present' action (for a zip) checks this before extracting, so a different
                // user cannot use it as a source just by guessing or observing its filename.
                $_SESSION['cstudio_uploaded_zip_owner'][$storedName] = api_get_user_id();

                return json_encode(['errorStatus' => 0, 'errorText' => 'OK', 'finalName' => $storedName]);
            }
        }

        return json_encode([
            'errorStatus' => 1,
            'errorText' => 'Unable to move file after uploading: '.$this->mainDirectory.$storedName,
        ]);
    }

    /**
     * Basic php file upload function, used for unsupported browsers.
     * The output on success/failure is very basic, and it would be best to have these errors return the user to index.html
     * with the errors printed on the form, but that is beyond the scope of this project as it is very application specific.
     *
     * @param mixed $scormid
     *
     * @return string Success or failure of upload
     */
    public function postUnsupported($scormid)
    {
        $name = disable_dangerous_file(api_replace_dangerous_char((string) ($_FILES['bigUploadFile']['name'] ?? '')));

        if (!cstudio_upload_extension_allowed($name)) {
            return 'File extension not allowed.';
        }

        $tempName = $_FILES['bigUploadFile']['tmp_name'];

        if (filesize($tempName) > self::MAX_SIZE) {
            return 'File is too large.';
        }

        $pluginFileSystem = Container::getPluginsFileSystem();

        // Stored under a server-generated, unguessable name for the same reason as
        // finishUpload(): the caller-supplied name is user-controlled, and two different users
        // uploading a file with the same name would otherwise collide on the same storage path.
        $extension = strtolower(pathinfo($name, \PATHINFO_EXTENSION));
        $storedName = bin2hex(random_bytes(16)).('' !== $extension ? '.'.$extension : '');
        $fsDest = $this->mainDirectory.$storedName;

        if ('svg' === $extension) {
            // Same sanitization as finishUpload(): this method is the fallback upload path for
            // browsers that cannot do chunked uploads, so it must not skip it.
            $sanitized = (new SvgSanitizer())->sanitize((string) file_get_contents($tempName));
            if (false === $sanitized || '' === trim($sanitized)) {
                return 'Invalid or unsafe SVG file.';
            }
            $pluginFileSystem->write($fsDest, $sanitized);
        } else {
            $stream = fopen($tempName, 'rb');
            $pluginFileSystem->writeStream($fsDest, $stream);
            fclose($stream);
        }

        // Record who uploaded this file under this exact stored name: import.php's 'present'
        // action (for a zip) checks this before extracting, so a different user cannot use it
        // as a source just by guessing or observing its filename.
        $_SESSION['cstudio_uploaded_zip_owner'][$storedName] = api_get_user_id();

        return '<div></div>';
    }
}

/**
 * Resolve the allowlist of extensions accepted by the upload endpoint, based on
 * the caller-declared `uploadKind`:
 *  - "zip"   → import.php (whole project archive, extracted server-side)
 *  - "asset" → import-file.php (single image/audio/video/document embedded by the editor)
 * Defaults to "zip" so an unset value cannot widen the surface.
 */
function cstudio_upload_extension_allowed(string $filename): bool
{
    $kind = isset($_REQUEST['uploadKind']) ? (string) $_REQUEST['uploadKind'] : 'zip';
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

    $allowlist = match ($kind) {
        'asset' => [
            'jpg', 'jpeg', 'png', 'gif', 'svg', 'webp',
            'mp3', 'wav', 'ogg', 'm4a',
            'mp4', 'webm', 'ogv',
            'pdf', 'odt', 'ods', 'odp', 'otp',
            'xlsx', 'docx', 'pptx',
        ],
        default => ['zip'],
    };

    return in_array($ext, $allowlist, true);
}

// Require an authenticated teacher session. The previous check only enforced
// "any logged-in user", which let a student plant a ZIP that an anonymous
// follow-up request (cotk=-2) could then extract and trigger.
if (empty(api_get_user_id()) || !api_is_allowed_to_edit()) {
    http_response_code(403);
    echo json_encode(['errorStatus' => 1, 'errorText' => 'Forbidden']);
    exit;
}

// CSRF: the upload endpoint mutates server state, so it must be gated by the
// per-user token, not just by session existence.
$oel_token = isset($_GET['cotk']) ? (string) $_GET['cotk'] : (isset($_POST['cotk']) ? (string) $_POST['cotk'] : '');
if (false === validateCSRFToken($oel_token, api_get_user_id())) {
    http_response_code(403);
    echo json_encode(['errorStatus' => 1, 'errorText' => 'Invalid CSRF token']);
    exit;
}

// Instantiate the class
$bigUpload = new BigUpload();

// Set the temporary filename
$tempName = null;
if (isset($_GET['key'])) {
    $tempName = $_GET['key'];
}
if (isset($_POST['key'])) {
    $tempName = $_POST['key'];
}

if (!empty($tempName)) {
    $tempName = api_replace_dangerous_char($tempName);
    $tempName = disable_dangerous_file($tempName);
}

$bigUpload->setTempName($tempName);

// Register the final filename in session when the first chunk arrives with ?name=
// so that finish cannot be tricked into using an attacker-controlled POST value.
$sessionKey = 'cstudio_bigupload';
if (!isset($_SESSION[$sessionKey])) {
    $_SESSION[$sessionKey] = [];
}
if (isset($_GET['name']) && '' !== $bigUpload->getTempName()) {
    $_SESSION[$sessionKey][$bigUpload->getTempName()] = disable_dangerous_file(
        api_replace_dangerous_char((string) $_GET['name'])
    );
}

switch ($_GET['action']) {
    case 'upload':
        print $bigUpload->uploadFile();

        break;

    case 'abort':
        print $bigUpload->abortUpload();
        unset($_SESSION[$sessionKey][$bigUpload->getTempName()]);

        break;

    case 'finish':
        $finalName = $_SESSION[$sessionKey][$bigUpload->getTempName()] ?? '';
        print $bigUpload->finishUpload($finalName, $_POST['scormid']);
        unset($_SESSION[$sessionKey][$bigUpload->getTempName()]);

        break;

    case 'post-unsupported':
        print $bigUpload->postUnsupported($_POST['scormid']);

        break;
}
