<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Enums\StateIcon;
use Chamilo\CoreBundle\Framework\Container;

/**
 * Responses to AJAX calls.
 */
require_once __DIR__.'/../global.inc.php';

$action = $_REQUEST['a'] ?? null;
$isAllowedToEdit = api_is_allowed_to_edit();
$courseInfo = api_get_course_info();
$courseEntity = api_get_course_entity();
$repo = Container::getStudentPublicationRepository();

switch ($action) {
    case 'show_student_work':
        api_protect_course_script(true);
        // State-changing: the token must be read before the session is closed.
        $tokenIsValid = workActionTokenIsValid('request');
        // Close the session as we don't need it any further
        session_write_close();
        if ($isAllowedToEdit && $tokenIsValid) {
            $itemList = isset($_REQUEST['item_list']) ? $_REQUEST['item_list'] : [];
            $itemList = explode(',', $itemList);
            if (!empty($itemList)) {
                foreach ($itemList as $itemId) {
                    makeVisible($itemId, $courseInfo);
                }
                echo '1';
                exit;
            }
        }
        echo '0';
        break;
    case 'hide_student_work':
        api_protect_course_script(true);
        // State-changing: the token must be read before the session is closed.
        $tokenIsValid = workActionTokenIsValid('request');
        // Close the session as we don't need it any further
        session_write_close();
        if ($isAllowedToEdit && $tokenIsValid) {
            $itemList = isset($_REQUEST['item_list']) ? $_REQUEST['item_list'] : [];
            $itemList = explode(',', $itemList);
            if (!empty($itemList)) {
                foreach ($itemList as $itemId) {
                    makeInvisible($itemId, $courseInfo);
                }
                echo '1';
                exit;
            }
        }
        echo '0';
        break;
    case 'delete_student_work':
        api_protect_course_script(true);
        if ($isAllowedToEdit && workActionTokenIsValid('request')) {
            if (empty($_REQUEST['id'])) {
                return false;
            }
            $itemList = explode(',', $_REQUEST['id']);
            foreach ($itemList as $itemId) {
                // deleteWorkItem() expects the Course entity and scopes the id to it.
                deleteWorkItem($itemId, $courseEntity);
            }
            echo '1';
            exit;
        }
        echo '0';
        break;
    case 'upload_file':
        api_protect_course_script(true);
        $workId = isset($_REQUEST['id']) ? (int) $_REQUEST['id'] : 0;
        $sessionId = api_get_session_id();
        $userId = api_get_user_id();
        $groupId = api_get_group_id();

        // Same access as upload.php: the folder must be one of this course (and session) and visible to the
        // user, who must be a member of the course (not an invitee).
        if (empty($workId)) {
            api_not_allowed(true);
        }
        protectWork($courseInfo, $workId);
        $workInfo = get_work_data_by_id($workId);
        $courseCode = $courseInfo['code'] ?? '';
        if (empty($sessionId)) {
            $isCourseMember = CourseManager::is_user_subscribed_in_course($userId, $courseCode);
        } else {
            $isCourseMember = CourseManager::is_user_subscribed_in_course($userId, $courseCode, true, $sessionId);
        }
        if (!($isCourseMember || api_is_platform_admin()) || api_is_invitee()) {
            api_not_allowed(true);
        }
        // Batch-enabled assignments must use the modern single-submission upload endpoint.
        if ($repo->find($workId)?->getAssignment()?->getAllowMultipleFiles()) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Use the assignment upload page for batch submissions.']);
            exit;
        }

        // Close the session as we don't need it any further
        session_write_close();

        $onlyOnePublication = ('true' === api_get_setting('work.allow_only_one_student_publication_per_user'));
        if ($onlyOnePublication) {
            $count = get_work_count_by_student($userId, $workId);
            if ($count >= 1) {
                exit;
            }
        }

        if (!empty($_FILES)) {
            $files = $_FILES['files'];
            $fileList = [];
            foreach ($files as $name => $array) {
                $counter = 0;
                foreach ($array as $data) {
                    $fileList[$counter][$name] = $data;
                    $counter++;
                }
            }
            $router = Container::getRouter();
            $resultList = [];
            foreach ($fileList as $file) {
                $globalFile = [];
                $globalFile['files'] = $file;

                $values = [
                    'contains_file' => 1,
                    'title' => $file['name'],
                    'description' => '',
                ];

                $studentPublication = processWorkForm(
                    $workInfo,
                    $values,
                    $courseInfo,
                    $sessionId,
                    $groupId,
                    $userId,
                    $file,
                    ('true' === api_get_setting('work.assignment_prevent_duplicate_upload')),
                    false
                );

                $json = [];
                if (null !== $studentPublication) {
                    $url = $repo->getResourceFileDownloadUrl($studentPublication).'?'.api_get_cidreq();
                    $json['name'] = api_htmlentities($studentPublication->getTitle());
                    $json['link'] = Display::url(
                        api_htmlentities($studentPublication->getTitle()),
                        api_htmlentities($url),
                        ['target' => '_blank']
                    );

                    $json['url'] = $url;
                    $json['size'] = '';
                    //$json['type'] = api_htmlentities($result['filetype']);
                    $json['result'] = Display::getMdiIcon(
                        StateIcon::COMPLETE,
                        'ch-tool-icon',
                        null,
                        ICON_SIZE_SMALL,
                        get_lang('Uploaded.')
                    );
                } else {
                    $json['url'] = '';
                    $json['error'] = get_lang('Error');
                }
                $resultList[] = $json;
            }

            echo json_encode(['files' => $resultList]);
        }

        break;
    case 'delete_work':
        api_protect_course_script(true);
        if ($isAllowedToEdit && workActionTokenIsValid('request')) {
            if (empty($_REQUEST['id'])) {
                return false;
            }
            $workList = explode(',', $_REQUEST['id']);
            foreach ($workList as $workId) {
                deleteDirWork($workId);
            }
        }
        break;
    case 'upload_correction_file':
        api_protect_course_script(true);
        // User access same as upload.php
        // Corrections are uploaded by the teachers (and coaches) of the course only.
        if (!api_is_allowed_to_edit(null, true)) {
            api_not_allowed(true);
        }
        $itemId = isset($_GET['item_id']) ? (int) $_GET['item_id'] : 0;
        if (!empty($itemId) && !workIsInCourse($itemId, (int) $courseInfo['real_id'])) {
            api_not_allowed(true);
        }

        $result = [];

        if (!empty($_FILES) && !empty($itemId)) {
            $file = $_FILES['file'];

            $courseInfo = api_get_course_info();
            $workInfo = get_work_data_by_id($itemId);
            $workInfoParent = get_work_data_by_id($workInfo['parent_id'] ?? 0);
            $resultUpload = uploadWork($workInfoParent, $courseEntity, true, $workInfo);
            if (!$resultUpload) {
                echo 'false';
                break;
            }
            $work_table = Database::get_course_table(
                TABLE_STUDENT_PUBLICATION
            );

            if (isset($resultUpload['url']) && !empty($resultUpload['url'])) {
                $title = isset($resultUpload['filename']) && !empty($resultUpload['filename']) ? $resultUpload['filename'] : get_lang('Untitled');
                $url = Database::escape_string($resultUpload['url']);
                $title = Database::escape_string($title);

                $sql = "UPDATE $work_table SET
                            url_correction = '".$url."',
                            title_correction = '".$title."'
                        WHERE iid = $itemId";
                Database::query($sql);

                $result['title'] = $resultUpload['filename'];
                $result['url'] = 'view.php?'.api_get_cidreq().'&id='.$itemId;

                $json = [];
                $json['name'] = Display::url(
                    api_htmlentities($result['title']),
                    api_htmlentities($result['url']),
                    ['target' => '_blank']
                );

                $json['type'] = api_htmlentities($file['type']);
                $json['size'] = \Chamilo\CoreBundle\Helpers\FormatHelper::formatFileSize($file['size']);
            }

            if (isset($result['url'])) {
                $json['result'] = Display::getMdiIcon(
                    StateIcon::COMPLETE,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_TINY,
                    get_lang('Uploaded.')
                );
            } else {
                $json['result'] = Display::getMdiIcon(
                    StateIcon::WARNING,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_TINY,
                    get_lang('Error')
                );
            }

            header('Content-Type: application/json');
            echo json_encode($json);
        }
        break;
    default:
        echo '';
        break;
}
exit;
