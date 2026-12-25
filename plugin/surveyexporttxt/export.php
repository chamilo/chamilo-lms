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

$plugin = SurveyExportTxtPlugin::create();
$allowExportIncomplete = 'true' === $plugin->get('export_incomplete');

if ($plugin->get('enabled') !== 'true') {
    api_not_allowed(true);
}

$questionsData = SurveyManager::get_questions($surveyId, $courseId);

// Sort questions by their "sort" field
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

$parts = [];
$indexPart = 0;

$numberOfQuestions = 0;

// Separate questions in introduction and main blocks
foreach ($questionsData as $questionData) {
    if (!in_array($questionData['type'], ['yesno', 'pagebreak', 'multiplechoice'])) {
        continue;
    }

    if ('pagebreak' === $questionData['type']) {
        $indexPart++;

        continue;
    }

    $numberOfQuestions++;

    if (0 === $indexPart) {
        $parts[0][] = $questionData;

        continue;
    }

    $parts[$indexPart][] = $questionData;
}

if (count($parts) < 2) {
    api_not_allowed(
        true,
        Display::return_message(get_lang('NoData'), 'warning')
    );
}

// Process introduction questions to show
foreach ($parts[0] as $key => $introQuestion) {
    $content[] = chr($key + 97).'. '.strip_tags($introQuestion['question']);

    foreach ($introQuestion['answers'] as $answer) {
        $content[] = '>'.strip_tags($answer);
    }
}

$content[] = str_repeat('*', 40);

// Get surveys by users
$sessionCondition = $answersSessionId > 0 ? api_get_session_condition($answersSessionId) : '';
$sql = 'SELECT user, MIN(iid) AS id
        FROM '.Database::get_course_table(TABLE_SURVEY_ANSWER)."
        WHERE c_id = $courseId AND survey_id = $surveyId $sessionCondition
        GROUP BY user
        ORDER BY id ASC";
$surveyAnswers = Database::store_result(Database::query($sql), 'ASSOC');

// Process answers
$i = 1;

foreach ($surveyAnswers as $answer) {
    $userAnswersCount = 0;
    $surveyLine = '';

    // Show answers for introduction questions
    foreach ($parts[0] as $introQuestion) {
        $options = getQuestionOptions(
            $answer['user'],
            $courseId,
            $introQuestion['survey_id'],
            $introQuestion['question_id'],
            $answersSessionId
        );
        $userAnswersCount += count($options);

        foreach ($options as $option) {
            $surveyLine .= '('.str_pad($option['sort'], 2, '0', STR_PAD_LEFT).')';
        }
    }

    $surveyLine .= '","';

    foreach ($parts as $z => $part) {
        if (0 === $z) {
            continue;
        }

        // Show answers for main questions
        foreach ($part as $mainQuestion) {
            $options = getQuestionOptions(
                $answer['user'],
                $courseId,
                $mainQuestion['survey_id'],
                $mainQuestion['question_id'],
                $answersSessionId
            );
            $userAnswersCount += count($options);

            foreach ($options as $option) {
                $surveyLine .= $option['sort'];
            }
        }
    }

    $surveyLine .= '"';

    if (!$allowExportIncomplete && $userAnswersCount < $numberOfQuestions) {
        continue;
    }

    $content[] = '"","'.$surveyLine.',"'.str_pad($i, 4, '0', STR_PAD_LEFT).'"';
    $i++;
}

// Add EOL to lines
$fileContent = array_map(
    function ($line) {
        return html_entity_decode($line).PHP_EOL;
    },
    $content
);

// Generate file
$fileName = api_get_path(SYS_ARCHIVE_PATH).md5($surveyId.time()).'.txt';

file_put_contents($fileName, $fileContent);

DocumentManager::file_send_for_download($fileName, true);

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
