<?php

/* For license terms, see /license.txt */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\ToolIcon;
use Chamilo\CoreBundle\Framework\Container;

require_once __DIR__.'/config.php';

// Course legal
$enabled = Container::getPluginHelper()->isPluginEnabled('CourseLegal');

if ('true' != $enabled) {
    api_not_allowed(true);
}

if (!api_is_allowed_to_edit()) {
    api_not_allowed(true);
}

$legal = CourseLegalPlugin::create();
$courseId = api_get_course_int_id();
$sessionId = api_get_session_id();
$url = api_get_self().'?'.api_get_cidreq();

$action = isset($_GET['action']) ? $_GET['action'] : null;
switch ($action) {
    case 'resend':
        // State-changing links carry a one-use token: a plain GET must not mail or delete on its own.
        if (!Security::check_token('get')) {
            api_not_allowed(true);
        }
        Security::clear_token();
        if (isset($_GET['user_id'])) {
            $legal->updateMailAgreementLink((int) $_GET['user_id'], $courseId, $sessionId);
            header('Location: '.$url);
            exit;
        }

        break;
    case 'delete':
        if (!Security::check_token('get')) {
            api_not_allowed(true);
        }
        Security::clear_token();
        if (isset($_GET['user_id'])) {
            $legal->deleteUserAgreement((int) $_GET['user_id'], $courseId, $sessionId);
            header('Location: '.$url);
            exit;
        }

        break;
}
$token = Security::get_token();

$order = ' ORDER BY firstname, lastname';
$userList = $legal->getUserAgreementList($courseId, $sessionId, $order);
$table = new HTML_Table(['class' => 'data_table']);
$table->setHeaderContents(0, 0, get_lang('User'));
$table->setHeaderContents(0, 1, $legal->get_lang('WebAgreement'));
$table->setHeaderContents(0, 2, $legal->get_lang('MailAgreement'));
$table->setHeaderContents(0, 3, $legal->get_lang('Detail'));
$row = 1;

$pluginPath = api_get_path(WEB_PLUGIN_PATH).'CourseLegal/';
if (!empty($userList)) {
    foreach ($userList as $user) {
        $userName = api_get_person_name($user['firstname'], $user['lastname']);

        $webDate = !empty($user['web_agreement_date']) ? api_get_local_time($user['web_agreement_date']) : '-';
        $mailDate = !empty($user['mail_agreement_date']) ? api_get_local_time($user['mail_agreement_date']) : '-';
        $resendUrl = $pluginPath.'user_list.php?action=resend&user_id='.(int) $user['user_id'].'&sec_token='.$token.'&'.api_get_cidreq();
        $deleteUrl = $pluginPath.'user_list.php?action=delete&user_id='.(int) $user['user_id'].'&sec_token='.$token.'&'.api_get_cidreq();

        $resendLink = Display::url(
            Display::getMdiIcon(
                ToolIcon::MESSAGE,
                'ch-tool-icon',
                null,
                ICON_SIZE_SMALL,
                $legal->get_lang('ReSendMailAgreementLink')
            ),
            $resendUrl
        );

        $deleteLink = Display::url(
            Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, ICON_SIZE_SMALL, $legal->get_lang('Delete')),
            $pluginPath.'user_list.php?action=delete&user_id='.$user['user_id'].'&'.api_get_cidreq()
        );

        $table->setCellContents($row, 0, htmlspecialchars($userName, ENT_QUOTES));
        $table->setCellContents($row, 1, $webDate);
        $table->setCellContents($row, 2, $mailDate);
        $table->setCellContents($row, 3, $link.' '.$deleteLink);
        $row++;
    }
}
$url = $pluginPath.'start.php?'.api_get_cidreq();

$interbreadcrumb[] = ['url' => $url, 'name' => $legal->get_lang('CourseLegal')];
Display::display_header($legal->get_lang('User list'));

$table->display();

Display::display_footer();
