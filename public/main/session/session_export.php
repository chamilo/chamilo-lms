<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Helpers\XmlEscaper;

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

// setting the section (for the tabs)
$this_section = SECTION_PLATFORM_ADMIN;

api_protect_admin_script(true);

if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $sessionId = isset($_GET['session_id']) ? max(0, (int) $_GET['session_id']) : 0;
    header('Location: /admin/session-export'.($sessionId > 0 ? '?session_id='.$sessionId : ''));
    exit;
}


$session_id = isset($_GET['session_id']) ? intval($_GET['session_id']) : 0;

$formSent = 0;
$errorMsg = '';

$archivePath = api_get_path(SYS_ARCHIVE_PATH);
$archiveURL = api_get_path(WEB_CODE_PATH).'course_info/download.php?archive_path=&archive=';

$tool_name = get_lang('Export sessions list');
$interbreadcrumb[] = ['url' => '/admin', 'name' => get_lang('Administration')];
$interbreadcrumb[] = ['url' => '/admin/sessions', 'name' => get_lang('Sessions management')];
$interbreadcrumb[] = ['url' => '/admin/session-list', 'name' => get_lang('Session list')];
set_time_limit(0);
if (isset($_POST['formSent'])) {
    $formSent = $_POST['formSent'];
    // Both values end up in a SQL query and in the export file name: never trust them as-is.
    $file_type = isset($_POST['file_type']) && in_array($_POST['file_type'], ['csv', 'xls', 'xml'], true)
        ? $_POST['file_type']
        : 'csv';
    $session_id = isset($_POST['session_id']) ? (int) $_POST['session_id'] : 0;
    // The form only offers the sessions of the current access URL: a posted id
    // from another one must not be exported either.
    $accessUrlId = api_is_multiple_url_enabled() ? api_get_current_access_url_id() : -1;
    $sessionRows = SessionManager::getSessionsForExport($session_id, $accessUrlId);

    if (!empty($sessionRows)) {
        $sessionListToExport = [];
        if (in_array($file_type, ['csv', 'xls'])) {
            $archiveFile = 'export_sessions_'.$session_id.'_'.api_get_local_time();
            $cvs = true;
            $sessionListToExport[] = [
                'SessionName',
                'Tutor',
                'DateStart',
                'DateEnd',
                'Visibility',
                'SessionCategory',
                'Users',
                'Courses',
            ];
        } else {
            if (!file_exists($archivePath)) {
                mkdir($archivePath, api_get_permissions_for_new_directories(), true);
            }

            if (!file_exists($archivePath.'index.html')) {
                $fp = fopen($archivePath.'index.html', 'w');
                fputs($fp, '<html><head></head><body></body></html>');
                fclose($fp);
            }

            // basename() keeps the write inside the archive directory even if the name changes later on.
            $archiveFile = basename('export_sessions_'.$session_id.'_'.api_get_local_time().'.'.$file_type);
            while (file_exists($archivePath.$archiveFile)) {
                $archiveFile = basename('export_users_'.$session_id.'_'.api_get_local_time().'_'.uniqid('').'.'.$file_type);
            }

            $cvs = false;
            $fp = fopen($archivePath.$archiveFile, 'w');
            fputs($fp, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Sessions>\n");
        }

        foreach ($sessionRows as $row) {
            // api_protect_admin_script(true) lets every session admin in: export only the sessions he manages.
            if (!SessionManager::canManageSessionId((int) $row['id'])) {
                continue;
            }
            $row['title'] = str_replace(';', ',', $row['title']);
            $row['username'] = str_replace(';', ',', $row['username']);
            $row['access_start_date'] = str_replace(';', ',', $row['access_start_date']);
            $row['access_end_date'] = str_replace(';', ',', $row['access_end_date']);
            $row['visibility'] = str_replace(';', ',', $row['visibility']);
            $row['session_category'] = str_replace(';', ',', $row['session_category_id']);
            // users
            $users = '';
            foreach (SessionManager::getSessionStudentUsernames((int) $row['id']) as $username) {
                if ($cvs) {
                    $users .= str_replace(';', ',', $username).'|';
                } else {
                    $users .= "\t\t<User>".XmlEscaper::text($username)."</User>\n";
                }
            }

            if (!empty($users) && $cvs) {
                $users = api_substr($users, 0, api_strlen($users) - 1);
            }

            // Courses
            $courses = '';
            foreach (SessionManager::getSessionCoursesForExport((int) $row['id']) as $rowCourses) {
                // get coachs from a course
                $coachs = SessionManager::getSessionCourseCoachUsernames((int) $row['id'], $rowCourses['c_id']);

                $coachs = implode(",", $coachs);

                if ($cvs) {
                    $courses .= str_replace(';', ',', $rowCourses['code']);
                    $courses .= '['.str_replace(';', ',', $coachs).'][';
                } else {
                    $courses .= "\t\t<Course>\n";
                    $courses .= "\t\t\t<CourseCode>".XmlEscaper::text($rowCourses['code'])."</CourseCode>\n";
                    $courses .= "\t\t\t<Tutor>".XmlEscaper::text($coachs)."</Tutor>\n";
                }

                // rel user courses
                $userscourse = '';
                foreach (SessionManager::getSessionCourseStudentUsernames((int) $row['id'], $rowCourses['c_id']) as $username) {
                    if ($cvs) {
                        $userscourse .= str_replace(';', ',', $username).',';
                    } else {
                        $courses .= "\t\t\t<User>".XmlEscaper::text($username)."</User>\n";
                    }
                }

                if ($cvs) {
                    if (!empty($userscourse)) {
                        $userscourse = api_substr(
                            $userscourse,
                            0,
                            api_strlen($userscourse) - 1
                        );
                    }

                    $courses .= $userscourse.']|';
                } else {
                    $courses .= "\t\t</Course>\n";
                }
            }

            if (!empty($courses) && $cvs) {
                $courses = api_substr($courses, 0, api_strlen($courses) - 1);
            }
            $add = $courses;

            if (in_array($file_type, ['csv', 'xls'])) {
                $sessionListToExport[] = [
                    $row['title'],
                    $row['username'],
                    $row['access_start_date'],
                    $row['access_end_date'],
                    $row['visibility'],
                    $row['session_category'],
                    $users,
                    $courses,
                ];
            } else {
                $add = "\t<Session>\n"
                         ."\t\t<SessionName>".XmlEscaper::text($row['title'])."</SessionName>\n"
                         ."\t\t<Tutor>".XmlEscaper::text($row['username'])."</Tutor>\n"
                         ."\t\t<DateStart>".XmlEscaper::text($row['access_start_date'])."</DateStart>\n"
                         ."\t\t<DateEnd>".XmlEscaper::text($row['access_end_date'])."</DateEnd>\n"
                         ."\t\t<Visibility>".XmlEscaper::text($row['visibility'])."</Visibility>\n"
                         ."\t\t<SessionCategory>".XmlEscaper::text($row['session_category'])."</SessionCategory>\n"
                         .$users
                         .$courses;
            }

            if (!$cvs) {
                $add .= "\t</Session>\n";
                fputs($fp, $add);
            }
        }

        switch ($file_type) {
            case 'xml':
                fputs($fp, "</Sessions>\n");
                fclose($fp);
                $errorMsg = get_lang('The users list has been exported.').'<br/>
                <a class="btn btn--plain" href="'.$archiveURL.$archiveFile.'">'.get_lang('Download the file').'</a>';
                break;
            case 'csv':
                Export::arrayToCsv($sessionListToExport, $archiveFile);
                exit;
            case 'xls':
                Export::arrayToXls($sessionListToExport, $archiveFile);
                exit;
                break;
        }
    }
}

// display the header
Display::display_header($tool_name);

//select of sessions
$sessions = SessionManager::getSessionTitlesForSelect(
    api_is_multiple_url_enabled() ? api_get_current_access_url_id() : -1
);

$actions = '<a href="/admin/session-list">'.
        Display::getMdiIcon(ActionIcon::BACK, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Back to').' '.get_lang('Session list')).'</a>';
echo Display::toolbarAction('toolbar', [$actions]);

if (!empty($errorMsg)) {
    echo Display::return_message($errorMsg, 'normal', false); //main API
}

$form = new FormValidator('session_export', 'post', api_get_self());
$form->addElement('hidden', 'formSent', 1);
$form->addElement('radio', 'file_type', get_lang('Output file type'), 'CSV', 'csv', null);
$form->addElement('radio', 'file_type', '', 'XLS', 'xls', null);
$form->addElement('radio', 'file_type', null, 'XML', 'xml', null, ['id' => 'file_type_xml']);

$options = [];
$options['0'] = get_lang('All the sessions');
foreach ($sessions as $enreg) {
    $options[$enreg['id']] = $enreg['title'];
}

$form->addSelect('session_id', get_lang('Choose the session to export'), $options);
$form->addButtonExport(get_lang('Export session(s)'));

$defaults = [];
$defaults['file_type'] = 'csv';
$form->setDefaults($defaults);
$form->display();
unset($courses);
Display::display_footer();
