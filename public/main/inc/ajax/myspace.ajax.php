<?php

/* For licensing terms, see /license.txt */

/**
 * Responses to AJAX calls.
 */
require_once __DIR__.'/../global.inc.php';

$action = $_GET['a'];

// Access restrictions. A general coach may only track the session they coach
// (issue #4981). When a session id is in the request, that id is the only
// grant: coaching the same student in another session must not open this one.
// Actions without a session id (e.g. lp_global_report) use the student-scoped
// Tracking::is_allowed_to_coach_student() check.
$sessionIdForAuth = (int) ($_REQUEST['session_id'] ?? $_REQUEST['id_session'] ?? 0);
$studentIdForAuth = (int) ($_REQUEST['student'] ?? $_REQUEST['user_id'] ?? 0);
$currentUserId = api_get_user_id();

$is_allowedToTrack = api_is_platform_admin(true, true) ||
    api_is_allowed_to_create_course() || api_is_course_tutor();

if (!$is_allowedToTrack) {
    if ($sessionIdForAuth > 0) {
        $is_allowedToTrack = SessionManager::sessionHasGeneralCoach($sessionIdForAuth, $currentUserId);
        if ($is_allowedToTrack && $studentIdForAuth > 0) {
            $is_allowedToTrack = Tracking::is_allowed_to_coach_student($currentUserId, $studentIdForAuth);
        }
    } elseif ($studentIdForAuth > 0) {
        $is_allowedToTrack = Tracking::is_allowed_to_coach_student($currentUserId, $studentIdForAuth);
    }
}

if (!$is_allowedToTrack) {
    exit;
}

// The access details of a course are only for its teachers and for the coaches
// of the requested session.
if (in_array($action, ['access_detail', 'access_detail_by_date'], true) && !api_is_platform_admin(true, true)) {
    $courseInfoForAuth = api_get_course_info($_REQUEST['course'] ?? '');
    $courseIdForAuth = (int) ($courseInfoForAuth['real_id'] ?? 0);
    $sessionIdOfAction = (int) ($_REQUEST['session_id'] ?? 0);

    if (!CourseManager::isCourseTeacher($currentUserId, $courseIdForAuth)
        && !api_is_course_session_coach($currentUserId, $courseIdForAuth, $sessionIdOfAction)
        && !SessionManager::sessionHasGeneralCoach($sessionIdOfAction, $currentUserId)
    ) {
        exit;
    }
}

switch ($action) {
    case 'lp_global_report':
        $userId = (int) $_REQUEST['user_id'];
        if (empty($userId)) {
            exit;
        }
        if (!api_is_platform_admin(true, true)
            && $userId !== (int) api_get_user_id()
            && !Tracking::is_allowed_to_coach_student(api_get_user_id(), $userId)
        ) {
            exit;
        }
        $cacheAvailable = api_get_configuration_value('apc');
        $table = null;
        $variable = 'lp_global_report_'.$userId;
        if ($cacheAvailable) {
            if (apcu_exists($variable)) {
                $table = apcu_fetch($variable);
            }
        }

        if (!empty($table)) {
            echo $table;
            exit;
        }

        $sessionCategoryList = UserManager::get_sessions_by_category($userId, false);
        $total = 0;
        $totalAverage = 0;
        $table = new HTML_Table(['class' => 'table table-hover table-striped data_table']);
        $row = 0;
        $col = 0;
        foreach ($sessionCategoryList as $category) {
            $sessionList = $category['sessions'];
            foreach ($sessionList as $session) {
                $courses = $session['courses'];
                $sessionId = $session['session_id'];
                $sessionEntity = api_get_session_entity($sessionId);
                $session['session_name'];
                $totalCourse = 0;
                $totalSessionAverage = 0;
                foreach ($courses as &$course) {
                    $courseEntity = api_get_course_entity($course['real_id']);
                    $average = Tracking::get_avg_student_progress($userId, $courseEntity, [], $sessionEntity);
                    $totalSessionAverage += $average;
                    $totalCourse++;
                    if (false !== $average) {
                        $average = $average.' %';
                    }
                    $course['average'] = $average;
                }

                $total++;
                $totalSessionAverage = round($totalSessionAverage / count($courses), 2);
                $totalAverage += $totalSessionAverage;

                $row++;
                $table->setCellContents($row, 0, $session['session_name']);
                $table->setCellContents($row, 1, $totalSessionAverage.' %');
                $table->setCellContents($row, 2, '');
                $row++;
                foreach ($courses as &$course) {
                    $table->setCellContents($row, 0, $session['session_name']);
                    $table->setCellContents($row, 1, $course['title']);
                    $table->setCellContents($row, 2, $course['average']);
                    $row++;
                }
            }
        }

        $table->setCellContents(0, 0, get_lang('Global'));
        $table->setCellContents(0, 1, round($totalAverage / $total, 2).' %');
        $result = $table->toHtml();

        if ($cacheAvailable) {
            apcu_store($variable, $result, 60);
        }

        echo $result;

        break;
    case 'access_detail':
        // At this date : 23/02/2017, a minor review can't determine where is used this case 'access_detail'.
        $user_id = (int) $_REQUEST['student'];
        $course_code = Security::remove_XSS($_REQUEST['course']);
        $type = Security::remove_XSS($_REQUEST['type']);
        $range = Security::remove_XSS($_REQUEST['range']);
        $sessionId = isset($_REQUEST['session_id']) ? $_REQUEST['session_id'] : 0;
        $courseInfo = api_get_course_info($course_code);
        // Close the session as we don't need it any further
        session_write_close();

        if (1 == $range) {
            $start_date = Security::remove_XSS($_REQUEST['sd']);
            $end_date = Security::remove_XSS($_REQUEST['ed']);
            $sql_result = MySpace::get_connections_to_course_by_date(
                $user_id,
                $courseInfo,
                $sessionId,
                $start_date,
                $end_date
            );
        } else {
            $sql_result = MySpace::get_connections_to_course(
                $user_id,
                $courseInfo,
                $sessionId
            );
        }
        $foo_print = MySpace::grapher($sql_result, $start_date, $end_date, $type);
        echo $foo_print;

        break;
    case 'access_detail_by_date':
        $export = isset($_REQUEST['export']) ? $_REQUEST['export'] : false;

        $result = ['is_empty' => true];
        $start_date = isset($_REQUEST['startDate']) ? $_REQUEST['startDate'] : '';
        $end_date = isset($_REQUEST['endDate']) ? $_REQUEST['endDate'] : '';
        $user_id = isset($_REQUEST['student']) ? $_REQUEST['student'] : '';
        $course_code = isset($_REQUEST['course']) ? $_REQUEST['course'] : '';
        $type = isset($_REQUEST['type']) ? $_REQUEST['type'] : '';
        $sessionId = isset($_REQUEST['session_id']) ? $_REQUEST['session_id'] : 0;
        $courseInfo = api_get_course_info($course_code);
        // Close the session as we don't need it any further
        session_write_close();

        $connections = MySpace::get_connections_to_course_by_date(
            $user_id,
            $courseInfo,
            $sessionId,
            $start_date,
            $end_date,
            true
        );

        if (is_array($connections) && count($connections) > 0) {
            $result['is_empty'] = false;
            $tableData = [];
            foreach ($connections as $data) {
                $item = [
                    api_get_local_time($data['login']),
                    api_time_to_hms(api_strtotime($data['logout']) - api_strtotime($data['login'])),
                    'true' === api_get_setting('tracking.hide_ip_address') ? '' : ($data['user_ip'] ?? ''),
                ];
                $tableData[] = $item;
            }

            $table = new SortableTableFromArray(
                $tableData,
                0,
                500,
                'stat_table',
                null,
                'stat_table'
            );
            $table->set_header(1, get_lang('Login date'), false);
            $table->set_header(2, get_lang('Duration'), false);
            $table->set_header(3, 'true' === api_get_setting('tracking.hide_ip_address') ? '' : get_lang('IP'), false);
            $result['result'] = $table->return_table();

            if ($export) {
                Export::arrayToXls($table->toArray());
                exit;
            }

            $rst = MySpace::getStats(
                $user_id,
                $courseInfo,
                $sessionId,
                $start_date,
                $end_date
            );

            $totalLabel = get_lang('Total');
            $averageLabel = get_lang('Average');
            $quantityLabel = get_lang('Quantity');

            $totalValue = $rst['total'] ?? '-';
            $averageValue = $rst['avg'] ?? '-';
            $quantityValue = $rst['times'] ?? 0;

            $stats = '
            <dl class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div class="rounded-xl bg-gray-20 p-4">
                    <dt class="text-sm font-medium text-gray-90">'.$totalLabel.'</dt>
                    <dd class="mt-2 text-xl font-semibold text-gray-90">'.$totalValue.'</dd>
                </div>
                <div class="rounded-xl bg-gray-20 p-4">
                    <dt class="text-sm font-medium text-gray-90">'.$averageLabel.'</dt>
                    <dd class="mt-2 text-xl font-semibold text-gray-90">'.$averageValue.'</dd>
                </div>
                <div class="rounded-xl bg-gray-20 p-4">
                    <dt class="text-sm font-medium text-gray-90">'.$quantityLabel.'</dt>
                    <dd class="mt-2 text-xl font-semibold text-gray-90">'.$quantityValue.'</dd>
                </div>
            </dl>';

            $result['stats'] = $stats;
            $result['graph_result'] = MySpace::grapher($connections, $start_date, $end_date, $type);
        } else {
            $emptyMessage = get_lang('No data available');

            $result['result'] = Display::return_message($emptyMessage, 'warning');
            $result['graph_result'] = Display::return_message($emptyMessage, 'warning');
            $result['stats'] = '
            <div class="rounded-xl border border-gray-30 bg-gray-10 px-4 py-3 text-sm text-gray-90">
                '.$emptyMessage.'
            </div>';
        }
        header('Cache-Control: no-cache');
        echo json_encode($result);
        break;
}
exit;
