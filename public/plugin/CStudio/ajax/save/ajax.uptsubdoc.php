<?php

declare(strict_types=1);

/**
 * This file contains the functions used by the Chamidoc plugin.
 *
 * @version 18/05/2024
 */
if (isset($_POST['id']) || isset($_GET['id'])) {
    require_once '../../0_dal/dal.global_lib.php';

    require_once '../../0_dal/dal.vdatabase.php';

    require_once '../../0_dal/dal.save.php';
    $VDB = new VirtualDatabase();

    require_once '../inc/functions.php';

    cstudio_require_post();

    $idPage = get_int_from('id');
    $titleP = get_string_from('title');
    $behavior = get_int_from('behavior');
    $leveldoc = get_int_from('leveldoc');
    $actionP = get_int_from('a');
    $idPageHtmlTop = get_int_from('pt');

    if (false == oel_ctr_rights($idPageHtmlTop)) {
        echo 'KO oel_ctr_rights ';

        exit;
    }

    $user = $VDB->w_api_get_user_info();
    $userId = $user['id'];


    // Only a page of the project checked above: the project itself, or one of its pages.
    if (666 == $actionP) {
        hide_oel_tools_page($idPage, $idPageHtmlTop);

        echo 'OK';
    } else {
        if ('' != $titleP) {
            update_oel_tools_page_infos($idPage, $idPageHtmlTop, $titleP, $behavior, $leveldoc);

            echo 'OK';
        } else {
            echo 'KO';
        }
    }
}
