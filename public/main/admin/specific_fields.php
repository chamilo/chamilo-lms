<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';
api_protect_admin_script();
$router = Container::getRouter();

if ('POST' === ($_SERVER['REQUEST_METHOD'] ?? '') && 'delete' === ($_POST['action'] ?? '')) {
    if (!Security::check_token('post', null, 'specific_fields')) {
        api_not_allowed(true);
        exit;
    }
    $fieldId = filter_var($_POST['field_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (false === $fieldId || $fieldId < 1) {
        api_not_allowed(true);
        exit;
    }
    delete_specific_field($fieldId);
    Display::addFlash(Display::return_message(get_lang('Field removed'), 'confirm'));
    header('Location: '.$router->generate('admin_vue_entrypoint', ['vueRouting' => 'specific-search-fields']), true, 303);
    exit;
}

$query = ['vueRouting' => 'specific-search-fields'];
if (in_array($_GET['sort'] ?? null, ['code', 'title'], true)) {
    $query['sort'] = $_GET['sort'];
}
if (in_array($_GET['direction'] ?? null, ['asc', 'desc'], true)) {
    $query['direction'] = $_GET['direction'];
}
header('Location: '.$router->generate('admin_vue_entrypoint', $query), true, 303);
exit;
