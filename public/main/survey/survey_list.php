<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\ObjectIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CSurvey;
use ChamiloSession as Session;

/**
 * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University: cleanup, refactoring and rewriting large parts of
 *         the code
 * @author Julio Montoya Armas <gugli100@gmail.com>, Chamilo: Personality Test modification and rewriting large parts
 *         of the code
 *
 * @todo use quickforms for the forms
 */
if (!isset($_GET['cid'])) {
    $_GET['cid'] = 'none'; // Prevent sql errors
    $cidReset = true;
}

require_once __DIR__.'/../inc/global.inc.php';
$this_section = SECTION_COURSES;
$current_course_tool = TOOL_SURVEY;
$currentUserId = api_get_user_id();

api_protect_course_script(true);
$action = isset($_REQUEST['action']) ? Security::remove_XSS($_REQUEST['action']) : '';

Event::event_access_tool(TOOL_SURVEY);

$logInfo = [
    'tool' => TOOL_SURVEY,
];
Event::registerLog($logInfo);

/** @todo
 * This has to be moved to a more appropriate place (after the display_header
 * of the code)
 */
$courseInfo = api_get_course_info();
$sessionId = api_get_session_id();
$courseId = api_get_course_int_id();

$isDrhOfCourse = CourseManager::isUserSubscribedInCourseAsDrh(
    $currentUserId,
    $courseInfo
);

if ($isDrhOfCourse) {
    Display::display_header(get_lang('Survey list'));
    Display::display_introduction_section('survey', 'left');
    SurveyUtil::displaySurveyListForDrh();
    Display::display_footer();
    exit;
}

if (!api_is_allowed_to_edit(false, true)) {
    // Coach can see this
    Display::display_header(get_lang('Survey list'));
    Display::display_introduction_section('survey', 'left');
    SurveyUtil::getSurveyList($currentUserId);
    Display::display_footer();
    exit;
}

$extend_rights_for_coachs = api_get_setting('extend_rights_for_coach_on_survey');

Session::erase('answer_count');
Session::erase('answer_list');
$tool_name = get_lang('Survey list');
// Database table definitions
if (isset($_GET['search']) && 'advanced' === $_GET['search']) {
    $interbreadcrumb[] = [
        'url' => api_get_path(WEB_CODE_PATH).'survey/survey_list.php',
        'name' => get_lang('Survey list'),
    ];
    $tool_name = get_lang('Search a survey');
}

$listUrl = api_get_path(WEB_CODE_PATH).'survey/survey_list.php?'.api_get_cidreq();
$surveyId = isset($_GET['survey_id']) ? (int) $_GET['survey_id'] : 0;
$repo = Container::getSurveyRepository();
$survey = null;
if (!empty($surveyId)) {
    /** @var CSurvey $survey */
    $survey = $repo->find($surveyId);
    if (null === $survey || !SurveyManager::surveyBelongsToCurrentCourse($surveyId)) {
        api_not_allowed(true);
    }
}

// Action handling: performing the same action on multiple surveys
if (isset($_POST['action']) && $_POST['action'] && isset($_POST['id']) && is_array($_POST['id'])) {
    if (!api_is_allowed_to_edit()) {
        api_not_allowed(true);
    }
    // The bulk form (SortableTable) posts the session token.
    if (!Security::check_token('post')) {
        api_not_allowed(true);
    }
    Security::clear_token();

    switch ($action) {
        case 'export_by_class':
            $surveyList = [];
            $course_id = api_get_course_int_id();
            $extraFieldValue = new ExtraFieldValue('survey');

            $table_survey_question = Database::get_course_table(TABLE_SURVEY_QUESTION);
            $table_survey_question_option = Database::get_course_table(TABLE_SURVEY_QUESTION_OPTION);
            $table_survey_answer = Database::get_course_table(TABLE_SURVEY_ANSWER);

            foreach ($_POST['id'] as $value) {
                /** @var CSurvey $survey */
                $survey = $repo->find((int) $value);
                if (null === $survey || !SurveyManager::surveyBelongsToCurrentCourse((int) $value)) {
                    continue;
                }
                $surveyId = $survey->getIid();

                $surveyData['title'] = api_html_entity_decode(trim(strip_tags($survey->getTitle())));
                $groupData = $extraFieldValue->get_values_by_handler_and_field_variable(
                    $surveyId,
                    'group_id'
                );
                $groupTitle = '';
                if ($groupData && !empty($groupData['value'])) {
                    $groupInfo = GroupManager::get_group_properties($groupData['value']);
                    if ($groupInfo['name']) {
                        $groupTitle = api_html_entity_decode($groupInfo['name']);
                    }
                }
                $surveyData['group_title'] = $groupTitle;

                $firstUser = '';
                $table = Database::get_course_table(TABLE_SURVEY_INVITATION);
                $sql = "SELECT * FROM $table
                        WHERE
                            answered = 1 AND
                            c_id = $course_id AND
                            session_id = $sessionId AND
                            survey_code = '".Database::escape_string($surveyData['code'])."'
                        ";
                $result = Database::query($sql);
                $usersWithAnswers = [];
                while ($row = Database::fetch_array($result)) {
                    if (isset($usersWithAnswers[$row['user_id']])) {
                        continue;
                    }
                    $userInfo = api_get_user_info($row['user_id']);
                    $usersWithAnswers[$row['user_id']] = $userInfo;
                }

                $sql = "SELECT
			            survey_question.iid question_id,
			            survey_question.survey_id,
			            survey_question.survey_question,
			            survey_question.display,
			            survey_question.max_value,
			            survey_question.sort,
			            survey_question.type,
                        survey_question_option.iid question_option_id,
                        survey_question_option.option_text,
                        survey_question_option.sort as option_sort
					FROM $table_survey_question survey_question
					LEFT JOIN $table_survey_question_option survey_question_option
					ON
					    survey_question.iid = survey_question_option.question_id
					WHERE
					    survey_question NOT LIKE '%{{%' AND
					    survey_question.survey_id = '".$surveyId."'
					ORDER BY survey_question.sort, survey_question_option.sort ASC";
                $result = Database::query($sql);
                $questionsOptions = [];
                while ($row = Database::fetch_assoc($result)) {
                    if ('pagebreak' !== $row['type']) {
                        $questionsOptions[$row['sort']]['question_id'] = $row['question_id'];
                        $questionsOptions[$row['sort']]['survey_id'] = $row['survey_id'];
                        $questionsOptions[$row['sort']]['survey_question'] = $row['survey_question'];
                        $questionsOptions[$row['sort']]['display'] = $row['display'];
                        $questionsOptions[$row['sort']]['type'] = $row['type'];
                        $questionsOptions[$row['sort']]['maximum_score'] = $row['max_value'];
                        $questionsOptions[$row['sort']]['options'][$row['question_option_id']] = $row['option_text'];
                    }
                }

                // No questions.
                if (empty($questionsOptions)) {
                    continue;
                }

                $sql = "SELECT * FROM $table_survey_answer
                        WHERE c_id = $course_id AND survey_id = $surveyId ";
                $userAnswers = [];
                $all_answers = [];
                $result = Database::query($sql);
                while ($answers_of_user = Database::fetch_assoc($result)) {
                    $userAnswers[$answers_of_user['user']][$surveyId][$answers_of_user['question_id']][] = $answers_of_user['option_id'];
                    $all_answers[$answers_of_user['user']][$answers_of_user['question_id']][] = $answers_of_user;
                }

                if (empty($userAnswers)) {
                    continue;
                }
                //echo '<pre>';
                foreach ($questionsOptions as $question) {
                    foreach ($usersWithAnswers as $userData) {
                        $userIdItem = $userData['user_id'];
                        // If the question type is a scoring then we have to format the answers differently
                        switch ($question['type']) {
                            /*case 'score':
                                $finalAnswer = [];
                                if (is_array($question) && is_array($all_answers)) {
                                    foreach ($all_answers[$question['question_id']] as $key => &$answer_array) {
                                        $finalAnswer[$answer_array['option_id']] = $answer_array['value'];
                                    }
                                }
                                break;*/
                            case 'multipleresponse':
                                $finalAnswer = isset($userAnswers[$userIdItem][$surveyId][$question['question_id']]) ? $userAnswers[$userIdItem][$surveyId][$question['question_id']] : '';
                                if (is_array($finalAnswer)) {
                                    $items = [];
                                    foreach ($finalAnswer as $option) {
                                        foreach ($question['options'] as $optionId => $text) {
                                            if ($option == $optionId) {
                                                $items[] = api_html_entity_decode(strip_tags($text));
                                            }
                                        }
                                    }
                                    $finalAnswer = implode(' - ', $items);
                                }
                                break;
                            default:
                                $finalAnswer = '';
                                if (isset($all_answers[$userIdItem][$question['question_id']])) {
                                    $finalAnswer = $all_answers[$userIdItem][$question['question_id']][0]['option_id'];
                                    foreach ($question['options'] as $optionId => $text) {
                                        if ($finalAnswer == $optionId) {
                                            $finalAnswer = api_html_entity_decode(strip_tags($text));
                                            break;
                                        }
                                    }
                                }
                                break;
                        }
                        $userAnswers[$userIdItem][$surveyId][$question['question_id']] = $finalAnswer;
                    }
                }

                $surveyData['user_with_answers'] = $usersWithAnswers;
                $surveyData['user_answers'] = $userAnswers;
                $surveyData['questions'] = SurveyManager::get_questions($surveyId);
                $surveyList[] = $surveyData;
            }

            $userGroup = new UserGroupModel();
            $options = [];
            $options['where'] = [' usergroup.course_id = ? ' => $course_id];
            $classes = $userGroup->getUserGroupInCourse($options, 0);

            @$spreadsheet = new PHPExcel();
            $counter = 0;
            foreach ($classes as $class) {
                $users = $userGroup->getUserListByUserGroup($class['id'], 'u.lastname ASC');
                $page = @$spreadsheet->createSheet($counter);
                @$page->setTitle($class['name']);
                $firstColumn = 3;
                $column = 3;
                $columnQuestion = 3;
                foreach ($surveyList as $survey) {
                    $questions = $survey['questions'];
                    $usersWithAnswers = $survey['user_with_answers'];
                    foreach ($usersWithAnswers as $userAnswer) {
                        $userId = $userAnswer['user_id'];
                        $cell = @$page->setCellValueByColumnAndRow(
                            $column,
                            1,
                            //$survey['title'].$survey['group_title'].' - '.$userAnswer['complete_name']
                            $survey['group_title'].' - '.$userAnswer['complete_name']
                        );
                        $coordinate = $page->getCellByColumnAndRow($column, 1)->getCoordinate();
                        /*if (!empty($coordinate)) {
                            $dimension = $cell->getColumnDimension($coordinate);
                            if ($dimension) {
                                $cell->getColumnDimension($coordinate)->setAutoSize(false);
                                $cell->getColumnDimension($coordinate)->setWidth("120");
                            }
                        }*/
                        //$page->getCellByColumnAndRow($column, 1)->getColumnDimension($coordinate)->setWidth(80);
                        $questionCounter = 0;
                        $firstCoordinate = $coordinate;
                        $lastCoordinate = '';
                        foreach ($questions as $question) {
                            $questionTitle = $question['question'];
                            if (strpos($question['question'], '{{')) {
                                $questionPosition = $column + $questionCounter;
                                $cell = @$page->setCellValueByColumnAndRow(
                                    $questionPosition,
                                    2,
                                    strip_tags($questionTitle),
                                    true
                                );

                                //$coordinate = @$page->getCellByColumnAndRow($questionPosition, 2)->getCoordinate();
                                //$page->getColumnDimension($coordinate);
                                /*$dimension = @$page->getColumnDimension($questionPosition);
                                if ($dimension) {
                                    $dimension->setAutoSize(true);
                                    $dimension->setWidth(200);
                                    //$cell->getColumnDimension($coordinate)->setAutoSize(false);
                                    //$cell->getColumnDimension($coordinate)->setWidth("120");
                                }*/

                                $coordinate = $page->getCellByColumnAndRow($questionPosition, 1)->getCoordinate();
                                $lastCoordinate = $coordinate;
                                $rowStudent = 3;
                                foreach ($users as $user) {
                                    $completeName = $user['firstname'].' '.$user['lastname'];
                                    $questionTitle = str_replace(
                                        '{{student_full_name}}',
                                        $completeName,
                                        $question['question']
                                    );

                                    foreach ($questions as $questionData) {
                                        if (false === strpos($questionData['question'], '{{')) {
                                            if ($questionTitle === $questionData['question']) {
                                                foreach ($survey['user_answers'][$userId][$survey['survey_id']] as $questionId => $answerData) {
                                                    if ($questionData['question_id'] == $questionId) {
                                                        if (is_array($answerData)) {
                                                            $answerData = implode(', ', $answerData);
                                                        }
                                                        @$page->setCellValueByColumnAndRow(
                                                            $questionPosition,
                                                            $rowStudent,
                                                            $answerData,
                                                            true
                                                        );
                                                        break;
                                                    }
                                                }
                                                break;
                                            }
                                        }
                                    }
                                    $rowStudent++;
                                }

                                $questionCounter++;
                                $columnQuestion++;
                            }
                        }
                        $column += $questionCounter;
                        $columnQuestion = $column;

                        if (!empty($lastCoordinate)) {
                            $page->mergeCells($firstCoordinate.':'.$lastCoordinate);
                        }
                    }

                    $questionPerUser = [];
                    foreach ($questions as $question) {
                        if (strpos($question['question'], '{{')) {
                        } else {
                            foreach ($users as $user) {
                                $completeName = $user['firstname'].' '.$user['lastname'];
                                if (strpos($question['question'], $completeName)) {
                                    break;
                                }
                                $questionPerUser[$user['id']][] = $question['question_id'];
                            }
                        }
                    }
                }

                $row = 2;
                foreach ($users as $user) {
                    $userId = $user['id'];
                    $columnUser = 0;
                    @$page->setCellValueByColumnAndRow($columnUser++, $row, $user['lastname']);
                    @$page->setCellValueByColumnAndRow($columnUser++, $row, $user['firstname']);
                    $row++;
                }
                $counter++;
            }
            $spreadsheet->setActiveSheetIndex(0);
            $file = api_get_path(SYS_ARCHIVE_PATH).uniqid('report', true);
            @$writer = new PHPExcel_Writer_Excel2007($spreadsheet);
            @$writer->save($file);

            DocumentManager::file_send_for_download($file, true, get_lang('Report').'.xlsx');
            break;
    }
    $exportList = [];
    foreach ($_POST['id'] as $value) {
        /** @var CSurvey $survey */
        $survey = $repo->find((int) $value);
        if (null === $survey || !SurveyManager::surveyBelongsToCurrentCourse((int) $value)) {
            continue;
        }
        $title = trim(strip_tags($survey->getTitle()));

        switch ($action) {
            case 'export_all':
                $filename = $survey->getCode().'.xlsx';
                $exportList[] = @SurveyUtil::export_complete_report_xls($survey, $filename, 0, true);
                break;
            case 'send_to_tutors':
                $result = SurveyManager::sendToTutors($value);
                if ($result) {
                    Display::addFlash(
                        Display::return_message(
                            get_lang('The invitation has been sent').': '.$title,
                            'confirmation',
                            false
                        )
                    );
                } else {
                    Display::addFlash(
                        Display::return_message(
                            get_lang("The invitation hasn't been sent").': '.$title,
                            'warning',
                            false
                        )
                    );
                }
                break;
            case 'multiplicate':
                $result = SurveyManager::multiplicateQuestions($survey, $courseId);
                if ($result) {
                    Display::addFlash(
                        Display::return_message(
                            sprintf(get_lang('Survey %s multiplied'), $title),
                            'confirmation',
                            false
                        )
                    );
                } else {
                    Display::addFlash(
                        Display::return_message(
                            sprintf(get_lang('Survey %s not multiplied'), $title),
                            'warning',
                            false
                        )
                    );
                }
                break;
            case 'delete':
                if (!SurveyManager::canModifyInContext((int) $surveyId)) {
                    break;
                }
                // if the survey is shared => also delete the shared content
                /*if (is_numeric($surveyData['survey_share'])) {
                    SurveyManager::delete_survey($surveyData['survey_share'], true);
                }*/

                SurveyManager::deleteSurvey($survey);
                Display::addFlash(
                    Display::return_message(get_lang('Surveys deleted').': '.$title, 'confirmation', false)
                );
                break;
        }
    }

    if ('export_all' === $action) {
        $name = get_lang('Surveys').'-'.api_get_course_id().'-'.api_get_local_time().'.zip';
        $zip = api_create_zip($name);
        foreach ($exportList as $file) {
            $zip->addFile($file);
        }
        $zip->finish();
    }

    header('Location: '.$listUrl);
    exit;
}

// These actions change data and are reached through links: they are only valid when sent from a page of this session.
if (in_array($action, ['send_to_tutors', 'multiplicate', 'remove_multiplicate', 'copy_survey', 'delete', 'empty'], true)) {
    if (!api_is_allowed_to_edit() || !Security::check_token('get')) {
        api_not_allowed(true);
    }
    Security::clear_token();
}

if (in_array($action, ['multiplicate', 'remove_multiplicate', 'delete', 'empty'], true)) {
    if (!SurveyManager::canModifyInContext((int) $surveyId)) {
        api_not_allowed(true);
    }
}

switch ($action) {
    case 'send_to_tutors':
        if (!api_is_allowed_to_edit()) {
            api_not_allowed(true);
        }
        $result = SurveyManager::sendToTutors($surveyId);
        if ($result) {
            Display::addFlash(Display::return_message(get_lang('Updated'), 'confirmation', false));
        }

        header('Location: '.$listUrl);
        exit;
        break;
    case 'multiplicate':
        if (!api_is_allowed_to_edit()) {
            api_not_allowed(true);
        }
        if (null !== $survey) {
            SurveyManager::multiplicateQuestions($survey, $courseId);
            Display::addFlash(Display::return_message(get_lang('Updated'), 'confirmation', false));
        }
        header('Location: '.$listUrl);
        exit;
        break;
    case 'remove_multiplicate':
        if (!api_is_allowed_to_edit()) {
            api_not_allowed(true);
        }
        if (null !== $survey) {
            SurveyManager::removeMultiplicateQuestions($survey, $courseId);
            Display::addFlash(Display::return_message(get_lang('Updated'), 'confirmation', false));
        }
        header('Location: '.$listUrl);
        exit;
        break;
    case 'copy_survey':
        if (!empty($surveyId) && api_is_allowed_to_edit()) {
            SurveyManager::copySurvey($surveyId);
            Display::addFlash(Display::return_message(get_lang('Survey copied'), 'confirmation', false));
            header('Location: '.$listUrl);
            exit;
        }
        break;
    case 'delete':
        if (null !== $survey) {
            // Getting the information of the survey (used for when the survey is shared)
            /*$survey_data = SurveyManager::get_survey($surveyId);
            if (api_is_session_general_coach() && $sessionId != $survey_data['session_id']) {
                // The coach can't delete a survey not belonging to his session
                api_not_allowed();
            }*/
            // If the survey is shared => also delete the shared content
            /*if (isset($survey_data['survey_share']) &&
                is_numeric($survey_data['survey_share'])
            ) {
                SurveyManager::delete_survey($survey_data['survey_share'], true);
            }*/

            $return = SurveyManager::deleteSurvey($survey);
            if ($return) {
                Display::addFlash(
                    Display::return_message(get_lang('The survey has been deleted.'), 'confirmation', false)
                );
            } else {
                Display::addFlash(Display::return_message(get_lang('An error occurred.'), 'error', false));
            }
        }

        header('Location: '.$listUrl);
        exit;
        break;
    case 'empty':
        $mysession = api_get_session_id();
        if (0 != $mysession) {
            if (!((api_is_session_general_coach() || api_is_platform_admin()) &&
                api_is_element_in_the_session(TOOL_SURVEY, $surveyId))) {
                // The coach can't empty a survey not belonging to his session
                api_not_allowed();
            }
        } else {
            if (!(api_is_course_admin() || api_is_platform_admin())) {
                api_not_allowed();
            }
        }
        $return = SurveyManager::empty_survey($surveyId);
        if ($return) {
            Display::addFlash(
                Display::return_message(get_lang('Answers to survey successfully deleted'), 'confirmation', false)
            );
        } else {
            Display::addFlash(Display::return_message(get_lang('An error occurred.'), 'error', false));
        }
        header('Location: '.$listUrl);
        exit;
        break;
}

Display::display_header($tool_name, 'Survey');
Display::display_introduction_section('survey', 'left');

// Action handling: searching
if (isset($_GET['search']) && 'advanced' === $_GET['search']) {
    SurveyUtil::display_survey_search_form();
}

$actions = '';
if (!api_is_session_general_coach() || 'true' === $extend_rights_for_coachs) {
    $actions .= '<a
        href="'.api_get_path(WEB_CODE_PATH).'survey/create_new_survey.php?'.api_get_cidreq().'&amp;action=add">'.
        Display::getMdiIcon(ObjectIcon::SURVEY, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Create survey')).'</a> ';
    $url = api_get_path(WEB_CODE_PATH).'survey/create_meeting.php?'.api_get_cidreq();
    $actions .= Display::url(
        Display::getMdiIcon(ObjectIcon::SURVEY_DOODLE, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Create surveyDoodle')),
        $url
    );
}
$actions .= '<a href="'.api_get_self().'?'.api_get_cidreq().'&amp;search=advanced">'.
    Display::getMdiIcon(ActionIcon::SEARCH, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Search')).'</a>';

echo Display::toolbarAction('toolbar', [$actions]);

// Load main content
if (api_is_session_general_coach() && 'false' === $extend_rights_for_coachs) {
    SurveyUtil::display_survey_list_for_coach();
} else {
    SurveyUtil::display_survey_list();
}

Display::display_footer();

/* Bypass functions to make direct use from SortableTable possible */
function get_number_of_surveys()
{
    return SurveyUtil::get_number_of_surveys();
}

function get_survey_data($from, $number_of_items, $column, $direction)
{
    return SurveyUtil::get_survey_data($from, $number_of_items, $column, $direction);
}

function modify_filter($survey_id, $url_params, $row)
{
    return SurveyUtil::modify_filter($survey_id, $url_params, $row);
}

function modify_filter_drh($survey_id)
{
    return SurveyUtil::modify_filter($survey_id, true);
}

function get_number_of_surveys_for_coach()
{
    return SurveyUtil::get_number_of_surveys_for_coach();
}

function get_survey_data_for_coach($from, $number_of_items, $column, $direction)
{
    return SurveyUtil::get_survey_data_for_coach($from, $number_of_items, $column, $direction);
}

function modify_filter_for_coach($survey_id)
{
    return SurveyUtil::modify_filter_for_coach($survey_id);
}

function anonymous_filter($anonymous)
{
    return SurveyUtil::anonymous_filter($anonymous);
}

function get_survey_data_drh($from, $number_of_items, $column, $direction)
{
    return SurveyUtil::get_survey_data($from, $number_of_items, $column, $direction, true);
}
