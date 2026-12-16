<?php

declare(strict_types=1);
/**
 * This file contains the functions used by the Chamidoc.
 *
 * @version 18/05/2024
 */

require_once __DIR__.'/../0_dal/dal.global_lib.php';

require_once __DIR__.'/../0_dal/dal.vdatabase.php';

$VDB = new VirtualDatabase();

if (!$VDB->w_api_is_anonymous()) {
    require_once __DIR__.'/../0_dal/dal.save.php';

    require_once 'inc/functions.php';

    $vers = 6;
    $table = 'plugin_oel_tools_teachdoc';

    $lpIdLst = ',';
    $resultPartSub = $VDB->fetchAll('SELECT lp_id FROM plugin_oel_tools_teachdoc WHERE id_parent = 0');

    foreach ($resultPartSub as $PartTop) {
        $lpId = $PartTop['lp_id'];
        if (0 != $lpId) {
            $lpIdLst = $lpIdLst.$lpId.',';
        }
    }

    $user = $VDB->w_api_get_user_info();

    if ($VDB->w_api_is_allowed_to_edit()) {
        $lpIdLst = ',canedit'.$lpIdLst;
    }

    $_SESSION['teachdocLstIds'] = $lpIdLst;

    echo $lpIdLst;
} else {
    echo 'KO';
}
