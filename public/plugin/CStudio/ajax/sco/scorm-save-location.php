<?php

declare(strict_types=1);

/**
 * This file contains the functions used by the Chamidoc and Chamilo lms.
 *
 * @version 18/05/2024
 */
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);

use ChamiloSession as Session;

require_once __DIR__.'/../../0_dal/dal.global_lib.php';

require_once __DIR__.'/../../0_dal/dal.vdatabase.php';

require_once __DIR__.'/../../0_dal/dal.save.php';

require_once __DIR__.'/../../0_dal/dal.scorm.php';

$VDB = new VirtualDatabase();

if (isset($_GET['id']) || isset($_GET['idteach'])) {
    if (!$VDB->w_api_is_anonymous()) {
        $l_id = 0;
        $loc = 0;
        $pourcIntVal = 0;
        if (isset($_GET['pour'])) {
            $pourcIntVal = (int) $_GET['pour'];
        }
        if (isset($_GET['idteach'])) {
            $tid = (int) $_GET['idteach'];
            $l_id = get_oel_tools_project_lp_id($tid);
        } else {
            $l_id = (int) $_GET['id'];
            if (isset($_GET['loc'])) {
                $loc = (int) $_GET['loc'];
            }
        }

        $itemViewId = cstudio_lp_view_id($l_id, (int) api_get_course_int_id(), (int) api_get_user_id(), (int) api_get_session_id());

        if ($itemViewId > 0) {
            if ($loc > 0 || $pourcIntVal > 0) {
                echo ' ok 1';

                cstudio_lp_view_save_location($itemViewId, $loc, $pourcIntVal);

                echo 'ok';
            } else {
                if (isset($_GET['idteach'])) {
                    cstudio_lp_view_reset($itemViewId);

                    Session::erase('lpobject');
                }
            }
        }
    }
}
