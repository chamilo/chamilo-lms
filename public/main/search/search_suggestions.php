<?php
/* For licensing terms, see /license.txt */

/**
 * Suggest words to search.
 */
require_once __DIR__.'/../inc/global.inc.php';

function get_suggestions_from_search_engine($q)
{
    global $charset;

    $json = [];
    foreach (get_specific_field_suggestions($q, api_get_course_int_id()) as $suggestion) {
        $s = api_convert_encoding($suggestion, 'UTF-8', $charset);
        $json[] = [
            'id' => $s,
            'value' => $s,
            'label' => $s,
        ];
    }

    echo json_encode($json);
}

if (isset($_GET['term'])) {
    $q = strtolower($_GET['term']);
    if (!$q) {
        return;
    }

    get_suggestions_from_search_engine($q);
}
