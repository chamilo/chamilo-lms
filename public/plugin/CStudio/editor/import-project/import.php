<?php

use Chamilo\CoreBundle\Framework\Container;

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
$cid = isset($_GET['cid']) ? $VDB->remove_XSS($_GET['cid']) : '';
$oel_token = isset($_GET['cotk']) ? $_GET['cotk'] : '';
$cotk = $oel_token;
$iduser = $VDB->w_api_get_user_id();

if (1 == $log) {
    echo '<br/>Session ID: '.session_id();
    echo '<br/>Session status: '.session_status();
    echo '<br/>Session data: ';
    print_r($_SESSION);
    echo '<br/>CSRF token from URL: '.$oel_token;
    echo '<br/>User ID: '.$iduser;
}

if (false == validateCSRFToken($oel_token, $iduser)) {
    Display::display_header();
    echo 'CSRF token is not valid or has expired. Form submission rejected. (v'.$version.' u'.$iduser.')';
    if (1 == $log) {
        $ctr_token = savedCSRFToken($iduser);
        echo '<br />CSRF token is '.$oel_token;
        echo '<br />Saved CSRF token is '.$ctr_token;
    }
    Display::display_footer();

    exit;
}

// Authorization gate: deny anonymous and non-teacher outright. The previous
// code only enforced the role check when the caller was already logged in,
// letting anonymous requests with cotk=-2 reach the ZIP extractor below.
if ($VDB->w_api_is_anonymous() || !$VDB->w_api_is_allowed_to_edit()) {
    echo 'Context token is not valid or has expired. User rejected ! v'.$version;

    exit;
}

if (isset($_GET['id'])) {
    $idPage = (int) $_GET['id'];
} else {
    if (!isset($_GET['cid'])) {
        echo 'Context token is not valid or has expired. Form submission rejected !! v'.$version;

        exit;
    }
}

?>

  <script src="../jscss/jquery.js?v=<?php echo $version; ?>"></script>
  <link href="../jscss/oel-teachdoc.css?v=<?php echo $version; ?>" rel="stylesheet" />
  <link href="../templates/styles/classic-ux.css?v=<?php echo $version; ?>" rel="stylesheet"/>
     
</head>
<body style="background-color:#D8D8D8;" >
    
  <div class="ludimenu"  style="z-index: 1000;">
    <div class="luditopheader"></div>
    <div class="ludimenuteachdoc" style="height: 360px;"></div>
    <a class="tool-base" href="#" ></a>
    <?php
  if ('' == $cid) { ?>
      <a id="tool-quit" name="tool-quit" class="tool-quit tool-base" href="../index.php?id=<?php echo $idPage; ?>&cotk=<?php echo generateCSRFToken(api_get_user_id()); ?>" >
      <div>Quit</div>
      </a>
    <?php } else { ?>
      <a id="tool-quit" name="tool-quit" class="tool-quit tool-base" href="<?php echo $VDB->w_course_path($cid).'&cotk='.generateCSRFToken(api_get_user_id()); ?>" >
      <div>Quit</div>
      </a>
    <?php }
    echo '<p style="position:absolute;text-align:center;bottom:10px;width:100%;">Version&nbsp;'.$version.'</p>';
?>
    
  </div>
  
  <div class="center-import" >
    
    <?php if ('step1' == $action) { ?>
      <h2>Import project</h2>
      <div id="run" >
        <form action="inc/big-upload.php?action=post-unsupported&uploadKind=zip&cotk=<?php echo htmlspecialchars($cotk, ENT_QUOTES, 'UTF-8'); ?>" method="post" enctype="multipart/form-data" id="bigUploadForm">
            <input type="file" id="bigUploadFile" name="bigUploadFile" accept=".zip" />
            <button class=" btn btn-primary " name="button" type="button" onclick="upload();" id="bigUploadSubmit" ><em class="fa fa-upload"></em> Upload</button>
            <input type="button" class="bigUploadButton bigUploadAbort" style="display:none;" value="Annuler" onclick="abort();" />
            <input id="scormid" name="scormid" type="hidden" value="testsco" />
            <input type="hidden" name="cotk" value="<?php echo htmlspecialchars($cotk, ENT_QUOTES, 'UTF-8'); ?>" />
            <input type="hidden" name="uploadKind" value="zip" />
        </form>
        <script>
            window.cstudioCotk = <?php echo json_encode($cotk); ?>;
            window.cstudioUploadKind = 'zip';
        </script>
        <div id="bigUploadProgressBarContainer" >
            <div id="bigUploadProgressBarFilled"></div>
        </div>
      </div>

      <div id="bigUploadTimeRemaining"></div>
      <div id="bigUploadResponse"></div>
      <div id="finalNameSrc"></div>
      
      <?php
    $lk = $VDB->w_get_path(WEB_PLUGIN_PATH).'CStudio/editor/import-project/import.php?cid='.$cid.'&cotk='.$cotk.'&id='.$idPage;
        ?>
      
      <div id="linkact" style="display:none;" ><?php echo $lk; ?></div>

      <div id="see" style="display:none;" >
        <img style="margin:15px;" src="../img/cube-oe.gif" />
      </div>

      <script src="js/big_upload.js?v=<?php echo $version; ?>"></script>
      <script src="js/init_oel.js?v=<?php echo $version; ?>"></script>

    <?php } ?>

    <?php if ('present' == $action) { ?>

      <h2>Project detail</h2>

      <?php

            // A random suffix, not just idPage + a timestamp: the folder name doubles as a
        // session-bound capability (see cstudio_import_tmp_folders below), so it must not be
        // guessable or liable to collide with another import happening at the same second.
        $tmpFolderW = $idPage.'-'.bin2hex(random_bytes(16));
        $finalPathW = '';

        if (isset($_GET['namesrc'])) {
            $namFileZip = basename((string) $_GET['namesrc']);
            $pluginFileSystem = Container::getPluginsFileSystem();

            // Only the user who uploaded this exact archive (recorded by big-upload.php's
            // finishUpload()/postUnsupported() at upload time) may extract it: otherwise one
            // teacher could extract another teacher's uploaded-but-not-yet-imported archive by
            // guessing or observing its stored filename.
            $zipIsOwnedByCurrentUser = ($_SESSION['cstudio_uploaded_zip_owner'][$namFileZip] ?? null) === $iduser;

            if ($zipIsOwnedByCurrentUser
                && $pluginFileSystem->fileExists(api_get_folder_imporfiles().$namFileZip)
                && !$pluginFileSystem->directoryExists(api_get_folder_importmp().$tmpFolderW)
            ) {
                if (class_exists('ZipArchive')) {
                    $zip = new ZipArchive();
                    // tempnam() generates an unpredictable name: the previous name (derived from
                    // namFileZip) was a predictable intermediate path another request could have
                    // raced or collided with while this one was still extracting.
                    $tmpZipPath = tempnam(Container::getCacheDir(), 'cstudio_import_');
                    $zipStream = $pluginFileSystem->readStream(api_get_folder_imporfiles().$namFileZip);
                    file_put_contents($tmpZipPath, $zipStream);
                    fclose($zipStream);

                    if (true === $zip->open($tmpZipPath)) {
                        $fsBasePath = api_get_folder_importmp().$tmpFolderW;
                        for ($zi = 0; $zi < $zip->numFiles; $zi++) {
                            $stat = $zip->statIndex($zi);
                            $entryName = $stat['name'];

                            // Reject zip-slip and executable extensions. Without this filter
                            // a top-level evil.php entry would be written verbatim into the
                            // plugins filesystem, where the LFI sink could include it.
                            if (!cstudio_is_safe_zip_entry($entryName)) {
                                continue;
                            }

                            $entryPath = $fsBasePath.'/'.$entryName;
                            if (str_ends_with($entryName, '/')) {
                                $pluginFileSystem->createDirectory($entryPath);
                            } else {
                                $stream = $zip->getStream($entryName);
                                $pluginFileSystem->writeStream($entryPath, $stream);
                                fclose($stream);
                            }
                        }
                        $zip->close();
                        unlink($tmpZipPath);

                        if ($pluginFileSystem->directoryExists($fsBasePath)) {
                            $finalPathW = $fsBasePath;

                            // The raw uploaded archive is only needed to extract it: once
                            // extraction has happened, remove it so it doesn't linger as
                            // separate leftover state alongside the extracted folder.
                            $pluginFileSystem->delete(api_get_folder_imporfiles().$namFileZip);
                            unset($_SESSION['cstudio_uploaded_zip_owner'][$namFileZip]);
                        }
                    }
                }
            }
        }

        if ('' == $finalPathW) {
            echo "<p style='color:red;' >Error not find the folder source</p>";
        }

        if ($pluginFileSystem->fileExists($finalPathW.'/exportdata/0-base_html.txt')) {
            echo "<p style='color:green;' >Source is OK</p>";

            $nbPages = 0;

            for ($i = 0; $i <= 100; $i++) {
                if ($pluginFileSystem->fileExists($finalPathW.'/exportdata/'.$i.'-base_html.txt')) {
                    $nbPages++;
                }
            }

            if ($nbPages > 0) {
                // Bind this freshly-extracted import to the user who just uploaded it: the
                // 'create' and 'create2' actions below verify the fold value they receive
                // against this before trusting it as a source to read from or copy out of,
                // since the folder name itself (idPage + a timestamp) is otherwise guessable
                // and not scoped to any particular user.
                $_SESSION['cstudio_import_tmp_folders'][$tmpFolderW] = $iduser;

                echo "<p style='color:green;' >$nbPages pages detected</p>";

                echo '</br>';
                echo "<a href='import.php?cid=".$cid.'&id='.$idPage.'&action=create&namesrc='.$namFileZip.'&fold='.$tmpFolderW.'&cotk='.$cotk."' ";
                echo "style='border:solid 1px gray;padding:7px;cursor:pointer;color:white;' ";
                echo "class='gjs-one-bg ludiButtonSave' >Import</a>";

                echo '<script>';
                echo 'setTimeout(function(){';
                echo " $('#inlineFrameShowImport').attr('src','".'files/tmp/'.$tmpFolderW."/index.html');";
                echo '},600);';
                echo '</script>';

                echo '<iframe id="inlineFrameShowImport" class="inlineFrameShowImport" ';
                echo 'width="300" height="200" ';
                echo 'src="files/index.html"> ';
                echo '</iframe> ';
            } else {
                echo "<p style='color:red;' >This project is not valid</p>";
            }
        } else {
            echo "<p style='color:red;' >This project is not valid</p>";
        }

        ?>

    <?php } ?>
    
    <?php

    if ('create' == $action) {
        echo '<h2>Project creation</h2>';

        $tmpFolderW = $_GET['fold'];
        $pluginFileSystem = Container::getPluginsFileSystem();

        // Only the user whose own upload extracted this folder may read from it: otherwise an
        // attacker could use another teacher's in-progress import as their own project's
        // source content, since the folder name itself is guessable (idPage + a timestamp).
        if (($_SESSION['cstudio_import_tmp_folders'][$tmpFolderW] ?? null) !== $iduser) {
            echo 'User rejected.';

            exit;
        }

        if ($pluginFileSystem->directoryExists(api_get_folder_importmp().$tmpFolderW)) {
            $tmpImgCache = api_get_folder_importmp().$tmpFolderW.'/img_cache/';
            $tmpFolderWork = api_get_folder_importmp().$tmpFolderW.'/exportdata/';

            $base_css = '';
            $base_html = '';
            $GpsComps = '';
            $GpsStyle = '';
            $Goptions = '';
            $Gtitle = '';
            $Gbehavior = 0;
            $Gcolors = '';
            $type_node = 2;

            if ($pluginFileSystem->fileExists($tmpFolderWork.'0-base_css.txt')) {
                $base_css = $pluginFileSystem->read($tmpFolderWork.'0-base_css.txt');
            } else {
                echo $tmpFolderWork.'0-base_css not exits';
                echo '</div></div></body></html>';

                exit;
            }
            if ($pluginFileSystem->fileExists($tmpFolderWork.'0-base_html.txt')) {
                $base_html = $pluginFileSystem->read($tmpFolderWork.'0-base_html.txt');
                // 'img_cache/teachdoc-td-20210921/'
            }
            if ($pluginFileSystem->fileExists($tmpFolderWork.'0-GpsComps.txt')) {
                $GpsComps = $pluginFileSystem->read($tmpFolderWork.'0-GpsComps.txt');
            }
            if ($pluginFileSystem->fileExists($tmpFolderWork.'0-GpsStyle.txt')) {
                $GpsStyle = $pluginFileSystem->read($tmpFolderWork.'0-GpsStyle.txt');
            }
            if ($pluginFileSystem->fileExists($tmpFolderWork.'0-options.txt')) {
                $Goptions = $pluginFileSystem->read($tmpFolderWork.'0-options.txt');
            }
            if ($pluginFileSystem->fileExists($tmpFolderWork.'0-title.txt')) {
                $Gtitle = $pluginFileSystem->read($tmpFolderWork.'0-title.txt');
            }
            if ($pluginFileSystem->fileExists($tmpFolderWork.'0-behavior.txt')) {
                $Gbehavior = $pluginFileSystem->read($tmpFolderWork.'0-behavior.txt');
            }
            if ($pluginFileSystem->fileExists($tmpFolderWork.'0-colors.txt')) {
                $Gcolors = $pluginFileSystem->read($tmpFolderWork.'0-colors.txt');
            }

            $oldFolder = '';
            if ($pluginFileSystem->fileExists($tmpFolderWork.'0-localfolder.txt')) {
                $oldFolder = $pluginFileSystem->read($tmpFolderWork.'0-localfolder.txt');
            }
            if ('' == $oldFolder) {
                echo 'oldFolder is empty<br>';
                echo '</div></div></body></html>';

                exit;
            }
            if ('' == $base_css || '' == $base_html) {
                echo 'Base code is empty<br>';
                echo '</div></div></body></html>';

                exit;
            }

            echo 'Création en cours .... <br>';
            echo '</div></div></body></html>';

            $title = $_GET['namesrc'];
            $userId = $VDB->w_api_get_user_id();
            $objectIdlpid = insertNewProject($title, $userId);

            $objectIdTop = get_top_page_by_lpid($objectIdlpid);
            $localFolder = get_local_folder($objectIdTop);

            $base_html = cleanOldCode($base_html, $oldFolder, $localFolder);
            $base_css = cleanOldCode($base_css, $oldFolder, $localFolder);
            $GpsStyle = cleanOldCode($GpsStyle, $oldFolder, $localFolder);
            $GpsComps = cleanOldCode($GpsComps, $oldFolder, $localFolder);

            $params = [
                'base_css' => $base_css, 'base_html' => $base_html,
                'gpscomps' => $GpsComps, 'gpsstyle' => $GpsStyle,
                'options' => $Goptions, 'title' => $Gtitle,
                'behavior' => $Gbehavior, 'colors' => $Gcolors,
            ];
            $VDB->updateRows('plugin_oel_tools_teachdoc', $params, ['id' => (int) $objectIdTop]);

            echo '<script>';
            echo 'setTimeout(function(){';
            echo "window.location = 'import.php?cid=".$cid.'&id='.$idPage.'&action=create2&objectIdTop='.$objectIdTop.'&fold='.$tmpFolderW.'&objectIdlpid='.$objectIdlpid.'&cotk='.$cotk."';";
            echo '},1500);';
            echo '</script>';
        }
    }

if ('create2' == $action) {
    echo '<h2>Project creation sub pages</h2>';

    $tmpFolderW = $_GET['fold'];
    $objectIdTop = (int) $_GET['objectIdTop'];
    $objectIdlpid = $_GET['objectIdlpid'];

    // Only the user whose own upload extracted this folder may read from it as a page or image
    // source below: otherwise an attacker could use another teacher's in-progress import as the
    // source copied/inserted into their own (authorized) project, since the folder name itself
    // is guessable (idPage + a timestamp) and not otherwise scoped to any particular user.
    if (($_SESSION['cstudio_import_tmp_folders'][$tmpFolderW] ?? null) !== $iduser) {
        echo 'User rejected.';

        exit;
    }

    // Authorization gate: objectIdTop names the project this action writes pages into. Without
    // this check any teacher reaching create2 (e.g. by guessing/replaying the URL, skipping the
    // 'create' step that minted it for their OWN new project) could inject pages into ANY other
    // teacher's project.
    if (!oel_can_edit_page_project($objectIdTop)) {
        echo 'User rejected.';

        exit;
    }

    $tmpImgCache = api_get_folder_importmp().$tmpFolderW.'/img_cache/';
    $pluginFileSystem = Container::getPluginsFileSystem();

    // Derived server-side from the now-validated fold value instead of trusting the
    // client-supplied tmpFolderWork, which was otherwise redundant with fold anyway (fold plus
    // the fixed /exportdata/ suffix the 'create' action always uses).
    $tmpFolderWork = api_get_folder_importmp().$tmpFolderW.'/exportdata/';

    $userId = $VDB->w_api_get_user_id();

    $oldFolder = '';
    if ($pluginFileSystem->fileExists($tmpFolderWork.'0-localfolder.txt')) {
        $oldFolder = $pluginFileSystem->read($tmpFolderWork.'0-localfolder.txt');
    }

    $localFolder = get_local_folder($objectIdTop);

    for ($i = 1; $i <= 100; $i++) {
        if ($pluginFileSystem->fileExists($tmpFolderWork.$i.'-base_html.txt')) {
            echo 'Page '.$i.' is imported  - ';

            $base_css = $pluginFileSystem->read($tmpFolderWork.$i.'-base_css.txt');
            $base_html = $pluginFileSystem->read($tmpFolderWork.$i.'-base_html.txt');
            $GpsComps = $pluginFileSystem->read($tmpFolderWork.$i.'-GpsComps.txt');
            $GpsStyle = $pluginFileSystem->read($tmpFolderWork.$i.'-GpsStyle.txt');
            $Goptions = $pluginFileSystem->read($tmpFolderWork.$i.'-options.txt');
            $Gtitle = $pluginFileSystem->read($tmpFolderWork.$i.'-title.txt');
            $Gbehavior = $pluginFileSystem->read($tmpFolderWork.$i.'-behavior.txt');
            $Gcolors = $pluginFileSystem->read($tmpFolderWork.$i.'-colors.txt');
            $type_node = $pluginFileSystem->read($tmpFolderWork.$i.'-type_node.txt');

            $base_html = cleanOldCode($base_html, $oldFolder, $localFolder);
            $base_css = cleanOldCode($base_css, $oldFolder, $localFolder);
            $GpsStyle = cleanOldCode($GpsStyle, $oldFolder, $localFolder);
            $GpsComps = cleanOldCode($GpsComps, $oldFolder, $localFolder);

            $idUrl = $VDB->w_get_current_access_url_id();
            $MaxOrder = oel_tools_max_order($objectIdTop);

            if ('' != $base_html) {
                $pageIdI = oel_tools_insert_element('page'.$i, $objectIdTop, $userId, $MaxOrder, $idUrl, $type_node);
                // echo 'insert page ('.$pageIdI.');<br>';
                $params = [
                    'base_css' => $base_css, 'base_html' => $base_html,
                    'gpscomps' => $GpsComps, 'gpsstyle' => $GpsStyle,
                    'options' => $Goptions, 'title' => $Gtitle,
                    'behavior' => $Gbehavior, 'colors' => $Gcolors,
                ];
                $VDB->updateRows('plugin_oel_tools_teachdoc', $params, ['id' => (int) $pageIdI]);
            } else {
                echo 'no source html '.$tmpFolderWork.$i.'-base_html.txt;<br>';
            }
        }
    }

    $pluginFileSystem = Container::getPluginsFileSystem();
    $filePathNg = "CStudio/editor/img_cache/$localFolder";
    if (!$pluginFileSystem->directoryExists($filePathNg)) {
        $pluginFileSystem->createDirectory($filePathNg);
    }
    if (!$pluginFileSystem->directoryExists($filePathNg)) {
        echo "<span style='color:red;' >Error folder imgcache not exist !</span></br>";
    }

    echo '<br>';

    // Keep the course context: opening the project checks that it belongs to this course.
    $urlM = '../../oel_tools_teachdoc_link.php?idLudiLP='.(int) $objectIdlpid.'&cid='.(int) $cid.'&cotk='.$cotk;
    echo '<a href="'.$urlM.'" >See new project</a><br>';
    echo '<br>';

    echo '<div id="copy-progress">Copying images...</div>';
    echo '<div id="copy-result"></div>';

    echo '<script>';
    echo '$(document).ready(function() {';
    // fold and objectIdTop are the values this request already validated server-side (the
    // import belongs to this user, the project belongs to this user): import-copy.php
    // re-derives both the source and destination paths from them itself, rather than being
    // sent a path to copy to/from directly.
    echo '  var fold = "'.addslashes($tmpFolderW).'";';
    echo '  var oldFolder = "'.addslashes($oldFolder).'";';
    echo '  var cotk = "'.addslashes($cotk).'";';
    echo '  var objectIdTop = "'.addslashes((string) $objectIdTop).'";';
    echo '  ';
    echo '  function copyImages() {';
    echo '    $.ajax({';
    echo '      url: "import-copy.php",';
    echo '      type: "GET",';
    echo '      data: {';
    echo '        action: "copyimages",';
    echo '        fold: fold,';
    echo '        oldFolder: oldFolder,';
    echo '        cotk: cotk,';
    echo '        id: objectIdTop';
    echo '      },';
    echo '      beforeSend: function() {';
    echo '        $("#copy-progress").html("Step 1/3: Copying images...");';
    echo '      },';
    echo '      success: function(response) {';
    echo '        $("#copy-progress").html("Step 1/3: Images copied successfully!");';
    echo '        copyDocuments();';
    echo '      },';
    echo '      error: function(xhr, status, error) {';
    echo '        $("#copy-progress").html("Error copying images: " + error);';
    echo '      }';
    echo '    });';
    echo '  }';
    echo '  ';
    echo '  function copyDocuments() {';
    echo '    $.ajax({';
    echo '      url: "import-copy.php",';
    echo '      type: "GET",';
    echo '      data: {';
    echo '        action: "copydocuments",';
    echo '        fold: fold,';
    echo '        oldFolder: oldFolder,';
    echo '        cotk: cotk,';
    echo '        id: objectIdTop';
    echo '      },';
    echo '      beforeSend: function() {';
    echo '        $("#copy-progress").html("Step 2/3: Copying PDF and MP3 files...");';
    echo '      },';
    echo '      success: function(response) {';
    echo '        $("#copy-progress").html("Step 2/3: PDF and MP3 files copied successfully!");';
    echo '        copyVideos();';
    echo '      },';
    echo '      error: function(xhr, status, error) {';
    echo '        $("#copy-progress").html("Error copying documents: " + error);';
    echo '      }';
    echo '    });';
    echo '  }';
    echo '  ';
    echo '  function copyVideos() {';
    echo '    $.ajax({';
    echo '      url: "import-copy.php",';
    echo '      type: "GET",';
    echo '      data: {';
    echo '        action: "copyvideos",';
    echo '        fold: fold,';
    echo '        oldFolder: oldFolder,';
    echo '        cotk: cotk,';
    echo '        id: objectIdTop';
    echo '      },';
    echo '      beforeSend: function() {';
    echo '        $("#copy-progress").html("Step 3/3: Copying MP4 videos...");';
    echo '      },';
    echo '      success: function(response) {';
    echo '        $("#copy-progress").html("All files copied successfully! ✓");';
    echo '      },';
    echo '      error: function(xhr, status, error) {';
    echo '        $("#copy-progress").html("Error copying videos: " + error);';
    echo '      }';
    echo '    });';
    echo '  }';
    echo '  ';
    echo '  copyImages();';
    echo '});';
    echo '</script>';

    echo '<br>';
}

?>

 </div>
    

</div>

</body>
</html>

<?php

  function cleanOldCode($src, $oldFold, $newFold)
  {
      // The source project may still carry this plugin's absolute img-cache.php
      // proxy URL -- an export made before the export-time fix in prepare-sco.php,
      // or from a server that hasn't been upgraded yet. Resolve it to the same
      // relative "img_cache/<oldFold>/..." form the replacements below already
      // expect, before applying them.
      $src = rewriteImgCacheProxyUrlsToRelative($src);

      $src = str_replace('img_cache/'.$oldFold, 'img_cache/'.$newFold, $src);

      return str_replace('/'.$oldFold.'/', '/'.$newFold.'/', $src);
  }

  /**
   * Validate a ZIP entry name before it is written to disk.
   * Rejects path traversal, absolute paths, NUL bytes, Windows separators and
   * any extension the web server could execute (.php*, .phtml, .phar, .htaccess, etc).
   */
  function cstudio_is_safe_zip_entry(string $entryName): bool
  {
      if ('' === $entryName) {
          return false;
      }
      if (false !== strpos($entryName, "\0")) {
          return false;
      }
      if (false !== strpos($entryName, '\\')) {
          return false;
      }
      if (str_starts_with($entryName, '/')) {
          return false;
      }
      // Match a literal ".." segment anywhere in the path (start, middle or end).
      if (preg_match('#(^|/)\.\.(/|$)#', $entryName)) {
          return false;
      }
      $basename = basename($entryName);
      if ('.htaccess' === strtolower($basename) || '.htpasswd' === strtolower($basename)) {
          return false;
      }
      $forbiddenExt = [
          'php', 'phtml', 'phar', 'phps', 'pht',
          'php3', 'php4', 'php5', 'php7', 'php8',
          'inc', 'pl', 'py', 'sh', 'cgi',
          'jsp', 'jspx', 'asp', 'aspx', 'cer', 'asa',
      ];
      $ext = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
      if (in_array($ext, $forbiddenExt, true)) {
          return false;
      }

      return true;
  }

ob_end_flush();

?>
