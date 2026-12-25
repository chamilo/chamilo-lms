<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;
use Doctrine\Common\Collections\Criteria;

/**
 * Generate a teacher time report in platform by session only.
 */
$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

if (!api_is_platform_admin(true) && !api_is_teacher()) {
    api_not_allowed(true);
}

$toolName = get_lang('Teachers time report by session');

$em = Database::getManager();
$managesAllSessions = api_is_platform_admin()
    || (api_is_session_admin()
        && 'true' === api_get_setting('session.allow_session_admins_to_manage_all_sessions'));
if ($managesAllSessions) {
    $sessionsInfo = SessionManager::get_sessions_list();
} else {
    $sessionsInfo = Tracking::get_sessions_coached_by_user(api_get_user_id());
    if (api_is_session_admin()) {
        $sessionsInfo = array_column(
            array_merge(
                SessionManager::getSessionsFollowedByUser(api_get_user_id(), SESSIONADMIN),
                $sessionsInfo
            ),
            null,
            'id'
        );
    }
}
$session = null;

$form = new FormValidator('teacher_time_report_by_session', 'GET');
$selectSession = $form->addSelect(
    'session',
    get_lang('Session'),
    [0 => get_lang('none')]
);
$form->addButtonFilter(get_lang('Filter'));

foreach ($sessionsInfo as $sessionInfo) {
    $selectSession->addOption($sessionInfo['title'], $sessionInfo['id']);
}

$allowedSessionIds = array_map('intval', array_column($sessionsInfo, 'id'));
if (isset($_GET['session']) && intval($_GET['session'])) {
    $requestedSessionId = intval($_GET['session']);
    if (!api_is_platform_admin() && !in_array($requestedSessionId, $allowedSessionIds, true)) {
        api_not_allowed(true);
    }
    $form->setDefaults(['session' => $requestedSessionId]);
    $session = api_get_session_entity($requestedSessionId);
}

$data = [];
$coursesInfo = [];
$usersInfo = [];

if ($session) {
    $sessionCourses = $session->getCourses();

    foreach ($sessionCourses as $sessionCourse) {
        $course = $sessionCourse->getCourse();
        $coursesInfo[$course->getId()] = $course->getCode();
        $criteria = Criteria::create()->where(
            Criteria::expr()->eq('status', Session::COURSE_COACH)
        );
        $userCourseSubscriptions = $session
            ->getUserCourseSubscriptions()
            ->matching($criteria);

        foreach ($userCourseSubscriptions as $userCourseSubscription) {
            $user = $userCourseSubscription->getUser();

            if (!array_key_exists($user->getId(), $usersInfo)) {
                $usersInfo[$user->getId()] = [
                    'code' => $user->getOfficialCode(),
                    'complete_name' => UserManager::formatUserFullName($user),
                    'time_in_platform' => api_time_to_hms(
                        Tracking::get_time_spent_on_the_platform($user->getId(), 'ever')
                    ),
                    'first_connection' => Tracking::get_first_connection_date($user->getId()),
                    'last_connection' => Tracking::get_last_connection_date($user->getId()),
                ];
            }

            $usersInfo[$user->getId()][$course->getId().'_number_of_students'] = null;
            $usersInfo[$user->getId()][$course->getId().'_number_of_works'] = null;
            $usersInfo[$user->getId()][$course->getId().'_last_work'] = null;
            $usersInfo[$user->getId()][$course->getId().'_time_spent_of_course'] = null;

            if (!$session->hasCourseCoachInCourse($user, $course)) {
                continue;
            }

            $studentPubRepo = Container::getStudentPublicationRepository();
            $works = $studentPubRepo->findWorksByTeacher($user, $course, $session);

            $usersInfo[$user->getId()][$course->getId().'_number_of_students'] = $sessionCourse->getNbrUsers();
            $usersInfo[$user->getId()][$course->getId().'_number_of_works'] = count($works);
            $usersInfo[$user->getId()][$course->getId().'_time_spent_of_course'] = api_time_to_hms(
                Tracking::get_time_spent_on_the_course($user->getId(), $course->getId(), $session->getId())
            );

            $lastWork = array_pop($works);

            if (!$lastWork) {
                continue;
            }

            $usersInfo[$user->getId()][$course->getId().'_last_work'] = api_get_local_time($lastWork->getSentDate()->getTimestamp());
        }
    }
}

if (isset($_GET['export']) && $session && $coursesInfo && $usersInfo) {
    $fileName = get_lang('Teachers time report').' '.api_get_local_time();

    $dataToExport = [];
    $dataToExport[] = [$toolName, $session->getTitle()];
    $dataToExport['headers'] = [
        get_lang('Code'),
        get_lang('Tutor name'),
        get_lang('Time spent in portal'),
        get_lang('First login in platform'),
        get_lang('Latest login in platform'),
    ];

    foreach ($coursesInfo as $courseCode) {
        $dataToExport['headers'][] = $courseCode;
        $dataToExport['headers'][] = get_lang('Number of works');
        $dataToExport['headers'][] = get_lang('Last work');
        $dataToExport['headers'][] = sprintf(get_lang('Time report for course %s'), $courseCode);
    }

    foreach ($usersInfo as $user) {
        $dataToExport[] = $user;
    }

    foreach ($data as $row) {
        $contents = [
            $row['code'],
            $row['complete_name'],
            $row['time_in_platform'],
            $row['first_connection'],
            $row['last_connection'],
        ];

        foreach ($row['courses'] as $course) {
            $headers[] = $course['code'];
            $headers[] = get_lang('Number of works');
            $headers[] = get_lang('Last work');
            $headers[] = sprintf(get_lang('Time report for course %s'), $course['code']);
            $contents[] = $course['number_of_students'];
            $contents[] = $course['number_of_works'];
            $contents[] = $course['last_work'];
            $contents[] = $course['time_spent_of_course'];
        }

        $dataToExport[] = [get_lang('Session'), $session->getTitle()];
        $dataToExport[] = $headers;
        $dataToExport[] = $contents;
    }

    switch ($_GET['export']) {
        case 'xls':
            Export::export_table_xls_html($dataToExport, $fileName);
            break;
        case 'csv':
            Export::arrayToCsv($dataToExport, $fileName);
            break;
    }
    exit;
}

$this_section = SECTION_PLATFORM_ADMIN;
$interbreadcrumb[] = ['url' => api_get_path(WEB_CODE_PATH).'my_space/', 'name' => get_lang('Reporting')];
$interbreadcrumb[] = [
    'url' => api_get_path(WEB_CODE_PATH).'my_space/session.php',
    'name' => get_lang('Followed sessions'),
];

$view = new Template($toolName);
$view->assign('form', $form->returnForm());

if ($session) {
    $view->assign('session', ['id' => $session->getId(), 'name' => $session->getTitle()]);
    $view->assign('courses', $coursesInfo);
    $view->assign('users', $usersInfo);

    $actions = Display::url(
        Display::getMdiIcon(ActionIcon::EXPORT_CSV, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('CSV export')),
        api_get_self().'?'.http_build_query(['export' => 'csv', 'session' => $session->getId()])
    );
    $actions .= Display::url(
        Display::getMdiIcon(ActionIcon::EXPORT_SPREADSHEET, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Excel export')),
        api_get_self().'?'.http_build_query(['export' => 'xls', 'session' => $session->getId()])
    );

    $view->assign(
        'actions',
        Display::toolbarAction('toolbar', [$actions])
    );
}

$template = $view->get_template('admin/teachers_time_by_session_report.tpl');
$content = $view->fetch($template);

$view->assign('header', $toolName);
$view->assign('content', $content);
$view->display_one_col_template();
