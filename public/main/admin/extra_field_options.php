<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the options of an extra field in Vue. Should be removed before the next major version.

use Chamilo\CoreBundle\Framework\Container;

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();

$request = Container::getRequest();
$type = $request->query->getString('type');
if (!in_array($type, ExtraField::getValidExtraFieldTypes(), true)) {
    api_not_allowed(true);
}

$action = $request->query->getString('action');
if (!in_array($request->getMethod(), ['GET', 'HEAD'], true) || !in_array($action, ['', 'add', 'edit'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');

    exit;
}

header('Location: /admin/'.$type.'-extra-field-options/'.$request->query->getInt('field_id').match ($action) {
    'add' => '?add=1',
    'edit' => '?option_id='.$request->query->getInt('id'),
    default => '',
});

exit;
