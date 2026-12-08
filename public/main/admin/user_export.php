<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AdminPageQueryHelper;

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';
$this_section = SECTION_PLATFORM_ADMIN;

api_protect_admin_script();

$tool_name = get_lang('Export users list');
$interbreadcrumb[] = ["url" => 'index.php', "name" => get_lang('Administration')];
$interbreadcrumb[] = ['url' => '/admin/users', 'name' => get_lang('User management')];

$accessUrl = Container::getAccessUrlUtil()->getCurrent();

set_time_limit(0);
$coursesSessions = [];
$coursesSessions[''] = '--';
$allCoursesFromSessions = SessionManager::getAllCoursesFromAllSessions();
$coursesSessions = array_merge($coursesSessions, $allCoursesFromSessions);

$courses = [];
$courses[''] = '--';
$accessUrlIdForCourses = api_is_multiple_url_enabled() && -1 != api_get_current_access_url_id()
    ? (int) api_get_current_access_url_id()
    : null;
foreach (AdminPageQueryHelper::getCoursePickerList(Database::getManager(), $accessUrlIdForCourses) as $course) {
    $courses[$course['code']] = $course['visual_code'].' - '.$course['title'];
}
$form = new FormValidator('export_users');
$form->addElement('header', $tool_name);
$form->addElement('radio', 'file_type', get_lang('Output file type'), 'XML', 'xml');
$form->addElement('radio', 'file_type', null, 'CSV', 'csv');
$form->addElement('radio', 'file_type', null, 'XLS', 'xls');
$form->addElement('checkbox', 'addcsvheader', get_lang('Include header line?'));
$form->addElement(
    'static',
    null,
    null,
    '<div class="form_help">'
    . get_lang('This will put the fields names on the first line. It is necessary when you want to import the file later on in a Chamilo portal.')
    . '</div>'
);
$form->addSelect('course_code', get_lang('Only users from the course'), $courses);
$form->addSelect('course_session', get_lang('Only users from one course in a session'), $coursesSessions);
$form->addButtonExport(get_lang('Export'));
$form->setDefaults(['file_type' => 'csv']);

if ($form->validate()) {
    $export = $form->exportValues();
    $file_type = $export['file_type'];
    $course_code = Database::escape_string($export['course_code']);
    $courseInfo = api_get_course_info($course_code);
    $courseId = isset($courseInfo['real_id']) ? $courseInfo['real_id'] : 0;

    $courseSessionValue = explode(':', $export['course_session']);
    $courseSessionCode = '';
    $sessionId = 0;
    $courseSessionId = 0;
    $sessionInfo = [];

    if (is_array($courseSessionValue) && isset($courseSessionValue[1])) {
        $courseSessionCode = $courseSessionValue[0];
        $sessionId = $courseSessionValue[1];
        $courseSessionInfo = api_get_course_info($courseSessionCode);
        $courseSessionId = $courseSessionInfo['real_id'];
        $sessionInfo = api_get_session_info($sessionId);
    }

    $exportScope = [];
    $exportAccessUrlId = null;
    if (strlen($course_code) > 0) {
        $exportScope = ['course' => (int) $courseId];
        $filename = 'export_users_'.$course_code.'_'.api_get_local_time();
    } elseif (strlen($courseSessionCode) > 0) {
        $exportScope = ['session' => (int) $sessionId, 'course' => (int) $courseSessionId];
        $filename = 'export_users_'.$courseSessionCode.'_'.$sessionInfo['name'].'_'.api_get_local_time();
    } else {
        if (api_is_multiple_url_enabled() && -1 != api_get_current_access_url_id()) {
            $exportAccessUrlId = (int) api_get_current_access_url_id();
        }
        $filename = 'export_users_'.api_get_local_time();
    }
    $data = [];
    $extra_fields = UserManager::get_extra_fields(0, 0, 5, 'ASC', false);

    if (!empty($export['addcsvheader'])) {
        if ('1' == $export['addcsvheader'] && ('csv' == $export['file_type'] || 'xls' == $export['file_type'])) {
            if ('none' != api_get_configuration_value('password_encryption')) {
                $data[] = [
                    'UserId',
                    'LastName',
                    'FirstName',
                    'Email',
                    'UserName',
                    'AuthSource',
                    'Status',
                    'OfficialCode',
                    'PhoneNumber',
                    'RegistrationDate',
                ];
            } else {
                $data[] = [
                    'UserId',
                    'LastName',
                    'FirstName',
                    'Email',
                    'UserName',
                    'Password',
                    'AuthSource',
                    'Status',
                    'OfficialCode',
                    'PhoneNumber',
                    'RegistrationDate',
                ];
            }

            foreach ($extra_fields as $extra) {
                $data[0][] = $extra[1];
            }
        }
    }

    $exportRows = AdminPageQueryHelper::getUsersForExport(
        Database::getManager(),
        $exportScope,
        'none' == api_get_configuration_value('password_encryption'),
        false,
        $exportAccessUrlId
    );
    foreach ($exportRows as $user) {
        $userEntity = api_get_user_entity($user['UserId']);
        // Read through Doctrine so encrypted phone values never appear in exports.
        $user['PhoneNumber'] = $userEntity->getPhone();
        $user['LastName'] = $userEntity->getLastname();
        $user['FirstName'] = $userEntity->getFirstname();
        $user['UserName'] = $userEntity->getUsername();
        $user['AuthSource'] = implode(', ', $userEntity->getAuthSourcesAuthentications($accessUrl));

        $student_data = UserManager:: get_extra_user_data(
            $user['UserId'],
            true,
            false
        );
        foreach ($student_data as $key => $value) {
            $key = substr($key, 6);
            if (is_array($value)) {
                $user[$key] = $value['extra_'.$key];
            } else {
                $user[$key] = $value;
            }
        }
        // Reorder columns to match the canonical export header order
        $canonicalOrder = ['UserId', 'LastName', 'FirstName', 'Email', 'UserName', 'Password', 'AuthSource', 'Status', 'OfficialCode', 'PhoneNumber', 'RegistrationDate'];
        $ordered = [];
        foreach ($canonicalOrder as $col) {
            if (array_key_exists($col, $user)) {
                $ordered[$col] = $user[$col];
            }
        }
        foreach ($user as $key => $value) {
            if (!array_key_exists($key, $ordered)) {
                $ordered[$key] = $value;
            }
        }
        $data[] = $ordered;
    }

    switch ($file_type) {
        case 'xml':
            Export::arrayToXml($data, $filename, 'Contact', 'Contacts');
            exit;
        case 'csv':
            $headerNames = [];
            if (api_get_configuration_value('password_encryption') !== 'none') {
                $headerNames = ['UserId','LastName','FirstName','Email','UserName','AuthSource','Status','OfficialCode','PhoneNumber','RegistrationDate'];
            } else {
                $headerNames = ['UserId','LastName','FirstName','Email','UserName','Password','AuthSource','Status','OfficialCode','PhoneNumber','RegistrationDate'];
            }
            foreach ($extra_fields as $extra) {
                $headerNames[] = $extra[1];
            }

            $manualHeader = !empty($export['addcsvheader']);
            $reordered    = [];
            if ($manualHeader) {
                $reordered[] = $headerNames;
            }

            foreach ($data as $index => $rowAssoc) {
                if ($manualHeader && $index === 0) {
                    continue;
                }
                $row = [];
                foreach ($headerNames as $col) {
                    $row[] = $rowAssoc[$col] ?? '';
                }
                $reordered[] = $row;
            }

            $data = $reordered;
            Export::arrayToCsv(
                $data,
                $filename,
                false,
                '"',
                false
            );
            exit;
        case 'xls':
            Export::arrayToXls($data, $filename);
            exit;
    }
}

Display :: display_header($tool_name);
$form->display();
Display :: display_footer();
