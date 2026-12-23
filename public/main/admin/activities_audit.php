<?php

/* For licensing terms, see /license.txt */

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';
require_once __DIR__.'/../inc/lib/reports.lib.php';

api_protect_admin_script();
ReportRegistry::assertCurrentUserCanAccessReport('security_activities_audit');

$query = [];
if (isset($_GET['keyword']) && is_string($_GET['keyword'])) {
    $query['keyword'] = $_GET['keyword'];
}
if (isset($_GET['event']) && is_string($_GET['event'])) {
    $query['event'] = $_GET['event'];
}
$columns = [0 => 'eventType', 1 => 'dataType', 2 => 'value', 3 => 'courseId', 4 => 'sessionId', 5 => 'username', 7 => 'date'];
if (isset($_GET['activities_column']) && is_scalar($_GET['activities_column']) && isset($columns[(int) $_GET['activities_column']])) {
    $query['sort'] = $columns[(int) $_GET['activities_column']];
}
if (isset($_GET['activities_direction']) && is_string($_GET['activities_direction'])) {
    $query['direction'] = 'ASC' === strtoupper($_GET['activities_direction']) ? 'asc' : 'desc';
}
header('Location: '.api_get_path(WEB_PATH).'admin/activities-audit'.([] === $query ? '' : '?'.http_build_query($query)), true, 302);
exit;
