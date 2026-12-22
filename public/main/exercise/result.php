<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Enums\ActionIcon;
use ChamiloSession as Session;

/**
 * Shows the exercise results.
 *
 * @author Julio Montoya - Simple exercise result page
 */
require_once __DIR__.'/../inc/global.inc.php';
$current_course_tool = TOOL_QUIZ;

$id = isset($_REQUEST['id']) ? (int) $_GET['id'] : 0; // exe id
$show_headers = isset($_REQUEST['show_headers']) ? (int) $_REQUEST['show_headers'] : null;
$action = isset($_REQUEST['action']) ? $_REQUEST['action'] : '';
$requestedLearnpathId = (int) ($_REQUEST['learnpath_id'] ?? $_REQUEST['lp_id'] ?? 0);
$origin = api_get_origin();
if (empty($origin) && $requestedLearnpathId > 0) {
    $origin = 'learnpath';
}
$is_courseTutor = api_is_course_tutor();

if (in_array($origin, ['learnpath', 'embeddable', 'mobileapp'])) {
    $show_headers = false;
}

$cid = isset($_REQUEST['cid']) ? (int) $_REQUEST['cid'] : null;
$sid = isset($_REQUEST['sid']) ? (int) $_REQUEST['sid'] : null;
// Hack for sid not being picked up by CidReqListener (cid isn't either)
if (!empty($sid)) {
    Session::write('sid', $sid);
}

// A notice for unauthorized people.
api_protect_course_script($show_headers, false, '', $cid);

if (empty($id)) {
    api_not_allowed($show_headers);
}

$is_allowedToEdit = api_is_allowed_to_edit(null, true) || $is_courseTutor;

// Getting results from the exe_id. This variable also contain all the information about the exercise
$track_exercise_info = ExerciseLib::get_exercise_track_exercise_info($id);

// No track info
if (empty($track_exercise_info)) {
    api_not_allowed($show_headers);
}

// The attempt must belong to the course the access checks above were made for (cid may come from the request),
// or a teacher of any course could read the answers of any attempt by its sequential exe_id.
if (!ExerciseLib::attemptBelongsToCourse($id, api_get_course_int_id() ?: (int) $cid)) {
    api_not_allowed($show_headers);
}

$exercise_id = $track_exercise_info['exe_exo_id'];
$student_id = (int) $track_exercise_info['exe_user_id'];
$current_user_id = api_get_user_id();

// Outside of platform admins and the owner of the attempt, it must also belong to the current session.
if (!api_is_platform_admin()
    && $student_id !== (int) $current_user_id
    && !ExerciseLib::attemptBelongsToCourse($id, api_get_course_int_id() ?: (int) $cid, api_get_session_id())
) {
    api_not_allowed($show_headers);
}

// Pass cid manually to avoid context issues with cid not being picked up by CidReqListener
$objExercise = new Exercise($cid);
if (!empty($exercise_id)) {
    $objExercise->read($exercise_id);
}

if (empty($objExercise)) {
    api_not_allowed($show_headers);
}

// Only users can see their own results
if (!$is_allowedToEdit) {
    if ($student_id != $current_user_id) {
        api_not_allowed($show_headers);
    }
}

if (!empty($objExercise->expired_time)) {
    $status          = $track_exercise_info['status'] ?? '';
    $expiredAt       = $track_exercise_info['expired_time_control'] ?? null;
    if ($status === 'incomplete' && !empty($expiredAt)) {
        $timeLeft = api_strtotime($expiredAt, 'UTC') - time();
        if ($timeLeft <= 0) {
            Database::query("
                UPDATE " . Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES) . "
                SET status = 'completed',
                    exe_date = FROM_UNIXTIME(LEAST(UNIX_TIMESTAMP('" . Database::escape_string($expiredAt) . "'), UNIX_TIMESTAMP()))
                WHERE exe_id = " . $id . " AND status = 'incomplete'
            ");
            $track_exercise_info = ExerciseLib::get_exercise_track_exercise_info($id);
        }
    }
}

$allowSignature = false;
if (
    class_exists('ExerciseSignaturePlugin')
    && $student_id === $current_user_id
    && ExerciseSignaturePlugin::exerciseHasSignatureActivated($objExercise)
) {
    // Check if signature exists.
    $signature = ExerciseSignaturePlugin::getSignature($current_user_id, $track_exercise_info);
    if (false === $signature) {
        $allowSignature = true;
    }
}

$htmlHeadXtra[] = '<link rel="stylesheet" href="'.api_get_path(WEB_LIBRARY_JS_PATH).'hotspot/css/hotspot.css">';
$htmlHeadXtra[] = api_get_build_js('legacy_exercise.js');

if ($show_headers) {
    $interbreadcrumb[] = [
        'url' => 'exercise.php?'.api_get_cidreq(),
        'name' => get_lang('Tests'),
    ];
    $interbreadcrumb[] = ['url' => '#', 'name' => get_lang('Result')];
    $this_section = SECTION_COURSES;
} else {
    $htmlHeadXtra[] = '<style>
        body { background: none;}
    </style>';

    if ('mobileapp' === $origin) {
        $actions = '<a href="javascript:window.history.go(-1);">'.
            Display::getMdiIcon(ActionIcon::BACK, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Go back to the questions list')).'</a>';
        echo Display::toolbarAction('toolbar', [$actions]);
    }
}

$message = Session::read('attempt_remaining');
Session::erase('attempt_remaining');

$allowExportPdf = ('true' === api_get_setting('exercise.quiz_results_answers_report'));
ob_start();
$stats = ExerciseLib::displayQuestionListByAttempt(
    $objExercise,
    $id,
    false,
    $message,
    $allowSignature,
    $allowExportPdf,
    'export' === $action
);
$pageContent = ob_get_contents();
ob_end_clean();
switch ($action) {
    case 'export':
        if ($allowExportPdf) {
            $allAnswers = $stats['all_answers_html'];
            @$pdf = new PDF();
            $title = get_lang('Response report');
            $exerciseTitle = $objExercise->get_formated_title();
            $studentInfo = api_get_user_info($student_id);
            $userHeader = $objExercise->showExerciseResultHeader(
                $studentInfo,
                $track_exercise_info,
                false,
                false,
                false
            );
            $filename = get_lang('Test').'_'.$exerciseTitle;
            $pdf->content_to_pdf("
                    <html><body>
                    <h2 style='text-align: center'>$title</h2>
                    $userHeader
                    $allAnswers
                    </body></html>",
                null,
                $filename,
                api_get_course_id(),
                'D',
                false,
                null,
                false,
                true
            );
        } else {
            api_not_allowed(true);
        }
        exit;
}

$lpId = (int) $track_exercise_info['orig_lp_id'];
$lpItemId = (int) $track_exercise_info['orig_lp_item_id'];
$lpViewId = (int) $track_exercise_info['orig_lp_item_view_id'];
if (empty($origin) && $lpId > 0) {
    $origin = 'learnpath';
    $show_headers = false;
}
$pageBottom = '<div class="question-return mb-4">';
$pageBottom .= Display::url(
    get_lang('Back to the attempt list'),
    api_get_path(WEB_CODE_PATH).'exercise/overview.php?'.api_get_cidreq().'&'.http_build_query([
        'exerciseId' => $exercise_id,
        'learnpath_id' => $lpId,
        'learnpath_item_id' => $lpItemId,
        'learnpath_item_view_id' => $lpViewId,
        'origin' => $origin,
    ]),
    ['class' => 'btn btn--primary']
);
$pageBottom .= '</div>';
$pageContent .= $pageBottom;

$template = new Template('', $show_headers, $show_headers);
$template->assign('page_top', '');
$template->assign('page_bottom', '');
$template->assign('page_content', $pageContent);
$template->assign('allow_signature', $allowSignature);
$template->assign('exe_id', $id);
$layout = $template->fetch($template->get_template('exercise/result.tpl'));
$template->assign('content', $layout);
if (in_array($origin, ['learnpath', 'embeddable'], true)) {
    $template->display_blank_template();
} else {
    $template->display_one_col_template();
}
