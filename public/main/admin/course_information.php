<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\ToolIcon;
use Chamilo\CoreBundle\Framework\Container;

/**
 * This script gives information about a course.
 *
 * @author Bart Mollet
 */
$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';
$this_section = SECTION_PLATFORM_ADMIN;

api_protect_admin_script();

if (!isset($_GET['id'])) {
    api_not_allowed(true);
}

$course = api_get_course_entity($_GET['id']);
if (null === $course) {
    api_not_allowed(true);
}

$courseId = $course->getId();
$sessionId = isset($_GET['id_session']) ? (int) $_GET['id_session'] : 0;

$courseUrl = api_get_course_url($courseId);
$interbreadcrumb[] = ['url' => 'index.php', 'name' => get_lang('Administration')];
$interbreadcrumb[] = ['url' => '/admin/course-list', 'name' => get_lang('Courses')];

Display::display_header($course->getTitleAndCode());

echo Display::toolbarAction(
    'info',
    [
        Display::url(
            Display::getMdiIcon(ToolIcon::COURSE_HOME, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Course home')),
            $courseUrl
        ),
    ]
);

$illustrationRepo = Container::getIllustrationRepository();
$illustrationUrl = $illustrationRepo->getIllustrationUrl($course, 'course_picture_medium');
echo '  <img class="img-thumbnail" src="'.$illustrationUrl.'" />';

/*
 * Show all users subscribed in this course.
 */
echo Display::page_header(get_lang('Users'));

$courseUsers = CourseManager::getUsersForCourseInformation(
    (int) $courseId,
    api_is_multiple_url_enabled() ? (int) api_get_current_access_url_id() : null
);
$is_western_name_order = api_is_western_name_order();
if (count($courseUsers) > 0) {
    $users = [];
    foreach ($courseUsers as $obj) {
        $user = [];
        $user[] = $obj['officialCode'];
        if ($is_western_name_order) {
            $user[] = $obj['firstname'];
            $user[] = $obj['lastname'];
        } else {
            $user[] = $obj['lastname'];
            $user[] = $obj['firstname'];
        }
        $user[] = Display:: encrypted_mailto_link($obj['email'], $obj['email']);
        $user[] = 5 == $obj['course_status'] ? get_lang('Learner') : get_lang('Trainer');
        $user[] = '<a href="user_information.php?user_id='.$obj['user_id'].'">'.
            Display::getMdiIcon(ActionIcon::INFORMATION, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('user information')).'</a>';
        $users[] = $user;
    }
    $table = new SortableTableFromArray($users, 0, 20, 'user_table');
    $table->set_additional_parameters(['code' => $course->getCode()]);
    $table->set_other_tables(['usage_table', 'class_table']);
    $table->set_header(0, get_lang('Official code'), true);
    if ($is_western_name_order) {
        $table->set_header(1, get_lang('First name'), true);
        $table->set_header(2, get_lang('Last name'), true);
    } else {
        $table->set_header(1, get_lang('Last name'), true);
        $table->set_header(2, get_lang('First name'), true);
    }
    $table->set_header(3, get_lang('E-mail'), true);
    $table->set_header(4, get_lang('Status'), true);
    $table->set_header(5, '', false);
    $table->display();
} else {
    echo get_lang('No users in course');
}

$sessionList = SessionManager::get_session_by_course($courseId);

$url = api_get_path(WEB_CODE_PATH);
if (!empty($sessionList)) {
    foreach ($sessionList as &$session) {
        $session[0] = Display::url($session[0], $url.'session/resume_session.php?id_session='.$session['id']);
        unset($session[1]);
    }
    echo Display::page_header(get_lang('Course sessions'));
    $table = new SortableTableFromArray($sessionList, 0, 20, 'user_table');
    $table->display();
}

Display::display_footer();
