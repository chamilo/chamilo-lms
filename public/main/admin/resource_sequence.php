<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Framework\Container;

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

if (!api_protect_global_admin_script()) {
    exit;
}
$request = Container::getRequest();
if (!$request->isMethod('GET') && !$request->isMethod('HEAD')) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}
$type = $request->query->getInt('type', SequenceResource::SESSION_TYPE);
$target = match ($type) {
    SequenceResource::COURSE_TYPE => '/admin/course-resource-sequence',
    SequenceResource::SESSION_TYPE => '/admin/session-resource-sequence',
    default => null,
};
if (null === $target) {
    http_response_code(400);
    exit;
}

header('Location: '.$target);
exit;
