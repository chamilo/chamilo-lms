<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

// Deprecated file left here to redirect old links to the translations of an option in Vue. Should be removed before the next major version.

use Chamilo\CoreBundle\Framework\Container;

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();

$request = Container::getRequest();
$option = Container::getExtraFieldOptionsRepository()->find($request->query->getInt('id'));
if (null === $option) {
    api_not_allowed(true);
}
if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');

    exit;
}

$field = $option->getField();
header('Location: /admin/'.ExtraField::getExtraFieldTypeFromInt($field->getItemType()).'-extra-field-options/'.$field->getId().'?translate=1&option_id='.$option->getId());

exit;
