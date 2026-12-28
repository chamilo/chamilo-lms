<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\SocialContactLimitHelper;

$_dont_save_user_course_access = true;

/**
 * Responses to AJAX calls.
 */
require_once __DIR__.'/../global.inc.php';

$action = $_GET['a'];

switch ($action) {
    case 'get_notifications_friends':
        $userId = api_get_user_id();
        // Close the session as we don't need it any further
        session_write_close();
        $listInvitations = [];
        $temp = [];
        if ('true' === api_get_setting('allow_social_tool')) {
            $list = SocialManager::get_list_invitation_of_friends_by_user_id($userId, 3);

            foreach ($list as $row) {
                if (empty($row['user_sender_id'])) {
                    continue;
                }
                $user = api_get_user_info($row['user_sender_id']);
                $temp['title'] = $row['title'];
                $temp['content'] = $row['content'];
                $temp['date'] = $row['send_date'];
                $temp['user_id'] = $user['id'];
                $temp['fullname'] = $user['complete_name'];
                $temp['email'] = $user['email'];
                $temp['avatar'] = $user['avatar_small'];
                $listInvitations[] = $temp;
            }
        }
        header('Content-type:application/json');
        echo json_encode($listInvitations);
        break;
    case 'send_message':
        api_block_anonymous_users(false);

        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
            http_response_code(405);
            exit;
        }

        $subject = isset($_REQUEST['subject']) ? trim($_REQUEST['subject']) : null;
        $messageContent = isset($_REQUEST['content']) ? trim($_REQUEST['content']) : null;

        if (empty($subject) || empty($messageContent)) {
            echo Display::return_message(get_lang('There was an error while trying to send the message.'), 'error');
            exit;
        }

        $receiverId = isset($_REQUEST['user_id']) ? (int) $_REQUEST['user_id'] : 0;

        if (empty($receiverId) || !Container::getUserRepository()->canSendMessageTo(api_get_user_id(), $receiverId)) {
            echo Display::return_message(get_lang('There was an error while trying to send the message.'), 'error');
            exit;
        }

        if (!Container::$container->get(SocialContactLimitHelper::class)->consume(api_get_user_entity())) {
            http_response_code(429);
            echo Display::return_message(get_lang('Too many invitations or messages sent. Please try again later.'), 'error');
            exit;
        }

        $courseId = isset($_REQUEST['course_id']) ? (int) $_REQUEST['course_id'] : 0;
        $sessionId = isset($_REQUEST['session_id']) ? (int) $_REQUEST['session_id'] : 0;

        // Add course info
        if (!empty($courseId)) {
            $courseInfo = api_get_course_info_by_id($courseId);
            if (!empty($courseInfo)) {
                if (empty($sessionId)) {
                    $courseNotification = sprintf(get_lang('This e-mail was sent via course %s'), $courseInfo['title']);
                } else {
                    $sessionInfo = api_get_session_info($sessionId);
                    if (!empty($sessionInfo)) {
                        $courseNotification = sprintf(
                            get_lang('This e-mail was sent via course %s in session %s'),
                            $courseInfo['title'],
                            $sessionInfo['name']
                        );
                    }
                }
                $messageContent .= '<br /><br />'.$courseNotification;
            }
        }

        $result = MessageManager::send_message($receiverId, $subject, $messageContent);
        if ($result) {
            echo Display::return_message(get_lang('Your message has been sent.'), 'confirmation');
        } else {
            echo Display::return_message(
                get_lang('There was an error while trying to send the message.'),
                'confirmation'
            );
        }
        break;
    case 'send_invitation':
        api_block_anonymous_users(false);

        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
            http_response_code(405);
            exit;
        }

        // SocialManager::sendInvitationToUser() was called here but does not
        // exist anywhere in the codebase (a real, pre-existing bug — every
        // call to this action 500s). The actual, currently-working
        // implementation lives in MessageRepository::sendInvitationToFriend(),
        // used by the modern /social-network/user-action controller
        // (SocialController::user(), case 'send_invitation') — delegating to
        // the same method here instead of leaving this legacy action broken.
        $subject = isset($_REQUEST['subject']) ? trim($_REQUEST['subject']) : '';
        $invitationContent = isset($_REQUEST['content']) ? trim($_REQUEST['content']) : '';
        $senderUser = api_get_user_entity(api_get_user_id());
        $receiverUser = api_get_user_entity((int) $_REQUEST['user_id']);

        if ($senderUser && !Container::$container->get(SocialContactLimitHelper::class)->consume($senderUser)) {
            http_response_code(429);
            echo 0;
            exit;
        }

        $result = $senderUser && $receiverUser
            ? Container::getMessageRepository()->sendInvitationToFriend($senderUser, $receiverUser, $subject, $invitationContent)
            : false;
        echo $result ? 1 : 0;
        break;
    case 'find_users':
        if (api_is_anonymous()) {
            echo '';
            break;
        }
        $userId = api_get_user_id();
        // Close the session as we don't need it any further
        session_write_close();

        $users = Container::getUserRepository()->findUsersToSendMessage(
            $userId,
            $_REQUEST['q'],
            $_REQUEST['page_limit']
        );

        $showEmail = 'true' === api_get_setting('show_email_addresses');
        $return = ['items' => []];

        foreach ($users as $user) {
            $userName = UserManager::formatUserFullName($user, true);

            if ($showEmail) {
                $userName .= " ({$user->getEmail()})";
            }

            $return['items'][] = [
                'text' => $userName,
                'id' => $user->getId(),
            ];
        }
        header('Content-type:application/json');
        echo json_encode($return);
        break;
    default:
        echo '';
}
exit;
