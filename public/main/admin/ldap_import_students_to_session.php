<?php
/* For licensing terms, see /license.txt */

$cidReset = true;
require_once '../inc/global.inc.php';
api_protect_admin_script();

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$ou = \Chamilo\CoreBundle\Framework\Container::getRequest()->query->get('annee');
header('Location: /admin/session-ldap-import'.(is_string($ou) && '' !== $ou ? '?'.http_build_query(['ou' => $ou]) : ''));
exit;
