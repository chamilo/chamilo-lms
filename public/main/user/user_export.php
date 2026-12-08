<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AdminPageQueryHelper;
use Chamilo\CoreBundle\Helpers\UserExportAccessHelper;

require_once __DIR__.'/../inc/global.inc.php';
$this_section = SECTION_COURSES;

api_protect_admin_script(true, true);

$accessUrlUtil = Container::getAccessUrlUtil();

$encryption = api_get_configuration_value('password_encryption');

$export = [];
$export['file_type'] = isset($_REQUEST['file_type']) ? $_REQUEST['file_type'] : null;
$export['course_code'] = isset($_REQUEST['course_code']) ? $_REQUEST['course_code'] : null;
$export['course_session'] = isset($_REQUEST['course_session']) ? $_REQUEST['course_session'] : null;
$export['addcsvheader'] = isset($_REQUEST['addcsvheader']) ? $_REQUEST['addcsvheader'] : null;
$export['session'] = isset($_REQUEST['session']) ? $_REQUEST['session'] : null;

$fileType = $export['file_type'];
$course_code = Database::escape_string($export['course_code']);
$courseInfo = api_get_course_info($course_code);
$courseId = isset($courseInfo['real_id']) ? $courseInfo['real_id'] : 0;

$courseSessionValue = explode(':', (string) $export['course_session']);
$courseSessionCode = '';
$sessionId = 0;
$courseSessionId = 0;
$sessionInfo = [];

if (!empty($export['session'])) {
    $sessionInfo = api_get_session_info($export['session']);
    $sessionId = isset($sessionInfo['id']) ? $sessionInfo['id'] : 0;
}

if (is_array($courseSessionValue) && isset($courseSessionValue[1])) {
    $courseSessionCode = $courseSessionValue[0];
    $sessionId = (int) $courseSessionValue[1];
    $courseSessionInfo = api_get_course_info($courseSessionCode);
    $courseSessionId = (int) $courseSessionInfo['real_id'];
    $sessionInfo = api_get_session_info($sessionId);
}

// api_protect_admin_script(true, true) lets every session admin in: only the users of the sessions he manages.
$requestedSessionIds = [(int) $export['session']];
if (isset($courseSessionValue[1])) {
    $requestedSessionIds[] = (int) $courseSessionValue[1];
}
if (!UserExportAccessHelper::isAllowed(
    api_is_platform_admin(),
    $requestedSessionIds,
    strlen($course_code) > 0,
    static fn (int $id): bool => SessionManager::canManageSessionId($id)
)) {
    api_not_allowed(true);
}

$accessUrl = $accessUrlUtil->getCurrent();
$exportAccessUrlId = null;
if ($accessUrlUtil->isMultiple() && -1 != $accessUrl->getId()) {
    $exportAccessUrlId = (int) $accessUrl->getId();
}

if (strlen($course_code) > 0) {
    $exportScope = ['course' => (int) $courseId];
    $filename = 'export_users_'.$course_code.'_'.api_get_local_time();
} elseif (strlen($courseSessionCode) > 0) {
    $exportScope = ['session' => (int) $sessionId, 'course' => (int) $courseSessionId];
    $filename = 'export_users_'.$courseSessionCode.'_'.$sessionInfo['name'].'_'.api_get_local_time();
} elseif ($sessionId > 0) {
    $exportScope = ['session' => (int) $sessionId];
    $filename = 'export_users_'.$sessionInfo['name'].'_'.api_get_local_time();
} else {
    $exportScope = [];
    $filename = 'export_users_'.api_get_local_time();
}
$data = [];
$extra_fields = UserManager::get_extra_fields(0, 0, 5, 'ASC', false);
if ('1' == $export['addcsvheader'] && 'csv' === $export['file_type']) {
    if ('none' !== $encryption) {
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

$exportRows = AdminPageQueryHelper::getUsersForExport(
    Database::getManager(),
    $exportScope,
    'none' === $encryption,
    true,
    $exportAccessUrlId
);
foreach ($exportRows as $user) {
    $userEntity = api_get_user_entity($user['UserId']);
    // Read through Doctrine so encrypted phone values never appear in exports.
    $user['Phone'] = $userEntity->getPhone();
    $studentData = UserManager:: get_extra_user_data(
        $user['UserId'],
        true,
        false
    );
    foreach ($studentData as $key => $value) {
        $key = substr($key, 6);
        if (is_array($value)) {
            $user[$key] = $value['extra_'.$key];
        } else {
            $user[$key] = $value;
        }
    }

    $authSources = $userEntity->getAuthSourcesByUrl($accessUrl)
        ->map(fn (UserAuthSource $authSource) => $authSource->getAuthentication())
        ->toArray()
    ;
    $user['AuthSource'] = implode(', ', $authSources);

    $data[] = $user;
}

switch ($fileType) {
    case 'xml':
        Export::arrayToXml($data, $filename, 'Contact', 'Contacts');
        exit;
        break;
    case 'csv':
        Export::arrayToCsv($data, $filename);
        exit;
    case 'xls':
        Export::arrayToXls($data, $filename);
        exit;
        break;
}
