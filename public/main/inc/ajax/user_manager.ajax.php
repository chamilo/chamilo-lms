<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;

/**
 * Responses to AJAX calls.
 */
require_once __DIR__.'/../global.inc.php';

$action = $_GET['a'];

switch ($action) {
    case 'get_user_like':
        api_block_anonymous_users(false);

        if (api_is_platform_admin() || api_is_hrm()) {
            // Close the session as we don't need it any further
            session_write_close();
            $query = $_REQUEST['q'];
            $conditions = [
                'username' => $query,
                'firstname' => $query,
                'lastname' => $query,
            ];
            // An HRM (not a platform admin) must only search within the users they actually
            // follow, not every platform user.
            $onlyThisUserList = [];
            if (!api_is_platform_admin()) {
                $onlyThisUserList = UserManager::get_users_followed_by_hrm(api_get_user_id(), 0, false, true);
                if (empty($onlyThisUserList)) {
                    echo json_encode([]);
                    break;
                }
            }
            $users = UserManager::getUserListLike($conditions, [], false, 'OR', $onlyThisUserList);
            $result = [];
            if (!empty($users)) {
                foreach ($users as $user) {
                    $result[] = ['id' => $user['id'], 'text' => api_get_person_name($user['firstname'], $user['lastname']).' ('.$user['username'].')'];
                }
                $result['items'] = $result;
            }
            echo json_encode($result);
        }
        break;
    case 'get_user_popup':
        $courseId = isset($_REQUEST['course_id']) ? (int) $_REQUEST['course_id'] : 0;
        $sessionId = isset($_REQUEST['session_id']) ? (int) $_REQUEST['session_id'] : 0;

        $userId = isset($_REQUEST['user_id']) ? (int) $_REQUEST['user_id'] : 0;
        $user_info = api_get_user_info($userId);
        $isAnonymous = api_is_anonymous();
        $currentUserId = api_get_user_id();
        // Close the session as we don't need it any further
        session_write_close();

        if (empty($user_info)) {
            break;
        }

        // Unprivileged users may only see the users related to them, as in GET /api/users
        if (!$isAnonymous) {
            $authorizationChecker = Container::getAuthorizationChecker();
            $isPrivileged = $authorizationChecker->isGranted('ROLE_ADMIN')
                || $authorizationChecker->isGranted('ROLE_SUPER_ADMIN')
                || $authorizationChecker->isGranted('ROLE_GLOBAL_ADMIN')
                || $authorizationChecker->isGranted('ROLE_TEACHER')
                || $authorizationChecker->isGranted('ROLE_SESSION_MANAGER');
            $allowSendToAll = 'true' === api_get_setting('message.allow_send_message_to_all_platform_users')
                && 1 === (int) $user_info['active'];

            if (!$isPrivileged
                && !$allowSendToAll
                && !Container::getUserRepository()->isRelatedUser($currentUserId, $userId)
            ) {
                break;
            }
        }

        // Anonymous visitors may only see the teachers (or session coaches) of a course published in the catalog
        if ($isAnonymous) {
            if (empty($courseId) || 'false' === api_get_setting('catalog.course_catalog_published')) {
                break;
            }

            $coursesNotInCatalog = CoursesAndSessionsCatalog::getCoursesToAvoid();

            if (in_array($courseId, $coursesNotInCatalog)) {
                break;
            }

            $isCourseTeacher = CourseManager::isCourseTeacher($userId, $courseId);

            if (!$isCourseTeacher && $sessionId) {
                $coachIds = array_column(CourseManager::get_coachs_from_course($sessionId, $courseId), 'user_id');
                $isCourseTeacher = in_array($userId, array_map('intval', $coachIds), true);
            }

            if (!$isCourseTeacher) {
                break;
            }
        }
        $completeName = api_htmlentities((string) $user_info['complete_name'], ENT_QUOTES);

        echo '<div class="row">';
        echo '<div class="col-sm-5">';
        echo '<div class="thumbnail">';
        echo Display::img($user_info['avatar'], $completeName);
        echo '</div>';
        echo '</div>';

        echo '<div class="col-sm-7">';

        if ($isAnonymous || 'false' == api_get_setting('show_email_addresses')) {
            $user_info['mail'] = ' ';
        }

        $userData = '<h3>'.$completeName.'</h3>'
            .PHP_EOL
            .api_htmlentities((string) $user_info['mail'], ENT_QUOTES)
            .PHP_EOL
            .api_htmlentities((string) $user_info['official_code'], ENT_QUOTES);

        if ($isAnonymous) {
            if (COURSEMANAGER === (int) $user_info['status']) {
                if ($user_info['status'] === COURSEMANAGER) {
                    echo $userData;
                } else {
                    echo '<h3>-</h3>';
                }
            }
        } else {
            echo Display::url(
                $userData,
                api_get_path(WEB_CODE_PATH).'social/profile.php?u='.$user_info['user_id']
            );
        }
        echo '</div>';
        echo '</div>';

        $url = api_get_path(WEB_AJAX_PATH).'message.ajax.php?'
            .http_build_query(
                [
                    'a' => 'send_message',
                    'user_id' => $user_info['user_id'],
                    'course_id' => $courseId,
                    'session_id' => $sessionId,
                ]
            );

        if (false === $isAnonymous &&
            'true' == api_get_setting('allow_message_tool')
        ) {
            echo '<script>';
            echo '
                $("#send_message_link").on("click", function() {
                    var url = "'.$url.'";
                    var params = $("#send_message").serialize();
                    $.ajax({
                        type: "POST",
                        url: url,
                        data: params,
                        success:function(data) {
                            $("#subject_id").val("");
                            $("#content_id").val("");
                            $("#send_message").html(data);
                            $("#send_message_link").hide();
                        }
                    });
                });';

            echo '</script>';
            echo MessageManager::generate_message_form();
            echo '
                <div class="row">
                    <div class="col-sm-10 col-sm-offset-2">
                        <a class="btn btn--primary" id="send_message_link">
                            <em class="fa fa-envelope"></em> '.get_lang('Send message').'
                        </a>
                    </div>
                </div>
            ';
        }
        break;
    case 'user_id_exists':
        if (api_is_anonymous()) {
            echo '';
        } else {
            if (UserManager::is_user_id_valid($_GET['user_id'])) {
                echo 1;
            } else {
                echo 0;
            }
        }
        break;
    case 'search_tags':
        // Close the session as we don't need it any further
        session_write_close();
        header('Content-Type: application/json');

        $result = ['items' => []];

        if (api_is_anonymous()) {
            echo json_encode($result);
            break;
        }

        if (!isset($_GET['q'], $_GET['field_id'])) {
            echo json_encode($result);
            break;
        }

        $result['items'] = UserManager::get_tags($_GET['q'], $_GET['field_id'], null, '10');
        echo json_encode($result);
        break;
    case 'generate_api_key':
        // Mutates the current user's own API key: the real caller (profile.php) already
        // sends this as POST, so requiring it here closes the GET-CSRF path without a token.
        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
            http_response_code(405);
            exit;
        }
        if (api_is_anonymous()) {
            echo '';
        } else {
            // Close the session as we don't need it any further
            session_write_close();
            $array_list_key = [];
            $user_id = api_get_user_id();
            $api_service = 'dokeos';
            $num = UserManager::update_api_key($user_id, $api_service);
            $array_list_key = UserManager::get_api_keys($user_id, $api_service); ?>
            <div class="form-group">
                <label class="col-sm-2 control-label"><?php echo get_lang('My API key'); ?></label>
                <div class="col-sm-8">
                    <input type="text" name="api_key_generate" id="id_api_key_generate" class="form-control" value="<?php echo $array_list_key[$num]; ?>"/>
                </div>
            </div>
            <?php
        }
        break;
    case 'active_user':
        // State-changing GET request (no page in the code base calls it any more): it needs the session token.
        if (!Security::check_token('get')) {
            echo '-1';
            break;
        }
        $allow = ('true' === api_get_setting('session.allow_disable_user_for_session_admin'));
        if ((api_is_platform_admin() && api_global_admin_can_edit_admin($_GET['user_id'])) ||
            (
                $allow &&
                api_is_session_admin() &&
                api_global_admin_can_edit_admin($_GET['user_id'], null, true)
            )
        ) {
            $user_id = intval($_GET['user_id']);
            $status = intval($_GET['status']);

            if (!empty($user_id)) {
                UserManager::setActiveColumn($user_id, $status);

                // The permission check above already loaded this user into Doctrine with the
                // previous status. Reload it, or the message below sees an inactive recipient
                // and is silently dropped.
                $userEntity = api_get_user_entity($user_id);
                if (null !== $userEntity) {
                    Database::getManager()->refresh($userEntity);
                }

                // Send and email if account is active
                if (1 == $status) {
                    $user_info = api_get_user_info($user_id);
                    // Written in the language of the user being activated, not the acting administrator's.
                    $recipientLanguage = !empty($user_info['locale']) ? $user_info['locale'] : null;
                    $recipientName = api_get_person_name(
                        $user_info['firstname'],
                        $user_info['lastname'],
                        null,
                        PERSON_NAME_EMAIL_ADDRESS
                    );

                    $subject = '['.api_get_setting('siteName').'] '.sprintf(get_lang('Your registration on %s', $recipientLanguage), api_get_setting('site_name'));
                    $emailAdmin = api_get_setting('emailAdministrator');
                    $sender_name = api_get_person_name(
                        api_get_setting('administratorName'),
                        api_get_setting('administratorSurname'),
                        null,
                        PERSON_NAME_EMAIL_ADDRESS
                    );
                    $body = get_lang('Dear', $recipientLanguage)." ".stripslashes($recipientName).",\n\n";
                    $body .= sprintf(
                            get_lang('Your account on %s has just been approved by one of our administrators.', $recipientLanguage),
                            api_get_setting('siteName')
                        )."\n";
                    $body .= sprintf(
                            get_lang('You can now login at %s using the login and the password you have provided.', $recipientLanguage),
                            api_get_path(WEB_PATH)
                        )."\n\n";
                    $body .= get_lang('Have fun,', $recipientLanguage)."\n\n";
                    $body .= api_get_person_name(
                            api_get_setting('administratorName'),
                            api_get_setting('administratorSurname')
                        )."\n".
                        get_lang('Administrator', $recipientLanguage)." ".
                        api_get_setting('siteName')."\nT. ".api_get_setting('administratorTelephone')."\n".
                        get_lang('E-mail', $recipientLanguage)." : ".api_get_setting('emailAdministrator');

                    MessageManager::send_message_simple(
                        $user_id,
                        $subject,
                        $body
                    );
                    Event::addEvent(LOG_USER_ENABLE, LOG_USER_ID, $user_id);
                } else {
                    Event::addEvent(LOG_USER_DISABLE, LOG_USER_ID, $user_id);
                }
                echo $status;
            }
        } else {
            echo '-1';
        }
        break;
    case 'user_by_role':
        if (!api_is_platform_admin()) {
            api_not_allowed(false, null, 403);
        }
        $status = isset($_REQUEST['status']) ? (int) $_REQUEST['status'] : DRH;

        $role = User::getRoleFromStatus($status);
        $users = Container::getUserRepository()->findByRole($role, $_REQUEST['q'], api_get_current_access_url_id());

        if (empty($users)) {
            echo json_encode([]);
            break;
        }

        $items = [];

        foreach ($users as $user) {
            $items[] = [
                'id' => $user->getId(),
                'text' => UserManager::formatUserFullName($user, true),
            ];
        }

        header('Content-Type: application/json');
        echo json_encode(['items' => $items]);
        break;
    case 'teacher_to_basis_course':
        if (!api_is_platform_admin() && !api_is_session_admin() && !api_is_teacher()) {
            echo json_encode([]);
            break;
        }
        // Close the session as we don't need it any further
        session_write_close();

        $urlId = api_get_current_access_url_id();

        $roleList = ['ROLE_TEACHER', 'ROLE_ADMIN', 'ROLE_GLOBAL_ADMIN'];

        $users = Container::getUserRepository()->findByRoleList(
            $roleList,
            $_REQUEST['q'],
            $urlId,
            false,
            100
        );

        if (!$users) {
            echo json_encode([]);
            break;
        }

        $items = [];

        /** @var User $user */
        foreach ($users as $user) {
            $items[] = [
                'id' => $user->getId(),
                'text' => UserManager::formatUserFullName($user, true),
            ];
        }

        header('Content-Type: application/json');
        echo json_encode(['items' => $items]);
        break;
    case 'user_by_all_roles':
        if (!api_is_platform_admin() && !api_is_session_admin() && !api_is_teacher()) {
            echo json_encode([]);
            break;
        }
        // Close the session as we don't need it any further
        session_write_close();

        $urlId = api_get_current_access_url_id();

        $roleList = ['ROLE_STUDENT', 'ROLE_TEACHER', 'ROLE_ADMIN', 'ROLE_GLOBAL_ADMIN'];

        $users = Container::getUserRepository()->findByRoleList(
            $roleList,
            $_REQUEST['q'],
            $urlId,
            false,
            100
        );

        if (!$users) {
            echo json_encode([]);
            break;
        }

        $items = [];

        foreach ($users as $user) {
            $items[] = [
                'id' => $user->getId(),
                'text' => UserManager::formatUserFullName($user, true),
            ];
        }

        header('Content-Type: application/json');
        echo json_encode(['items' => $items]);
        break;
    default:
        echo '';
}
exit;
