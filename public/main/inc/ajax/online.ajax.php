<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;

$_dont_save_user_course_access = true;

require_once __DIR__.'/../global.inc.php';

$action = isset($_GET['a']) ? $_GET['a'] : '';

switch ($action) {
    case 'get_users_online':
        if (api_is_anonymous()) {
            echo '';
            break;
        }
        echo returnNotificationMenu();
        break;
    case 'load_online_user':
        // CidReqListener only checks "cid", so the course of "cidReq" needs its own check.
        $courseCode = is_string($_GET['cidReq'] ?? null) ? $_GET['cidReq'] : '';
        if ('' !== $courseCode) {
            $course = Container::getCourseRepository()->findOneBy(['code' => $courseCode]);
            if (null === $course || !Container::getAuthorizationChecker()->isGranted(CourseVoter::VIEW, $course)) {
                exit;
            }
        }

        if (!accessToWhoIsOnline('' !== $courseCode)) {
            exit;
        }
        $images_to_show = MAX_ONLINE_USERS;
        $page = intval($_REQUEST['online_page_nr']);
        $max_page = ceil(who_is_online_count() / $images_to_show);
        $page_rows = ($page - 1) * MAX_ONLINE_USERS;
        if (!empty($max_page) && $page <= $max_page) {
            if ('' !== $courseCode) {
                $user_list = who_is_online_in_this_course(
                    $page_rows,
                    $images_to_show,
                    api_get_user_id(),
                    api_get_setting('time_limit_whosonline'),
                    $courseCode
                );
            } else {
                $user_list = who_is_online($page_rows, $images_to_show);
            }
            if (!empty($user_list)) {
                echo SocialManager::display_user_list($user_list, false);
                exit;
            }
        }
        echo 'end';
        break;
    default:
        break;
}
