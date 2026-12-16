<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\PluginBundle\CampusConnect\EcsConnection;

$cidReset = true;

require_once __DIR__.'/../../main/inc/global.inc.php';

require_once __DIR__.'/src/CampusConnectPlugin.php';

require_once __DIR__.'/src/EcsClient.php';

require_once __DIR__.'/src/EcsConnection.php';

api_protect_admin_script();
$plugin = CampusConnectPlugin::create();
if (!$plugin->isEnabled()) {
    api_not_allowed(true);
}

$accessUrlHelper = Container::getAccessUrlUtil();
$accessUrl = $accessUrlHelper->getCurrent();
$request = Container::getRequest();
if (null === $accessUrl || ($accessUrlHelper->isMultiple()
    && (null === $request || $accessUrl->getUrl() !== $request->getSchemeAndHttpHost().'/'))) {
    api_not_allowed(true);
}
$accessUrlId = (int) $accessUrl->getId();
if ($accessUrlId <= 0 || !api_is_platform_admin_by_id(api_get_user_id(), $accessUrlId)) {
    api_not_allowed(true);
}

$form = new FormValidator('campusconnect_discovery', 'post', api_get_path(WEB_PLUGIN_PATH).'CampusConnect/admin.php');
$form->addButton('check_connection', $plugin->get_lang('CheckConnection'), 'check', 'primary');
$form->protect();
$check = 'POST' === ($_SERVER['REQUEST_METHOD'] ?? '') && $form->validate();

$escape = static fn (string $value): string => htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
$label = static fn (string $key): string => htmlspecialchars($plugin->get_lang($key), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');

Display::display_header($plugin->get_title());
echo '<h2>'.$label('Discovery').'</h2><p>'.$label('DiscoveryOnly').'</p>';
echo '<p><a href="'.$escape(api_get_path(WEB_PLUGIN_PATH).'CampusConnect/courses.php').'">'.$label('ExchangeHeading').'</a></p>';
echo '<p><a href="'.$escape(api_get_path(WEB_PLUGIN_PATH).'CampusConnect/academic.php').'">'.$label('AcademicHeading').'</a></p>';

try {
    $client = EcsConnection::forPortal($accessUrlId);
} catch (InvalidArgumentException) {
    $client = null;
    echo Display::return_message($label('ConfigurationMissing'), 'warning');
}

if (null !== $client) {
    echo $form->returnForm();
    if ($check) {
        if (\PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        try {
            $rows = $client->memberships();
            echo Display::return_message($label('MembershipsFound'), 'success');
            if ([] === $rows) {
                echo '<p>'.$label('NoMemberships').'</p>';
            } else {
                echo '<div class="table-responsive"><table class="table table-striped"><thead><tr>';
                foreach (['Community', 'Participant'] as $key) {
                    echo '<th scope="col">'.$label($key).'</th>';
                }
                echo '<th scope="col">MID</th><th scope="col">PID</th><th scope="col">'.$label('CurrentParticipant').'</th></tr></thead><tbody>';
                foreach (array_slice($rows, 0, 100) as $row) {
                    echo '<tr><td>'.$escape($row['community']).' ('.$row['cid'].')</td><td>'.$escape($row['participant']).'</td><td>'.$row['mid'].'</td><td>'.$row['pid'].'</td><td>'.($row['self'] ? $escape(get_lang('Yes')) : $escape(get_lang('No'))).'</td></tr>';
                }
                echo '</tbody></table></div>';
                if (count($rows) > 100) {
                    echo '<p>'.$label('PreviewLimit').'</p>';
                }
            }

            try {
                echo '<p>'.$label('LinksFound').': '.count($client->receivedCourseLinks()).'</p>';
            } catch (RuntimeException) {
                echo Display::return_message($label('LinksFailed'), 'warning');
            }
        } catch (RuntimeException) {
            echo Display::return_message($label('MembershipsFailed'), 'error');
        }
    }
}
Display::display_footer();
