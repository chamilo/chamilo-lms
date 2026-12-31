<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\ObjectIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SequenceResourceRepository;

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

// setting the section (for the tabs)
$this_section = SECTION_PLATFORM_ADMIN;

$sessionId = isset($_GET['id_session']) ? (int) $_GET['id_session'] : null;

if (empty($sessionId)) {
    api_not_allowed(true);
}

$session = api_get_session_entity($sessionId);
if (null === $session) {
    api_not_allowed(true);
}
SessionManager::protectSession($session);

// The administrators have this page in Vue. The links of the legacy pages still arrive here.
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && SessionManager::isManagedInVue($session)) {
    header('Location: /admin/session-overview?id_session='.$sessionId);

    exit;
}

$codePath = api_get_path(WEB_CODE_PATH);
$tool_name = get_lang('Session overview');
$interbreadcrumb[] = [
    'url' => '/admin/session-list',
    'name' => get_lang('Session list'),
];

$orig_param = '&origin=resume_session';

$em = Database::getManager();
$sessionCategory = $session->getCategory();

$action = $_POST['action'] ?? null;
$url_id = api_get_current_access_url_id();

// Keep the token of the session: regenerating it on every request would invalidate the one of the page that
// sent the request. Every action below changes data and is a POST form carrying the token: legacy pages are not
// covered by CsrfProtectionListener.
$token = Security::get_existing_token();
if (null !== $action && !Security::check_token('post')) {
    api_not_allowed(true);
}

$selfUrl = api_get_self().'?id_session='.$sessionId;
$confirmMessage = addslashes(api_htmlentities(get_lang('Please confirm your choice'), ENT_QUOTES));
// A button that posts one action on one id (the id is a course id, a course code or a user id).
$postButton = static function (
    string $action,
    string $field,
    string $value,
    string $icon,
    string $title,
    bool $confirm = false
) use ($selfUrl, $token, $confirmMessage): string {
    return '<form method="post" action="'.$selfUrl.'" style="display: inline"'
        .($confirm ? ' onsubmit="return confirm(\''.$confirmMessage.'\');"' : '').'>'
        .'<input type="hidden" name="action" value="'.api_htmlentities($action, ENT_QUOTES).'">'
        .'<input type="hidden" name="'.$field.'" value="'.api_htmlentities($value, ENT_QUOTES).'">'
        .'<input type="hidden" name="sec_token" value="'.$token.'">'
        .'<button type="submit" class="p-0 border-0 bg-transparent inline-flex items-center" title="'.api_htmlentities($title, ENT_QUOTES).'">'.$icon.'</button>'
        .'</form>';
};

switch ($action) {
    case 'move_up':
        SessionManager::moveUp($sessionId, (int) ($_POST['course_id'] ?? 0));
        header('Location: '.$selfUrl);

        exit;

        break;

    case 'move_down':
        SessionManager::moveDown($sessionId, (int) ($_POST['course_id'] ?? 0));
        header('Location: '.$selfUrl);

        exit;

        break;

    case 'add_user_to_url':
        // Giving a user access to this URL is not a session management right (a session coach reaches this page).
        if (!api_is_platform_admin()) {
            api_not_allowed(true);
        }
        $user_id = (int) ($_POST['user_id'] ?? 0);
        $result = UrlManager::add_user_to_url($user_id, $url_id);
        $user_info = api_get_user_info($user_id);
        if ($result) {
            Display::addFlash(
                Display::return_message(
                    get_lang('The user has been added').' '.api_get_person_name($user_info['firstname'], $user_info['lastname']),
                    'confirm'
                )
            );
        }
        header('Location: '.$selfUrl);

        exit;

    case 'delete':
        // Delete course from session.
        $idChecked = $_POST['idChecked'] ?? null;
        if (is_array($idChecked)) {
            foreach ($idChecked as $courseCode) {
                $courseInfo = api_get_course_info((string) $courseCode);
                if (!empty($courseInfo['real_id'])) {
                    SessionManager::unsubscribe_course_from_session($sessionId, (int) $courseInfo['real_id']);
                }
            }
        }

        if (!empty($_POST['user'])) {
            SessionManager::unsubscribe_user_from_session($sessionId, (int) $_POST['user']);
        }

        Display::addFlash(Display::return_message(get_lang('Update successful')));
        header('Location: '.$selfUrl);

        exit;

        break;
}

$sessionHeader = Display::page_header(
    Display::getMdiIcon(ObjectIcon::SESSION, 'ch-tool-icon-gradient', null, 32, get_lang('Session')).' '.$session->getTitle(),
    null,
    'h3'
);

$url = Display::url(
    Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon-gradient', null, 32, get_lang('Edit')),
    "session_edit.php?page=resume_session.php&id=$sessionId"
);

$sessionTitle = Display::page_subheader(get_lang('General properties').$url);

$sessionField = new ExtraField('session');
$extraFieldData = $sessionField->getDataAndFormattedValues($sessionId);

$urlList = [];
$isMultipleUrl = api_is_multiple_url_enabled();
if ($isMultipleUrl) {
    $urlList = $session->getUrls();
}

$courseListActions = Display::url(
    Display::getMdiIcon(ActionIcon::ADD, 'ch-tool-icon-gradient', null, 32, get_lang('Add')),
    (api_is_platform_admin() || api_is_session_admin())
        ? "/admin/session-add-courses?id_session=$sessionId"
        : "add_courses_to_session.php?page=resume_session.php&id_session=$sessionId",
    ['class' => 'inline-flex items-center']
);
$courseListActions .= Display::url(
    Display::getMdiIcon('format-list-bulleted', 'ch-tool-icon-gradient', null, 32, get_lang('Courses in this session')),
    "session_course_list.php?id_session=$sessionId",
    ['class' => 'inline-flex items-center']
);

$courseListToShow = '<div class="overflow-hidden rounded-lg border border-gray-30 bg-white shadow-sm">';
$courseListToShow .= '<div class="flex flex-col gap-3 border-b border-gray-20 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">';
$courseListToShow .= '<h2 class="text-lg font-semibold text-gray-90">'.get_lang('Course list').'</h2>';
$courseListToShow .= '<div class="flex items-center gap-3">'.$courseListActions.'</div>';
$courseListToShow .= '</div>';
$courseListToShow .= '<div class="overflow-x-auto">';
$courseListToShow .= '<table id="session-list-course" class="min-w-full divide-y divide-gray-20 text-sm">';
$courseListToShow .= '<thead class="bg-gray-10 text-start text-gray-90"><tr>';
$courseListToShow .= '<th class="px-4 py-3 font-semibold">'.get_lang('Course title').'</th>';
$theoreticalTimeEnabled = 'true' === api_get_setting('tracking.display_theoretical_time');
if ($theoreticalTimeEnabled) {
    $courseListToShow .= '<th class="px-4 py-3 font-semibold">'.get_lang('Theoretical time').'</th>';
}
$courseListToShow .= '<th class="px-4 py-3 font-semibold">'.get_lang('Course tutor').'</th>';
$courseListToShow .= '<th class="px-4 py-3 font-semibold">'.get_lang('Room').'</th>';
$courseListToShow .= '<th class="px-4 py-3 font-semibold">'.get_lang('Users number').'</th>';
$courseListToShow .= '<th class="px-4 py-3 font-semibold text-end">'.get_lang('Detail').'</th>';
$courseListToShow .= '</tr></thead><tbody class="divide-y divide-gray-20 bg-white">';

if (0 === $session->getNbrCourses()) {
    $courseListToShow .= '<tr><td colspan="'.($theoreticalTimeEnabled ? 6 : 5).'" class="px-4 py-10 text-center text-sm text-gray-90">'.get_lang('No course for this session').'</td></tr>';
} else {
    $count = 0;
    $courses = $session->getCourses();
    $allowSkills = 'true' === api_get_setting('skill.allow_skill_rel_items');
    $totalTheoreticalTime = 0;

    /** @var SessionRelCourse $sessionRelCourse */
    foreach ($courses as $sessionRelCourse) {
        $course = $sessionRelCourse->getCourse();
        $courseId = $course->getId();
        $courseCode = $course->getCode();
        $numberOfUsers = SessionManager::getCountUsersInCourseSession($course, $session);
        $namesOfTutors = [];
        $tutorSubscriptions = $session->getSessionRelCourseRelUsersByStatus($course, Session::COURSE_COACH);

        if ($tutorSubscriptions) {
            /** @var SessionRelCourseRelUser $subscription */
            foreach ($tutorSubscriptions as $subscription) {
                $namesOfTutors[] = api_htmlentities(
                    UserManager::formatUserFullName($subscription->getUser(), true),
                    ENT_QUOTES
                );
            }
        }

        $roomLabel = '-';
        $room = $sessionRelCourse->getRoom();
        if (null !== $room) {
            $branchTitle = $room->getBranch()?->getTitle();
            $roomLabel = trim(($branchTitle ? $branchTitle.' — ' : '').$room->getTitle());
        }

        $courseUrl = api_get_course_url($courseId, $sessionId);
        $courseActions = '';
        $courseActions .= Display::url(
            Display::getMdiIcon(ObjectIcon::HOME, 'ch-tool-icon', null, 22, get_lang('Course')),
            $courseUrl,
            ['class' => 'inline-flex items-center']
        );

        if ($allowSkills) {
            $courseActions .= Display::url(
                Display::getMdiIcon('shield-star', 'ch-tool-icon', null, 22, get_lang('Skills')),
                $codePath.'skills/skill_rel_course.php?session_id='.$sessionId.'&course_id='.$courseId,
                ['class' => 'inline-flex items-center']
            );
        }

        if (SessionManager::orderCourseIsEnabled()) {
            $upIcon = Display::getMdiIcon(
                ActionIcon::UP,
                !$count ? 'ch-tool-icon-disabled' : 'ch-tool-icon',
                null,
                ICON_SIZE_SMALL,
                get_lang('Move up')
            );
            $courseActions .= !$count
                ? Display::url($upIcon, '#', ['class' => 'inline-flex items-center'])
                : $postButton('move_up', 'course_id', (string) $courseId, $upIcon, get_lang('Move up'));
            $downIcon = Display::getMdiIcon(
                ActionIcon::DOWN,
                $count + 1 == count($courses) ? 'ch-tool-icon-disabled' : 'ch-tool-icon',
                null,
                ICON_SIZE_SMALL,
                get_lang('Move down')
            );
            $courseActions .= $count + 1 == count($courses)
                ? Display::url($downIcon, '#', ['class' => 'inline-flex items-center'])
                : $postButton('move_down', 'course_id', (string) $courseId, $downIcon, get_lang('Move down'));
        }

        $courseActions .= Display::url(
            Display::getMdiIcon(ActionIcon::ADD_USER, 'ch-tool-icon', null, 22, get_lang('Add a user')),
            $codePath."session/add_users_to_session_course.php?id_session=$sessionId&course_id=$courseId",
            ['class' => 'inline-flex items-center']
        );
        $courseActions .= Display::url(
            Display::getMdiIcon('account-multiple', 'ch-tool-icon', null, 22, get_lang('Users')),
            $codePath."session/session_course_user_list.php?id_session=$sessionId&course_code=$courseCode",
            ['class' => 'inline-flex items-center']
        );
        $courseActions .= Display::url(
            Display::getMdiIcon('archive-arrow-up', 'ch-tool-icon', null, 22, get_lang('Import users list')),
            CourseManager::getCourseUsersUrl((int) $courseId, (int) $sessionId, 'import'),
            ['class' => 'inline-flex items-center']
        );
        $courseActions .= Display::url(
            Display::getMdiIcon('archive-arrow-down', 'ch-tool-icon', null, 22, get_lang('Export users of a course')),
            CourseManager::getCourseUsersUrl((int) $courseId, (int) $sessionId),
            ['class' => 'inline-flex items-center']
        );
        $courseReportingUrl = api_get_path(WEB_PATH).'resources/course-reporting/?'.http_build_query([
            'cid' => (int) $courseId,
            'sid' => (int) $sessionId,
            'gid' => 0,
        ]);
        $courseActions .= Display::url(
            Display::getMdiIcon('chart-box', 'ch-tool-icon', null, 22, get_lang('Reporting')),
            $courseReportingUrl,
            ['class' => 'inline-flex items-center']
        );
        $courseActions .= Display::url(
            Display::getMdiIcon('account-tie-outline', 'ch-tool-icon', null, 22, get_lang('Course tutor')),
            $codePath."session/session_course_edit.php?id_session=$sessionId&page=resume_session.php&course_code=$courseCode$orig_param",
            ['class' => 'inline-flex items-center']
        );
        $courseActions .= $postButton(
            'delete',
            'idChecked[]',
            (string) $courseCode,
            Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, 22, get_lang('Delete')),
            get_lang('Delete'),
            true
        );

        $courseListToShow .= '<tr class="hover:bg-gray-10">';
        $courseListToShow .= '<td class="px-4 py-3 align-middle font-medium text-gray-90">'.Display::url(
            api_htmlentities($course->getTitle().' ('.$course->getVisualCode().')', ENT_QUOTES),
            $courseUrl,
            ['class' => 'hover:underline']
        ).'</td>';
        if ($theoreticalTimeEnabled) {
            // Minutes stored in the course extra field "theoretical_time".
            $theoreticalTime = CourseManager::get_course_extra_field_value('theoretical_time', $courseCode);
            $theoreticalMinutes = is_numeric($theoreticalTime) ? (int) $theoreticalTime : 0;
            $totalTheoreticalTime += $theoreticalMinutes;
            $courseListToShow .= '<td class="px-4 py-3 align-middle text-gray-90">'
                .sprintf('%02d:%02d', intdiv($theoreticalMinutes, 60), $theoreticalMinutes % 60).'</td>';
        }
        $courseListToShow .= '<td class="px-4 py-3 align-middle text-gray-90">'.($namesOfTutors ? implode('<br>', $namesOfTutors) : get_lang('none')).'</td>';
        $courseListToShow .= '<td class="px-4 py-3 align-middle text-gray-90">'.api_htmlentities($roomLabel, ENT_QUOTES).'</td>';
        $courseListToShow .= '<td class="px-4 py-3 align-middle text-gray-90">'.$numberOfUsers.'</td>';
        $courseListToShow .= '<td class="px-4 py-3 align-middle"><div class="flex flex-wrap items-center justify-end gap-2">'.$courseActions.'</div></td>';
        $courseListToShow .= '</tr>';
        $count++;
    }

    if ($theoreticalTimeEnabled) {
        $courseListToShow .= '<tr class="font-semibold">';
        $courseListToShow .= '<td class="px-4 py-3 align-middle text-gray-90">'.get_lang('Total').'</td>';
        $courseListToShow .= '<td class="px-4 py-3 align-middle text-gray-90">'
            .sprintf('%02d:%02d', intdiv($totalTheoreticalTime, 60), $totalTheoreticalTime % 60).'</td>';
        $courseListToShow .= '<td class="px-4 py-3">-</td><td class="px-4 py-3">-</td><td class="px-4 py-3">-</td><td class="px-4 py-3"></td>';
        $courseListToShow .= '</tr>';
    }
}

$courseListToShow .= '</tbody></table></div></div>';

$url = '&nbsp;'.Display::url(
    Display::getMdiIcon(ActionIcon::ADD, 'ch-tool-icon-gradient', null, 32, get_lang('Add')),
    (api_is_platform_admin() || api_is_session_admin())
        ? "/admin/session-add-users?id_session=$sessionId"
        : $codePath."session/add_users_to_session.php?page=resume_session.php&id_session=$sessionId"
);
$url .= Display::url(
    Display::getMdiIcon('archive-arrow-up', 'ch-tool-icon-gradient', null, 32, get_lang('Import users')),
    $codePath."session/session_user_import.php?id_session=$sessionId"
);
$url .= Display::url(
    Display::getMdiIcon('archive-arrow-down', 'ch-tool-icon-gradient', null, 32, get_lang('Export users list')),
    $codePath."user/user_export.php?file_type=csv&session=$sessionId&addcsvheader=1"
);

$userListToShow = Display::page_subheader(get_lang('User list').$url);
$sessionRelUsers = Container::getSessionRepository()
    ->getUsersByAccessUrl($session, api_get_url_entity(), [Session::STUDENT, Session::DRH])
;

if (!empty($sessionRelUsers)) {
    $table = new HTML_Table(['class' => 'table table-bordered', 'id' => 'session-user-list']);
    $table->setHeaderContents(0, 0, '#');
    $table->setHeaderContents(0, 1, get_lang('User'));
    $table->setHeaderContents(0, 2, get_lang('Status'));
    $table->setHeaderContents(0, 3, get_lang('Registration date'));
    $table->setHeaderContents(0, 4, get_lang('Detail'));
    $row = 1;
    foreach ($sessionRelUsers as $sessionRelUser) {
        $user = $sessionRelUser->getUser();
        $userId = $user->getId();

        $userLink = '<a href="'.$codePath.'admin/user_information.php?user_id='.$userId.'">'.
            api_htmlentities(UserManager::formatUserFullName($user, true)).'</a>';

        $reportingLink = Display::url(
            Display::getMdiIcon('chart-box', 'ch-tool-icon', null, 22, get_lang('Reporting')),
            '/reporting/learners/'.$userId.'?'.http_build_query(['returnTo' => 'admin-session-overview', 'returnOverviewSessionId' => $sessionId])
        );

        $courseUserLink = Display::url(
            Display::getMdiIcon('book-open-page-variant', 'ch-tool-icon', null, 22, get_lang('Block user from courses in this session')),
            $codePath.'session/session_course_user.php?id_user='.$userId.'&id_session='
            .$sessionId
        );

        $removeLink = $postButton(
            'delete',
            'user',
            (string) $userId,
            Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, 22, get_lang('Delete')),
            get_lang('Delete'),
            true
        );

        $addUserToUrlLink = '';
        $editUrl = null;
        /*
        if (isset($sessionInfo['duration']) && !empty($sessionInfo['duration'])) {
            $editUrl = $codePath . 'session/session_user_edit.php?session_id=' . $sessionId . '&user_id=' . $userId;
            $editUrl = Display::url(
                Display::getMdiIcon(ObjectIcon::AGENDA, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Edit session duration')),
                $editUrl
            );
        }*/
        $link = $reportingLink.$courseUserLink.$removeLink.$addUserToUrlLink.$editUrl;

        switch ($sessionRelUser->getRelationType()) {
            case Session::DRH:
                $status = get_lang('Human Resources Manager');
                $link = Display::url(
                    Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon', null, 22, get_lang('Edit')),
                    $codePath.'admin/dashboard_add_sessions_to_user.php?user='.$userId
                );

                break;

            default:
                $status = get_lang('Learner');
        }

        $registered = Display::dateToStringAgoAndLongDate($sessionRelUser->getRegisteredAt());

        $table->setCellContents($row, 0, $row);
        $table->setCellContents($row, 1, $userLink);
        $table->setCellContents($row, 2, $status);
        $table->setCellContents($row, 3, $registered);
        $table->setCellContents($row, 4, $link);
        $row++;
    }
    $userListToShow .= $table->toHtml();
}

/** @var SequenceResourceRepository $repo */
$repo = $em->getRepository(SequenceResource::class);
$requirementAndDependencies = $repo->getRequirementAndDependencies(
    $sessionId,
    SequenceResource::SESSION_TYPE
);

$requirements = '';
if (!empty($requirementAndDependencies['requirements'])) {
    $requirements = Display::page_subheader(get_lang('Requirements'));
    $requirements .= implode(' + ', array_column($requirementAndDependencies['requirements'], 'admin_link'));
}
$dependencies = '';
if (!empty($requirementAndDependencies['dependencies'])) {
    $dependencies = Display::page_subheader(get_lang('Items that depend on the reference'));
    $dependencies .= implode(', ', array_column($requirementAndDependencies['dependencies'], 'admin_link'));
}

$programmedAnnouncement = new ScheduledAnnouncement();
$programmedAnnouncement = $programmedAnnouncement->allowed();

$tpl = new Template($tool_name);
$tpl->assign('session_header', $sessionHeader);
$tpl->assign('title', $sessionTitle);
$tpl->assign('session', $session);
$tpl->assign('programmed_announcement', $programmedAnnouncement);
$tpl->assign('session_dates', SessionManager::parseSessionDates($session, true));
$tpl->assign('session_visibility', SessionManager::getSessionVisibility($session));
$tpl->assign('url_list', $urlList);
$tpl->assign('extra_fields', $extraFieldData);
$tpl->assign('course_list', $courseListToShow);
$tpl->assign('user_list', $userListToShow);
$tpl->assign('dependencies', $dependencies);
$tpl->assign('requirements', $requirements);
// The session summary page is an administration page. The session.show_session_data
// setting is intended for learner-facing session catalog views, not for admins.
$tpl->assign('show_session_data', true);

$layout = $tpl->get_template('session/resume_session.tpl');
$tpl->display($layout);
