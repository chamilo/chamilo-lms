<?php

declare(strict_types=1);
/* idempotent control */
/* For licensing terms, see /license.txt */

require_once __DIR__.'/0_dal/dal.global_lib.php';

require_once __DIR__.'/teachdoc_hub.php';

if (!api_is_platform_admin()) {
    exit('You must have admin permissions to install plugins');
}

$h = '<h2>Chamilo Studio Health Checkup</h2><br><ul>';

$hub = teachdoc_hub::create();
$hub->ensureTokenTable();

$oel_tools = tableExistOnBase('plugin_oel_tools_token');
if ($oel_tools) {
    $h .= "<li>plugin_oel_tools_token Is <span style='font-weight:bold;color:green;' >OK</span></li>";
} else {
    $h .= "<li>plugin_oel_tools_token Is <span style='font-weight:bold;color:red;' >KO</span></li>";
}

$oel_tools = tableExistOnBase('plugin_oel_tools_teachdoc');

if ($oel_tools) {
    $h .= "<li>oel_tools Is <span style='font-weight:bold;color:green;' >OK</span></li>";

    $addedColumns = $hub->ensureTeachdocColumns();
    $columnLabels = ['options' => 'Options', 'quizztheme' => 'Quizztheme', 'leveldoc' => 'leveldoc'];
    foreach ($columnLabels as $column => $label) {
        $state = in_array($column, $addedColumns, true) ? 'is install' : 'is OK';
        $h .= "<li>oel_tools Is <span style='font-weight:bold;color:green;' >$label $state</span></li>";
    }
} else {
    $h .= "<li>oel_tools Is <span style='font-weight:bold;color:red;' >KOK</span></li>";
}

$logs = $hub->ensureLogsTable();

if ($logs['created']) {
    $h .= "<li>oel_tools Is <span style='font-weight:bold;color:green;' >plugin_oel_tools_logs is install</span></li>";
} else {
    $h .= "<li>oel_tools Is <span style='font-weight:bold;color:green;' >plugin_oel_tools_logs is OK</span></li>";
    if ($logs['resultAdded']) {
        $h .= "<li>oel_tools Is <span style='font-weight:bold;color:green;' >result in plugin_oel_tools_logs is install</span></li>";
    }
}

$h .= '</ul>';

echo $h;

function tableExistOnBase($tableName)
{
    $tableName = preg_replace('/[^a-zA-Z0-9_]/', '', $tableName);
    $returnExits = false;
    $sqlCtr = "SELECT table_name ,
                       table_schema AS schema_name
                FROM   information_schema.tables
                WHERE  table_schema NOT LIKE 'pg\\_%'
                AND    table_schema != 'information_schema'
                AND    table_name != 'geometry_columns'
                AND    table_name != 'spatial_ref_sys'
                AND    table_type != 'VIEW'
                AND TABLE_NAME LIKE '%$tableName%' ";

    $resultSetCtr = Database::query($sqlCtr);
    while ($rowCtr = Database::fetch_array($resultSetCtr)) {
        $returnExits = true;
    }

    return $returnExits;
}
