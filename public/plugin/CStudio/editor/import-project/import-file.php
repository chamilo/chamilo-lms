<?php

use Chamilo\CoreBundle\Framework\Container;
use enshrined\svgSanitize\Sanitizer as SvgSanitizer;

require_once __DIR__.'/../../0_dal/dal.global_lib.php';
ob_start();
?>
<!doctype html>
  <html lang="en" >
  <head>
  
  <meta charset="utf-8" />
  <title>Import Studio</title>

  <?php

    ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);

ini_set('max_execution_time', 700);

require_once __DIR__.'/../../ajax/inc/functions.php';

require_once __DIR__.'/../../0_dal/dal.vdatabase.php';
$VDB = new VirtualDatabase();

require_once __DIR__.'/../../0_dal/dal.global_lib.php';

require_once __DIR__.'/../../inc/tranformSource.php';

require_once __DIR__.'/../../0_dal/dal.save.php';

require_once __DIR__.'/../../0_dal/dal.insert.php';

require_once __DIR__.'/../../0_dal/dal.getpaths.php';

require_once __DIR__.'/../../inc/csrf_token.php';

$version = '1.11.26-43';
$idPage = 0;
$action = '';

$oel_token = isset($_GET['cotk']) ? $_GET['cotk'] : '';
$cotk = isset($_GET['cotk']) ? $_GET['cotk'] : '';

// CSRF gate: validate the per-user token for every caller, admins included.
// The previous "platform admin skips CSRF" exemption let any admin session be
// CSRF-attacked into authoring arbitrary asset uploads.
if (false == validateCSRFToken($oel_token, $VDB->w_api_get_user_id())) {
    echo 'CSRF token is not valid or has expired. Form submission rejected.'.$version;

    exit;
}

if (!file_exists('files')) {
    //mkdir('files', 0777, true);
}
if (!file_exists('files/tmp')) {
    //mkdir('files/tmp', 0777, true);
}
// Authorization gate: deny anonymous and non-teacher outright. The previous
// nested check let anonymous callers fall through to the upload form.
// The editor opens this page without the course, so the course of the project decides too.
if ($VDB->w_api_is_anonymous()
    || (!$VDB->w_api_is_allowed_to_edit() && !oel_can_edit_page_project((int) ($_GET['id'] ?? 0)))
) {
    echo 'Context status is not valid or has expired. Form submission rejected ! '.$version;

    exit;
}

if (isset($_GET['id'])) {
    $idPage = (int) $_GET['id'];
    $action = isset($_GET['action']) ? $VDB->remove_XSS($_GET['action']) : 'step1';
    $typefile = isset($_GET['typefile']) ? $VDB->remove_XSS($_GET['typefile']) : '';
} else {
    echo 'Error'.$version;

    exit;
}

// Authorization gate: id names the project the uploaded file is written into (see the 'present'
// action below). Without this check any teacher could write into ANY other teacher's project by
// supplying its page id.
if (!oel_can_edit_page_project($idPage)) {
    echo 'User rejected.';

    exit;
}

?>

  <script src="../jscss/jquery.js?v=<?php echo $version; ?>"></script>
  <link href="../jscss/oel-teachdoc.css?v=<?php echo $version; ?>" rel="stylesheet" />
  <link href="../templates/styles/classic-ux.css?v=<?php echo $version; ?>" rel="stylesheet"/>
  <link href="css/style.css?v=<?php echo $version; ?>" rel="stylesheet"/>

</head>
<body style="background-color:rgb(246, 247, 247);" >
    
    <?php if ('step1' == $action) { ?>
      
      <center>
        
        <h3>Direct import file</h3>
        <div id="run" style="text-align:center;" >
          <form class="uploader" action="inc/big-upload.php?action=post-unsupported&uploadKind=asset&idPage=<?php echo $idPage; ?>&cotk=<?php echo htmlspecialchars($cotk, ENT_QUOTES, 'UTF-8'); ?>" method="post" enctype="multipart/form-data" id="bigUploadForm">

          <?php if ('13' == $typefile) { ?>
              <input type="file" id="bigUploadFile" onchange="readURL(this);" name="bigUploadFile" accept=".jpg,.png,.gif,.svg" />
          <?php } else { ?>
              <input type="file" id="bigUploadFile" name="bigUploadFile" accept=".jpg,.png,.gif,.svg,.mp3,.mp4,.pdf,.odt,.ods,.odp,.otp,.xlsx,.docx,.pptx" />
          <?php } ?>

              <div id="bigUploadProgressBarContainer" >
                <div id="bigUploadProgressBarFilled"></div>
              </div>

              <button class=" btn btn-primary " name="button" type="button" onclick="upload();<?php if ('13' == $typefile) { ?>showImgPrev();<?php } ?>" id="bigUploadSubmit" >
              <em class="fa fa-upload"></em>Upload</button>

              <input type="button" class="bigUploadButton bigUploadAbort" style="display:none;" value="Annuler" onclick="abort();" />
              <input id="scormid" name="scormid" type="hidden" value="testsco" />
              <input type="hidden" name="cotk" value="<?php echo htmlspecialchars($cotk, ENT_QUOTES, 'UTF-8'); ?>" />
              <input type="hidden" name="uploadKind" value="asset" />

          </form>
          <script>
              window.cstudioCotk = <?php echo json_encode($cotk); ?>;
              window.cstudioUploadKind = 'asset';
              window.cstudioContext = '&idPage=<?php echo $idPage; ?>';
          </script>
          
          <?php if ('13' == $typefile) { ?>
            <p style="text-align:center;" >
            <img id="imgpreviewFile" src="#" style="display:none;height:120px;width:auto;" /></p>
            <script>
              function readURL(input) {
                if (input.files && input.files[0]) {
                    var reader = new FileReader();
                    reader.onload = function (e) {
                        $('#imgpreviewFile').attr('src', e.target.result);
                    };

                    reader.readAsDataURL(input.files[0]);
                }
              }
              function showImgPrev(){
                $('#imgpreviewFile').css('display','block');
              }
            </script>
          <?php } ?>

        </div>

      </center>

      <div id="bigUploadTimeRemaining"></div>
      <div id="bigUploadResponse"></div>
      <div id="finalNameSrc"></div>
      
      <?php $lk = $VDB->w_get_path(WEB_PLUGIN_PATH).'CStudio/editor/import-project/import-file.php?cotk='.$cotk.'&id='.$idPage; ?>
      
      <div id="linkact" style="display:none;" ><?php echo $lk; ?></div>
      
      <div id="see" style="display:none;" >
        <img style="margin:15px;" src="../img/cube-oe.gif" />
      </div>

      <script src="js/big_upload.js?v=<?php echo $version; ?>"></script>
      <script src="js/init_oel.js?v=<?php echo $version; ?>"></script>

    <?php } ?>
    
    <?php if ('present' == $action) { ?>

      <center>
      
      <h3>&nbsp;</h3>

      <?php

        $finalPathW = '';
        $namFileF = '';
        if (isset($_GET['namesrc'])) {
            // basename() strips any path component the client might add; the session check
            // below only trusts this exact stored name if big-upload.php itself recorded the
            // CURRENT user as its uploader, so a different user cannot use it as a source just
            // by guessing or observing its filename.
            $namFile = basename((string) $_GET['namesrc']);
            $fileIsOwnedByCurrentUser = ($_SESSION['cstudio_uploaded_zip_owner'][$namFile] ?? null) === $VDB->w_api_get_user_id();

            if ($fileIsOwnedByCurrentUser && isFileDirectUpload($namFile)) {
                $pluginFileSystem = Container::getPluginsFileSystem();
                if ($pluginFileSystem->fileExists(api_get_folder_imporfiles().$namFile)) {
                    $localFolder = get_local_folder($idPage);
                    $filePathNg = "CStudio/editor/img_cache/$localFolder";
                    if (!$pluginFileSystem->directoryExists($filePathNg)) {
                        $pluginFileSystem->createDirectory($filePathNg);
                    }
                    if (!$pluginFileSystem->directoryExists($filePathNg)) {
                        echo "<span style='color:red;' >Error folder imgcache not exist !</span></br>";
                    }

                    if (!$pluginFileSystem->fileExists("$filePathNg/$namFile")) {
                        $namFileNeo = get_clean_idstring(filter_filename($namFile));

                        $ext = strtolower(pathinfo($namFileNeo, \PATHINFO_EXTENSION));
                        if ('svg' === $ext) {
                            // Defense in depth: big-upload.php already sanitizes an SVG at
                            // upload time, but this copies it into the location img-cache.php
                            // actually serves, so it is sanitized again here regardless of how
                            // it got into api_get_folder_imporfiles().
                            $sanitized = (new SvgSanitizer())->sanitize(
                                (string) $pluginFileSystem->read(api_get_folder_imporfiles().$namFile)
                            );
                            $wrote = false !== $sanitized && '' !== trim($sanitized);
                            if ($wrote) {
                                $pluginFileSystem->write("$filePathNg/$namFileNeo", $sanitized);
                            }
                        } else {
                            $stream = $pluginFileSystem->readStream(api_get_folder_imporfiles().$namFile);
                            $pluginFileSystem->writeStream("$filePathNg/$namFileNeo", $stream);
                            $wrote = true;
                        }

                        if ($wrote && $pluginFileSystem->fileExists("$filePathNg/$namFileNeo")) {
                            // echo "File is OK";
                            $namFileF = $VDB->w_get_path(WEB_PLUGIN_PATH).'CStudio/img-cache.php?path='.rawurlencode($localFolder.'/'.$namFileNeo);
                        } else {
                            // echo "Error Upload";
                            $namFileF = 'errorupload';
                        }
                    } else {
                        // echo "File already exist";
                        $namFileF = 'filexist';
                    }
                } else {
                    // echo "Error Upload";
                    $namFileF = 'errorupload';
                }
            } else {
                // echo "File not authorized !";
                $namFileF = 'filenot';
            }
        }

        ?>
      </center>
      
      <script>parent.postMessage("importfileok:<?php echo $namFileF; ?>", "*")</script>
      
    <?php } ?>

</body>
</html>

<?php
  ob_end_flush();
?>
