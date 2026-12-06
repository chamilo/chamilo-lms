<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CAttendance;

require_once __DIR__.'/../inc/global.inc.php';

api_protect_course_script(true);

require_once api_get_path(SYS_CODE_PATH).'gradebook/lib/fe/exportgradebook.php';

$current_course_tool = TOOL_ATTENDANCE;

// current section
$this_section = SECTION_COURSES;

// The attendance tool is the Vue view: this page only serves the HR managers, whom that view does not let in,
// and the logins report, which it does not have.
$actions = [
    'attendance_list',
    'attendance_sheet_list',
    'attendance_sheet_list_no_edit',
    'attendance_sheet_export_to_pdf',
    'attendance_sheet_export_to_xls',
    'calendar_list',
    'calendar_logins',
];

$action = 'attendance_list';
if (isset($_REQUEST['action']) && (in_array($_REQUEST['action'], $actions))) {
    $action = $_REQUEST['action'];
}

$repo = Container::getAttendanceRepository();
$attendanceEntity = null;

// get attendance id
$attendanceId = 0;
if (isset($_GET['attendance_id'])) {
    $attendanceId = (int) ($_GET['attendance_id']);
    /** @var CAttendance $attendanceEntity */
    $attendanceEntity = $repo->find($attendanceId);
}

// instance attendance object for using like library here
$attendance = new Attendance();

$courseIntId = api_get_course_int_id();
$sessionIntId = api_get_session_id();

// An attendance id coming from the request must be an attendance of the current course (and session): the
// attendance tables have no course column, so nothing else prevents reaching the one of another course.
if ($attendanceEntity && !Attendance::attendanceBelongsToCourse($attendanceId, $courseIntId, $sessionIntId)) {
    $attendanceEntity = null;
}

$allowToEdit = api_is_allowed_to_edit(null, true);
$isHrm = api_is_hrm() || CourseManager::isUserSubscribedInCourseAsHrm(api_get_user_id(), api_get_course_info());

if ('calendar_logins' !== $action && ($allowToEdit || !$isHrm)) {
    $vueUrl = api_get_path(WEB_PATH).'resources/attendance/'
        .api_get_course_entity()->getResourceNode()->getId().'/';
    if ($attendanceEntity) {
        $vueUrl .= $attendanceEntity->getIid().('calendar_list' === $action ? '/calendar' : '/sheet-list');
    }
    $vueUrl .= '?'.http_build_query(['cid' => $courseIntId, 'sid' => $sessionIntId, 'gid' => api_get_group_id()]);

    header('Location: '.$vueUrl);
    exit;
}

if (!in_array($action, ['attendance_list', 'calendar_logins'], true)) {
    if (null === $attendanceEntity || !Attendance::canOpenAttendance($attendanceEntity, $allowToEdit, api_is_hrm())) {
        api_not_allowed(true);
    }
}

$htmlHeadXtra[] = '<script>
$(function() {
    $("table th img").click(function() {
        var col_id = this.id;
        var col_split = col_id.split("_");
        var calendar_id = col_split[2];
        var class_img = $(this).attr("class");

        if (class_img == "img_unlock") {
            //lock
            $(".checkbox_head_"+calendar_id).attr("disabled", true);

            $(".row_odd  td.checkboxes_col_"+calendar_id).css({
                "opacity":"1",
                "background-color":"#F9F9F9",
                "border-left":"none",
                "border-right":"none"
            });
            $(".row_even td.checkboxes_col_"+calendar_id).css({
                "opacity":"1","background-color":"#FFF",      "border-left":"none","border-right":"none"
            });
            $(".checkboxes_col_"+calendar_id+" input:checkbox").attr("disabled",true);
            $(this).attr("src","'.Display::returnIconPath('lock-closed.png').'");
            $(this).attr("title","'.get_lang('Unlock date').'");
            $(this).attr("alt","'.get_lang('Unlock date').'");
            $(this).attr("class","img_lock");
            $("#hidden_input_"+calendar_id).attr("value","");
            $("#hidden_input_"+calendar_id).attr("disabled",true);
            return false;
        } else {
            //Unlock
            $(".checkbox_head_"+calendar_id).attr("disabled", false);
            $(".checkbox_head_"+calendar_id).removeAttr("disabled");

            $(".row_odd  td.checkboxes_col_"+calendar_id).css({
                "opacity":"1",
                "background-color":"#dcdcdc",
                "border-left":"1px #bbb solid",
                "border-right":"1px #bbb solid",
                "z-index":"1"
            });
            $(".row_even td.checkboxes_col_"+calendar_id).css({
                "opacity":"1",
                "background-color":"#eee",
                "border-left":"1px #bbb solid",
                "border-right":"1px #bbb solid",
                "z-index":"1"
            });

            $(".checkboxes_col_"+calendar_id+" input:checkbox").attr("disabled",false);
            $(this).attr("src","'.Display::returnIconPath('lock-open.png').'");
            $(this).attr("title","'.get_lang('Lock date').'");
            $(this).attr("alt","'.get_lang('Lock date').'");
            $(this).attr("class","img_unlock");
            $("#hidden_input_"+calendar_id).attr("disabled",false);
            $("#hidden_input_"+calendar_id).attr("value",calendar_id);
            return false;
        }
    });

    $("table th input:checkbox").click(function() {
        var col_id = this.id;
        var col_split = col_id.split("_");
        var calendar_id = col_split[2];

        if (this.checked) {
            $(".checkboxes_col_"+calendar_id+" input:checkbox").prop("checked",true);
            $(".checkboxes_col_"+calendar_id+"").addClass("row_selected");
        } else {
            $(".checkboxes_col_"+calendar_id+" input:checkbox").prop("checked",false);
            $(".checkboxes_col_"+calendar_id+"").removeClass("row_selected");
        }
    });

    $(".attendance-sheet-content .row_odd, .attendance-sheet-content .row_even").mouseover(function() {
        $(".row_odd").css({"background-color":"#F9F9F9"});
        $(".row_even").css({"background-color":"#FFF"});
    });
    $(".attendance-sheet-content .row_odd, .attendance-sheet-content .row_even").mouseout(function() {
        $(".row_odd").css({"background-color":"#F9F9F9"});
        $(".row_even").css({"background-color":"#FFF"});
    });
});

</script>';

$tpl = new Template(get_lang('Attendance'));
$student_param = '';
$student_id = null;
if (api_is_hrm() && isset($_GET['student_id'])) {
    $student_id = (int) ($_GET['student_id']);
    $student_param = '&student_id='.$student_id;
    $student_info = api_get_user_info($student_id);
    $interbreadcrumb[] = [
        'url' => api_get_path(WEB_CODE_PATH).'my_space/myStudents.php?student='.$student_id,
        'name' => $student_info['complete_name'],
    ];
}
if (api_is_in_gradebook()) {
    $interbreadcrumb[] = [
        'url' => api_get_path(WEB_PATH).'gradebook/redirect?view=overview&'.api_get_cidreq(),
        'name' => get_lang('Assessments'),
    ];
}
$interbreadcrumb[] = [
    'url' => 'index.php?'.api_get_cidreq().'&action=attendance_list&'.$student_param,
    'name' => get_lang('Attendances'),
];

if ($attendanceEntity) {
    $interbreadcrumb[] = ['url' => '#', 'name' => $attendanceEntity->getTitle()];
}

if ('calendar_list' === $action) {
    $interbreadcrumb[] = [
        'url' => 'index.php?'.api_get_cidreq().'&action=attendance_sheet_list&attendance_id='.$attendanceId,
        'name' => $attendanceEntity->getTitle(),
    ];
    $interbreadcrumb[] = ['url' => '#', 'name' => get_lang('Attendance calendar')];
}

$content = '';
switch ($action) {
    case 'attendance_list':
        $default_column = isset($default_column) ? $default_column : null;
        $parameters = $parameters ?? [];
        $table = new SortableTable(
            'attendance_list',
            ['Attendance', 'getNumberOfAttendances'],
            ['Attendance', 'getAttendanceData'],
            $default_column
        );
        $table->set_additional_parameters($parameters);
        $table->set_header(0, '', false, ['style' => 'width:20px;']);
        $table->set_header(1, get_lang('Name'), true);
        $table->set_header(2, get_lang('Description'), true);
        $table->set_header(3, get_lang('# attended'), true, ['style' => 'width:90px;']);

        if ($table->get_total_number_of_items() > 0) {
            $content .= $table->return_table();
        }

        break;
    case 'attendance_sheet_list_no_edit':
    case 'attendance_sheet_list':
        $edit = true;
        if ('attendance_sheet_list_no_edit' === $action) {
            $edit = false;
        }
        $content = $attendance->getCalendarSheet($edit, $attendanceEntity, $student_id);
        $tpl->assign('table', $content);
        $content = $tpl->fetch('@ChamiloCore/Attendance/sheet.html.twig');
        break;
    case 'attendance_sheet_export_to_pdf':
        $attendance->attendance_sheet_export_to_pdf(
            $attendanceId,
            $student_id,
            api_get_course_id()
        );

        break;
    case 'attendance_sheet_export_to_xls':
        $attendance->attendance_sheet_export_to_xls(
            $attendanceId,
            $student_id,
            api_get_course_id()
        );

        break;
    case 'calendar_list':
        $attendance_calendar = $attendance->get_attendance_calendar(
            $attendanceId,
            'all',
            null,
            null,
            true
        );

        $actions = '<a href="index.php?'.api_get_cidreq().'&action=attendance_sheet_list&attendance_id='.$attendanceId.'">'.
            Display::getMdiIcon(ActionIcon::BACK, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Attendance sheet')).'</a>';
        $content .= Display::toolbarAction('toolbar', [$actions]);

        $message = '<strong>'.get_lang('Information').'</strong><br />';
        $message .= get_lang('The attendance calendar allows you to register attendance lists (one per real session the students need to attend). Add new attendance lists here.');
        $content .= Display::return_message($message, 'normal', false);

        // Calendar list
        $groupList = GroupManager::get_group_list();
        $groupIdList = ['--'];
        foreach ($groupList as $group) {
            $groupIdList[$group['iid']] = $group['title'];
        }

        $content .= Display::page_subheader(get_lang('Calendar list of attendances'));
        $content .= '<ul class="list-group">';
        if (!empty($attendance_calendar)) {
            foreach ($attendance_calendar as $calendar) {
                $content .= '<li class="list-group-item">';
                $content .= Display::getMdiIcon('calendar-month', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Date & time')).' '.
                    substr(
                        $calendar['date_time'],
                        0,
                        strlen($calendar['date_time']) - 3
                    ).
                    '&nbsp;';

                if (isset($calendar['groups']) && !empty($calendar['groups'])) {
                    foreach ($calendar['groups'] as $group) {
                        $content .= '&nbsp;'.Display::label($groupIdList[$group['group_id']]);
                    }
                }

                $content .= '</li>';
            }
        }
        $content .= '</ul>';

        break;
    case 'calendar_logins':
        if (api_is_course_admin() || api_is_hrm()) {
            $result = $attendance->getAttendanceBaseInLogin(false, true);
            $actions = '<a href="index.php?'.api_get_cidreq().'&action=attendance_list">'.
                Display::getMdiIcon(ActionIcon::BACK, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Attendances')).
                '</a>';
            $content .= Display::toolbarAction('toolbar', [$actions]);
            if (false === $result) {
                $content .= Display::return_message(get_lang('No data available'), 'warning');
            } else {
                $content .= $result['form'];
                $content .= $result['table'];
            }
        }
        break;
}

$tpl->assign('content', $content);
$tpl->display_one_col_template();
