<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CAssignment;

require_once __DIR__.'/../inc/global.inc.php';
$current_course_tool = TOOL_ASSIGNMENT;

api_protect_course_script(true);

// Only who can not do it in Vue yet stays here.
if (!workNeedsLegacyLists() && !workIsForGroupTutor()) {
    $vueWorkId = (int) ($_GET['id'] ?? 0);
    redirectToWorkInVue(match (true) {
        in_array($_GET['action'] ?? '', ['add', 'create_dir'], true) => 'new',
        // The links that changed something carried the assignment too, but went back to the list.
        $vueWorkId > 0 && in_array($_GET['action'] ?? 'list', ['', 'list'], true) => 'submission/'.$vueWorkId,
        default => '',
    });
}

$httpRequest = Container::getRequest();

$courseInfo = api_get_course_info();
$user_id = api_get_user_id();
$sessionId = api_get_session_id();
$groupId = api_get_group_id();
$course = api_get_course_entity();
$session = api_get_session_entity();

// Section (for the tabs)
$this_section = SECTION_COURSES;
$work_id = $httpRequest->query->getInt('id');
$my_folder_data = get_work_data_by_id($work_id);
$repo = Container::getAssignmentRepository();
$assignmentEntity = empty($work_id) ? null : $repo->find($work_id);

// Every id taken from the request below (work, item, move target) is only usable if it is in this course.
$requestCourseId = api_get_course_int_id();
if (!empty($work_id) && !workBelongsToCourse($work_id, $requestCourseId, $sessionId)) {
    api_not_allowed(true);
}
// The data of an assignment is read here with the same access as in work_list.php. The data of a submission is not:
// view.php shows it.
if (null !== $assignmentEntity && 'folder' !== $assignmentEntity->getFiletype()) {
    $my_folder_data = [];
}
if (!empty($my_folder_data)) {
    protectWork($courseInfo, $work_id);
}
// State-changing links (delete, visibility, move) carry this token; created here so that the grids loaded by
// ajax afterwards only read it.
workActionToken();

$curdirpath = '';
$htmlHeadXtra[] = to_javascript_work();
$tool_name = get_lang('Assignments');

$item_id = $httpRequest->query->has('item_id')
    ? $httpRequest->query->getInt('item_id')
    : $httpRequest->request->getInt('item_id');
$origin = api_get_origin();
$action = $httpRequest->query->has('action')
    ? $httpRequest->query->get('action', 'list')
    : $httpRequest->request->get('action', 'list');

$display_upload_form = false;
if ('upload_form' === $action) {
    $display_upload_form = true;
}

if (api_is_in_gradebook()) {
    $interbreadcrumb[] = [
        'url' => api_get_path(WEB_PATH).'gradebook/redirect?view=overview&'.api_get_cidreq(),
        'name' => get_lang('Assessments'),
    ];
}

if (!empty($groupId)) {
    api_protect_course_group(GroupManager::GROUP_TOOL_WORK);
    $group_properties = GroupManager::get_group_properties($groupId);

    $interbreadcrumb[] = [
        'url' => api_get_path(WEB_CODE_PATH).'group/group.php?'.api_get_cidreq(),
        'name' => get_lang('Groups'),
    ];
    $interbreadcrumb[] = [
        'url' => api_get_path(WEB_CODE_PATH).'group/group_space.php?'.api_get_cidreq(),
        'name' => get_lang('Group area').' '.$group_properties['name'],
    ];
    $interbreadcrumb[] = [
        'url' => api_get_path(WEB_CODE_PATH).'work/work.php?'.api_get_cidreq(),
        'name' => get_lang('Assignments'),
    ];
    $url_dir = api_get_path(WEB_CODE_PATH).'work/work.php?&id='.$work_id.'&'.api_get_cidreq();
    if (!empty($my_folder_data)) {
        $interbreadcrumb[] = ['url' => $url_dir, 'name' => $my_folder_data['title']];
    }

    if ('upload_form' == $action) {
        $interbreadcrumb[] = [
            'url' => api_get_path(WEB_CODE_PATH).'work/work.php?'.api_get_cidreq(),
            'name' => get_lang('Upload a document'),
        ];
    }

    if ('create_dir' == $action) {
        $interbreadcrumb[] = [
            'url' => api_get_path(WEB_CODE_PATH).'work/work.php?'.api_get_cidreq(),
            'name' => get_lang('Create assignment'),
        ];
    }
} elseif ('learnpath' !== $origin) {
    if (!empty($_GET['id']) || $display_upload_form || 'create_dir' === $action) {
        $interbreadcrumb[] = [
            'url' => api_get_path(WEB_CODE_PATH).'work/work.php?'.api_get_cidreq(),
            'name' => get_lang('Assignments'),
        ];
    } else {
        $interbreadcrumb[] = ['url' => '#', 'name' => get_lang('Assignments')];
    }

    if (!empty($my_folder_data)) {
        $interbreadcrumb[] = [
            'url' => api_get_path(WEB_CODE_PATH).'work/work.php?id='.$work_id.'&'.api_get_cidreq(),
            'name' => $my_folder_data['title'],
        ];
    }

    if ('upload_form' === $action) {
        $interbreadcrumb[] = ['url' => '#', 'name' => get_lang('Upload a document')];
    }

    if ('create_dir' === $action) {
        $interbreadcrumb[] = ['url' => '#', 'name' => get_lang('Create assignment')];
    }
}

Event::event_access_tool(TOOL_ASSIGNMENT);

$logInfo = [
    'tool' => TOOL_ASSIGNMENT,
    'action' => $action,
];
Event::registerLog($logInfo);

$groupId = api_get_group_id();
$isTutor = false;
if (!empty($groupId)) {
    $isTutor = GroupManager::isTutorOfGroup(
        api_get_user_id(),
        api_get_group_entity()
    );
}

$is_allowed_to_edit = api_is_allowed_to_edit();
$student_can_edit_in_session = api_is_allowed_to_session_edit(false, true);

/*  Display links to upload form and tool options */
if (!in_array($action, ['add', 'create_dir'])) {
    $token = Security::get_token();
}

$currentUrl = api_get_path(WEB_CODE_PATH).'work/work.php?'.api_get_cidreq();
$content = null;

// For teachers
switch ($action) {
    case 'add':
    case 'create_dir':
        if (!($is_allowed_to_edit || $isTutor)) {
            api_not_allowed(true);
        }
        $addUrl = api_get_path(WEB_CODE_PATH).'work/work.php?action=create_dir&'.api_get_cidreq();
        $form = new FormValidator(
            'form1',
            'post',
            $addUrl
        );
        $form->addHeader(get_lang('Create assignment'));
        $form->addElement('hidden', 'action', 'add');
        // Set default values
        $defaults = !empty($_POST) ? $_POST : ['allow_text_assignment' => 2];

        $form = getFormWork($form, $defaults);
        $form->addButtonCreate(get_lang('Validate'));

        if ($form->validate()) {
            $values = $form->getSubmitValues();
            $result = addDir(
                $values,
                $user_id,
                $courseInfo,
                $groupId,
                $sessionId
            );

            if ($result) {
                SkillModel::saveSkills($form, ITEM_TYPE_ASSIGNMENT, $result);

                $message = Display::return_message(get_lang('Directory created'), 'success');
            } else {
                $currentUrl = $addUrl;
                $message = Display::return_message(get_lang('Unable to create the folder.'), 'error');
            }

            Display::addFlash($message);
            header('Location: '.$currentUrl);
            exit;
        } else {
            $content = $form->returnForm();
        }

        break;
    case 'delete_dir':
        if ($is_allowed_to_edit) {
            $deleteId = (int) ($_REQUEST['id'] ?? 0);
            if (!workBelongsToCourse($deleteId, $requestCourseId, $sessionId) || !workActionTokenIsValid('request')) {
                api_not_allowed(true);
            }
            $work_to_delete = get_work_data_by_id($deleteId);
            $result = deleteDirWork($deleteId, $requestCourseId);
            if ($result) {
                $message = Display::return_message(
                    get_lang('Folder deleted').': '.$work_to_delete['title'],
                    'success'
                );
                Display::addFlash($message);
            }
            header('Location: '.$currentUrl);
            exit;
        }

        break;
    case 'move':
        // Move file form request
        if ($is_allowed_to_edit && !empty($item_id)) {
            if (!workBelongsToCourse($item_id, $requestCourseId, $sessionId)) {
                api_not_allowed(true);
            }
            $content = generateMoveForm(
                $item_id,
                $curdirpath,
                $courseInfo,
                $groupId,
                $sessionId
            );
        }

        break;
    case 'move_to':
        /* Move file command */
        if ($is_allowed_to_edit && isset($_REQUEST['move_to_id'])) {
            $moveItemId = (int) ($_REQUEST['item_id'] ?? 0);
            $moveToId = (int) $_REQUEST['move_to_id'];
            $moveCourseId = api_get_course_int_id();

            // Both ends must belong to the current course/session, and a folder cannot go into itself
            // or into one of its own descendants.
            if (!workActionTokenIsValid('request')
                || !workBelongsToCourse($moveItemId, $moveCourseId, $sessionId)
                || !workBelongsToCourse($moveToId, $moveCourseId, $sessionId)
                || workIsSameOrDescendantOf($moveToId, $moveItemId)
            ) {
                api_not_allowed(true);
            }

            /** @var CAssignment $newParent */
            $newParent = $repo->find($moveToId);

            /** @var CAssignment $assignmentEntity */
            $assignmentEntity = $repo->find($moveItemId);
            if (!$newParent instanceof CAssignment || 'folder' !== $newParent->getFiletype()
                || !$assignmentEntity instanceof CAssignment || 'file' !== $assignmentEntity->getFiletype()
                || !workIsInCourseSession($moveItemId, $moveCourseId, $sessionId)
                || !workIsInCourseSession($moveToId, $moveCourseId, $sessionId)
            ) {
                api_not_allowed(true);
            }
            $assignmentEntity->setPublicationParent($newParent);
            $assignmentEntity->setParent($newParent);
            $assignmentEntity->getResourceNode()->setParent($newParent->getResourceNode());
            $repo->update($assignmentEntity);
            /*api_item_property_update(
                $courseInfo,
                'work',
                $_REQUEST['move_to_id'],
                'FolderUpdated',
                $user_id
            );*/

            $message = Display::return_message(get_lang('Element moved'), 'success');

            Display::addFlash($message);
            header('Location: '.$currentUrl);
            exit;
        }

        break;
    case 'visible':
        if (!$is_allowed_to_edit) {
            api_not_allowed();
        }
        if (null === $assignmentEntity || !workActionTokenIsValid('get')) {
            api_not_allowed(true);
        }

        $repo->setVisibilityPublished($assignmentEntity, $course, $session);

        /*api_item_property_update(
            $courseInfo,
            'work',
            $work_id,
            'visible',
            api_get_user_id(),
            null,
            null,
            null,
            null,
            $sessionId
        );*/

        Display::addFlash(
            Display::return_message(
                get_lang('The visibility has been changed.'),
                'confirmation'
            )
        );

        header('Location: '.$currentUrl);
        exit;

        break;
    case 'invisible':
        if (!$is_allowed_to_edit) {
            api_not_allowed();
        }
        if (null === $assignmentEntity || !workActionTokenIsValid('get')) {
            api_not_allowed(true);
        }

        $repo->setVisibilityDraft($assignmentEntity, $course, $session);
        /*
        api_item_property_update(
            $courseInfo,
            'work',
            $work_id,
            'invisible',
            api_get_user_id(),
            null,
            null,
            null,
            null,
            $sessionId
        );*/

        Display::addFlash(
            Display::return_message(
                get_lang('The visibility has been changed.'),
                'confirmation'
            )
        );

        header('Location: '.$currentUrl);
        exit;

        break;
    case 'list':
        /* Display list of assignments */
        if (!empty($my_folder_data['description'])) {
            $content = '<div>'.
                get_lang('Description').':'.Security::remove_XSS($my_folder_data['description'], STUDENT).
                '</div>';
        }

        // Work list
        if (api_is_allowed_to_edit() || api_is_coach()) {
            $content .= '<div class="row">';
            $content .= '<div class="col-md-12">';
            $content .= '<div class="table-responsive">';
            $content .= Display::panel(showTeacherWorkGrid());
            $content .= '</div>';
            $content .= '</div>';
            $content .= '<div id="student-list-work" style="display: none" class="table-responsive">';
            $content .= '<div class="toolbar"><a id="closed-view-list" href="#">
                         <em class="fa fa-times-circle"></em> '.get_lang('Close').'</a></div>';
            $content .= showStudentList($work_id);
            $content .= '</div>';
        } else {
            $content .= Display::panel(showStudentWorkGrid());
        }

        break;
}

Display::display_header(null);
Display::display_introduction_section(TOOL_ASSIGNMENT);

if ('learnpath' === $origin) {
    echo '<div style="height:15px">&nbsp;</div>';
}

displayWorkActionLinks($work_id, $action, $isTutor);
echo $content;

Display::display_footer();
