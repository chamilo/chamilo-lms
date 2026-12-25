<?php
/* For licensing terms, see /license.txt */

require_once __DIR__.'/../../main/inc/global.inc.php';

api_protect_course_script(true);
api_protect_teacher_script();

$surveyId = isset($_GET['survey']) ? (int) $_GET['survey'] : 0;
$surveyData = SurveyManager::get_survey($surveyId, 0, api_get_course_id());
$courseId = api_get_course_int_id();

if (empty($surveyData)) {
    api_not_allowed(true);
}

$currentSessionId = api_get_session_id();
$surveySessionId = isset($surveyData['session_id']) ? (int) $surveyData['session_id'] : 0;
$allowBaseInSession = true === api_get_configuration_value('show_surveys_base_in_sessions');
if ($surveySessionId !== $currentSessionId && !($currentSessionId > 0 && 0 === $surveySessionId && $allowBaseInSession)) {
    api_not_allowed(true);
}

// The answers to a base survey filled inside a session belong to that session.
$answersSessionId = 0 === $surveySessionId ? $currentSessionId : 0;

$plugin = SurveyExportCsvPlugin::create();
$allowExportIncomplete = 'true' === $plugin->get('export_incomplete');

if ($plugin->get('enabled') !== 'true') {
    api_not_allowed(true);
}

$questionsData = SurveyManager::get_questions($surveyId, $courseId);
// Sort questions by their "sort" field
$questionsData = array_filter(
    $questionsData,
    function ($questionData) {
        return in_array($questionData['type'], ['yesno', 'multiplechoice', 'open']);
    }
);
$numberOfQuestions = count($questionsData);

usort(
    $questionsData,
    function ($qL, $qR) {
        if ($qL['sort'] == $qR['sort']) {
            return 0;
        }

        return $qL['sort'] < $qR['sort'] ? -1 : 1;
    }
);

$content = [];
$content[] = firstRow($questionsData);

$surveyAnswers = getSurveyAnswers($courseId, $surveyId, $answersSessionId);

// Process answers
$i = 1;
foreach ($surveyAnswers as $answer) {
    $row = otherRow($questionsData, $answer['user'], $courseId, $answersSessionId);

    if (!$allowExportIncomplete && count($row) < $numberOfQuestions) {
        continue;
    }

    array_unshift($row, $i);

    $content[] = $row;
    $i++;
}

// Generate file
$fileName = md5($surveyId.time());

Export::arrayToCsv($content, $fileName, false, "'");

/**
 * Generate the first row for file.
 *
 * @param $questions
 *
 * @return array
 */
function firstRow($questions)
{
    array_pop($questions);
    $positions = array_keys($questions);

    $row = ['DATID'];

    foreach ($positions as $position) {
        $row[] = sprintf("P%02d", $position + 1);
    }

    $row[] = 'DATOBS';

    return $row;
}

/**
 * Get unique answer for surveys by users.
 *
 * @param int $courseId
 * @param int $surveyId
 * @param int $sessionId 0 to not filter by session
 *
 * @return array
 */
function getSurveyAnswers($courseId, $surveyId, $sessionId)
{
    $sessionCondition = $sessionId > 0 ? api_get_session_condition($sessionId) : '';
    $sql = 'SELECT user, MIN(iid) AS id
            FROM '.Database::get_course_table(TABLE_SURVEY_ANSWER).'
            WHERE c_id = '.(int) $courseId.' AND survey_id = '.(int) $surveyId." $sessionCondition
            GROUP BY user
            ORDER BY id ASC";

    return Database::store_result(Database::query($sql), 'ASSOC');
}

/**
 * The session_id column is optional and not mapped by default, so it cannot be used in DQL.
 *
 * @param string $user
 * @param int    $courseId
 * @param int    $surveyId
 * @param int    $questionId
 * @param int    $sessionId  0 to not filter by session
 *
 * @return array
 */
function getQuestionOptions($user, $courseId, $surveyId, $questionId, $sessionId)
{
    $sessionCondition = $sessionId > 0 ? api_get_session_condition($sessionId, true, false, 'sa.session_id') : '';
    $sql = 'SELECT sqo.sort
            FROM '.Database::get_course_table(TABLE_SURVEY_QUESTION_OPTION).' sqo
            INNER JOIN '.Database::get_course_table(TABLE_SURVEY_ANSWER)." sa
            ON (
                sqo.c_id = sa.c_id
                AND sqo.question_id = sa.question_id
                AND sqo.survey_id = sa.survey_id
                AND sqo.iid = sa.option_id
            )
            WHERE
                sa.user = '".Database::escape_string($user)."'
                AND sa.c_id = ".(int) $courseId.'
                AND sa.survey_id = '.(int) $surveyId.'
                AND sa.question_id = '.(int) $questionId."
                $sessionCondition
            LIMIT 1";

    return Database::store_result(Database::query($sql), 'ASSOC');
}

/**
 * @param int    $questionId
 * @param int    $surveyId
 * @param int    $courseId
 * @param string $user
 * @param int    $sessionId  0 to not filter by session
 *
 * @return string|null
 */
function getOpenAnswer($questionId, $surveyId, $courseId, $user, $sessionId)
{
    $sessionCondition = $sessionId > 0 ? api_get_session_condition($sessionId) : '';
    $sql = 'SELECT option_id
            FROM '.Database::get_course_table(TABLE_SURVEY_ANSWER).'
            WHERE
                c_id = '.(int) $courseId.'
                AND survey_id = '.(int) $surveyId.'
                AND question_id = '.(int) $questionId."
                AND user = '".Database::escape_string($user)."'
                $sessionCondition
            LIMIT 1";
    $answer = Database::fetch_assoc(Database::query($sql));

    return $answer ? $answer['option_id'] : null;
}

/**
 * Generate the content rows for file.
 *
 * @param array  $questions
 * @param string $user
 * @param int    $courseId
 * @param int    $sessionId 0 to not filter by session
 *
 * @return array
 */
function otherRow($questions, $user, $courseId, $sessionId)
{
    $row = [];

    foreach ($questions as $question) {
        if ('open' === $question['type']) {
            $answer = getOpenAnswer($question['question_id'], $question['survey_id'], $courseId, $user, $sessionId);

            if (null !== $answer) {
                $row[] = Security::remove_XSS($answer);
            }
        } else {
            $options = getQuestionOptions(
                $user,
                $courseId,
                $question['survey_id'],
                $question['question_id'],
                $sessionId
            );
            $option = end($options);

            if ($option) {
                $value = $option['sort'];
                $row[] = '"'.$value.'"';
            }
        }
    }

    return $row;
}
