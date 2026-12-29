<?php
/* For license terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\LtiBundle\Entity\ExternalTool;

require_once __DIR__.'/../../main/inc/global.inc.php';
require_once __DIR__.'/OAuth1.php';

api_protect_course_script(false);
api_block_anonymous_users(false);

$plugin = ImsLtiPlugin::create();

if (!$plugin->isEnabled()) {
    api_not_allowed(true);
}

if (empty($_POST['content_items']) || empty($_POST['data'])) {
    api_not_allowed(false);
}

$toolId = str_replace('tool:', '', $_POST['data']);
$em = Database::getManager();
/** @var Course $course */
$course = $em->find('Chamilo\CoreBundle\Entity\Course', api_get_course_int_id());
/** @var ExternalTool|null $ltiTool */
$ltiTool = $em->find(ExternalTool::class, $toolId);

if (!$ltiTool) {
    api_not_allowed();
}

if (!api_is_allowed_to_edit() || !$course || !ImsLtiPlugin::existsToolInCourse($ltiTool->getId(), $course)) {
    api_not_allowed();
}

if (
    empty($_POST['oauth_consumer_key']) ||
    empty($_POST['oauth_signature']) ||
    (string) $_POST['oauth_consumer_key'] !== (string) $ltiTool->getConsumerKey()
) {
    api_not_allowed();
}

$signatureIsValid = ImsLtiOAuth1::validateRequest(
    'POST',
    api_get_path(WEB_PLUGIN_PATH).'ImsLti/item_return.php',
    $_POST,
    (string) $ltiTool->getSharedSecret()
);

if (!$signatureIsValid) {
    api_not_allowed();
}

$contentItems = json_decode($_POST['content_items'], true);
$contentItems = $contentItems['@graph'];

foreach ($contentItems as $contentItem) {
    if ('LtiLinkItem' === $contentItem['@type']) {
        if ('application/vnd.ims.lti.v1.ltilink' === $contentItem['mediaType']) {
            $plugin->saveItemAsLtiLink($contentItem, $ltiTool, $course);

            Display::addFlash(
                Display::return_message($plugin->get_lang('ToolAdded'), 'success')
            );
        }
    }
}

$currentUrl = api_get_path(WEB_PLUGIN_PATH).'ImsLti/start.php?id='.$ltiTool->getId();
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, user-scalable=no, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <title>Document</title>
</head>
<body>
    <script>
        window.parent.location.href = '<?php echo $currentUrl; ?>';
    </script>
</body>
</html>
