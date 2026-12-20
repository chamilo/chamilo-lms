<!doctype html>
  <html lang="en" >
  <head>
  
  <meta charset="utf-8" />
  <title>Clean Cache</title>

  <?php

  use Chamilo\CoreBundle\Framework\Container;

  error_reporting(\E_ERROR | \E_PARSE);

  ini_set('max_execution_time', 700);

  require_once __DIR__.'/../../0_dal/dal.global_lib.php';

  require_once __DIR__.'/../../0_dal/dal.vdatabase.php';
  $VDB = new VirtualDatabase();

  require_once __DIR__.'/../../inc/tranformSource.php';

  require_once __DIR__.'/../../ajax/inc/functions.php';

  require_once __DIR__.'/../../0_dal/dal.save.php';

  require_once __DIR__.'/../../0_dal/dal.insert.php';

  require_once __DIR__.'/../../0_dal/dal.getpaths.php';

  $version = '1.11.16-21';
  $idPage = 0;
  $action = '';

  // Deletes every project whose learning path is gone, for the whole platform: platform administrators only.
  if ($VDB->w_api_is_anonymous() || !$VDB->w_is_platform_admin()) {
      echo "<div style='color:red;' >Status not allowed</div>";
      echo "<script>setTimeout(function(){ location.href = '../../index.php'; }, 3000);</script>";

      exit;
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
  </div>
  
  <div class="center-import" >
    
  <?php

  $table = 'plugin_oel_tools_teachdoc';

  $justone = true;

  $pluginFileSystem = Container::getPluginsFileSystem();

  foreach ($VDB->fetchAll("SELECT id , lp_id , local_folder FROM $table WHERE id_parent = 0") as $PartTop) {
      $idTopPage = (int) $PartTop['id'];
      $lpId = $PartTop['lp_id'];
      $localFolder = $PartTop['local_folder'];

      if ('' != $lpId && 0 != $lpId) {
          if ($justone) {
              $numsave = (int) $VDB->fetchValue('SELECT COUNT(iid) AS numsave FROM c_lp WHERE iid = :lp', 'numsave', ['lp' => (int) $lpId]);

              if (0 == $numsave) {
                  $justone = false;

                  echo 'lp_id : '.$lpId.' ('.$numsave.') '.$localFolder.' <br>';

                  $folderDel = "CStudio/editor/img_cache/$localFolder";
                  if ($pluginFileSystem->directoryExists($folderDel)) {
                      $pluginFileSystem->deleteDirectory($folderDel);
                  }

                  echo 'deleteDir : '.$folderDel.' <br>';

                  if (!$pluginFileSystem->directoryExists($folderDel)) {
                      $VDB->deleteRows($table, ['id_parent' => $idTopPage]);
                      $VDB->deleteRows($table, ['id' => $idTopPage]);
                  }
              }
          }
      }
  }

  ?>

  </div>
    

</div>

</body>
</html>
