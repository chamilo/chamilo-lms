<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyAnswer;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;
use ChamiloSession as Session;
use Doctrine\ORM\QueryBuilder;

/**
 * This class offers a series of general utility functions for survey querying and display.
 */
class SurveyUtil
{
    /**
     * This function removes an (or multiple) answer(s) of a user on a question of a survey.
     *
     * @param mixed   The user id or email of the person who fills the survey
     * @param int The survey id
     * @param int The question id
     * @param int The option id
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     *
     * @version January 2007
     */
    public static function remove_answer($user, $survey_id, $question_id, $lpItemId = 0): void
    {
        $sessionId = api_get_session_id();
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->delete(CSurveyAnswer::class, 'a')
            ->where('a.user = :user')
            ->andWhere('a.survey = :survey')
            ->andWhere('a.question = :question')
            ->setParameter('user', (string) $user)
            ->setParameter('survey', (int) $survey_id)
            ->setParameter('question', (int) $question_id)
        ;
        if (!empty($lpItemId)) {
            $qb->andWhere('a.lpItemId = :lpItem')->setParameter('lpItem', (int) $lpItemId);
        }
        if (true === api_get_configuration_value('show_surveys_base_in_sessions')) {
            self::addSessionCondition($qb, 'a.sessionId', $sessionId);
        }

        $qb->getQuery()->execute();
    }

    public static function saveAnswer(
        $user,
        CSurvey $survey,
        CSurveyQuestion $question,
        $optionId,
        $optionValue,
        $otherOption = '',
        $lpItemId = 0
    ): bool {

        // Make the survey anonymous
        if (1 == $survey->getAnonymous()) {
            $surveyUser = Session::read('surveyuser');
            if (empty($surveyUser)) {
                $user = md5($user.microtime().bin2hex(random_bytes(16)));
                Session::write('surveyuser', $user);
            } else {
                $user = Session::read('surveyuser');
            }
        }

        if (!empty($otherOption)) {
            $optionId = $optionId.'@:@'.$otherOption;
        }

        $sessionId = api_get_session_id();
        $answer = new CSurveyAnswer();
        $answer
            ->setUser($user)
            ->setSurvey($survey)
            ->setQuestion($question)
            ->setOptionId($optionId)
            ->setValue((int) $optionValue)
            ->setLpItemId((int) $lpItemId)
            ->setSessionId($sessionId ?: null)
        ;

        $em = Database::getManager();
        $em->persist($answer);
        $em->flush();

        $insertId = $answer->getIid();
        if ($insertId) {
            return true;
        }

        return false;
    }

    /**
     * This functions displays the complete reporting.
     *
     * @param int      $userId
     * @param bool     $addActionBar
     * @param bool     $addFilters
     * @param bool     $addExtraFields
     * @param int|null $sessionId      when given, only answers recorded in this session (0 = base course, no
     *                                 session) are returned -- required whenever the caller has already scoped
     *                                 the surrounding report to one specific session (e.g. a session admin), so
     *                                 this per-user answer table does not itself leak answers the user gave in a
     *                                 different session the caller does not manage
     *
     * @return string
     */
    public static function displayCompleteReport(
        CSurvey $survey,
                $userId = 0,
                $addActionBar = true,
                $addFilters = true,
                $addExtraFields = true,
                $lpItemId = 0,
                ?int $sessionId = null
    ) {
        $em = Container::getEntityManager();

        $surveyId = $survey->getIid();
        if (empty($surveyId)) {
            return '';
        }

        $action = isset($_GET['action']) ? Security::remove_XSS($_GET['action']) : '';
        $content = '';

        // Optional LP header
        if (!empty($lpItemId)) {
            $rs = $em->createQueryBuilder()
                ->select('l.title AS lptitle', 'li.title AS lpititle')
                ->from(CLpItem::class, 'li')
                ->innerJoin('li.lp', 'l')
                ->where('li.iid = :lpItem')
                ->setParameter('lpItem', (int) $lpItemId)
                ->getQuery()
                ->getArrayResult()
            ;
            if (count($rs) > 0) {
                $row = $rs[0];
                $content .= '<div class="sr-container"><div class="sr-card"><div class="sr-card__header">'
                    .get_lang('Learning path')
                    .'</div><div class="sr-card__body"><h3 style="margin:0">'.$row['lptitle'].' : '.$row['lpititle'].'</h3></div></div></div>';
            }
        }

        // Toolbar
        if ($addActionBar) {
            $actions = '<a href="'.self::generateSurveyReportingLink($surveyId).'">'
                .Display::getMdiIcon(ActionIcon::BACK, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Back to').' '.get_lang('Reporting overview'), [], ICON_SIZE_MEDIUM)
                .'</a>';
            $actions .= '<a class="survey_export_link" href="javascript: void(0);" onclick="document.form1a.submit();">'
                .Display::getMdiIcon(ActionIcon::EXPORT_CSV, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('CSV export')).'</a>';
            $actions .= '<a class="survey_export_link" href="javascript: void(0);" onclick="document.form1b.submit();">'
                .Display::getMdiIcon(ActionIcon::EXPORT_SPREADSHEET, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Excel export')).'</a>';
            $actions .= '<a class="survey_export_link" href="javascript: void(0);" onclick="document.form1c.submit();">'
                .Display::getMdiIcon(ActionIcon::EXPORT_ARCHIVE, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Export as compact CSV')).'</a>';

            $content .= Display::toolbarAction('survey', [$actions]);

            // Export forms
            $content .= '<form id="form1a" name="form1a" method="post" action="'.api_get_self().'?action='.$action.'&survey_id='.$surveyId.'&'.api_get_cidreq().'">
            <input type="hidden" name="export_report" value="export_report">
            <input type="hidden" name="export_format" value="csv"></form>';
            $content .= '<form id="form1b" name="form1b" method="post" action="'.api_get_self().'?action='.$action.'&survey_id='.$surveyId.'&'.api_get_cidreq().'">
            <input type="hidden" name="export_report" value="export_report">
            <input type="hidden" name="export_format" value="xls"></form>';
            $content .= '<form id="form1c" name="form1c" method="post" action="'.api_get_self().'?action='.$action.'&survey_id='.$surveyId.'&'.api_get_cidreq().'">
            <input type="hidden" name="export_report" value="export_report">
            <input type="hidden" name="export_format" value="csv-compact"></form>';
        }

        // Open card + form + table
        $content .= '<div class="sr-container"><div class="sr-card"><div class="sr-card__header">'
            .get_lang('Complete report').'</div><div class="sr-card__body">';

        $content .= '<form id="form2" name="form2" method="post" action="'.api_get_self().'?action='.$action.'&survey_id='.$surveyId.'&'.api_get_cidreq().'">';
        $content .= '<table class="table table-bordered table-striped table-hover table-sm data_table sr-table">';

        // Header row (filters + profile attrs)
        $content .= '<tr><th>';
        if ($addFilters) {
            if ((isset($_POST['submit_question_filter']) && $_POST['submit_question_filter']) ||
                (isset($_POST['export_report']) && $_POST['export_report'])
            ) {
                $content .= '<button class="cancel" type="submit" name="reset_question_filter" value="'.get_lang('Reset filter').'">'
                    .get_lang('Reset filter').'</button>';
            }
            $content .= '<button class="save" type="submit" name="submit_question_filter" value="'.get_lang('Filter').'">'
                .get_lang('Filter').'</button>';
            $content .= '</th>';
        }

        $display_extra_user_fields = false;
        if ($addExtraFields) {
            if (!(isset($_POST['submit_question_filter']) && $_POST['submit_question_filter'] ||
                    isset($_POST['export_report']) && $_POST['export_report']) ||
                !empty($_POST['fields_filter'])
            ) {
                $extra_user_fields = UserManager::get_extra_fields(0, 0, 5, 'ASC', false, true);
                $num = count($extra_user_fields);
                if ($num > 0) {
                    $content .= '<th '.($num > 0 ? ' colspan="'.$num.'"' : '').'>';
                    $content .= '<label>';
                    if ($addFilters) {
                        $content .= '<input type="checkbox" name="fields_filter" value="1" checked="checked"/> ';
                    }
                    $content .= get_lang('Profile attributes');
                    $content .= '</label></th>';
                    $display_extra_user_fields = true;
                }
            }
        }

        // Questions headers
        $headerRows = $em->createQueryBuilder()
            ->select(
                'q.iid AS question_id',
                'q.type AS type',
                'q.surveyQuestion AS survey_question',
                'COUNT(o.iid) AS number_of_options'
            )
            ->from(CSurveyQuestion::class, 'q')
            ->leftJoin(CSurveyQuestionOption::class, 'o', 'WITH', 'o.question = q')
            ->where('q.surveyQuestion NOT LIKE :tagMarker')
            ->andWhere('q.survey = :survey')
            ->groupBy('q.iid')
            ->orderBy('q.sort', 'ASC')
            ->setParameter('tagMarker', '%{{%')
            ->setParameter('survey', (int) $surveyId)
            ->getQuery()
            ->getArrayResult()
        ;
        $questions = [];
        foreach ($headerRows as $row) {
            if (!(isset($_POST['submit_question_filter']) && $_POST['submit_question_filter']) ||
                (is_array($_POST['questions_filter']) && in_array($row['question_id'], $_POST['questions_filter']))
            ) {
                if ('pagebreak' !== $row['type']) {
                    $content .= ' <th'.(($row['number_of_options'] > 0 && 'percentage' !== $row['type']) ? ' colspan="'.$row['number_of_options'].'"' : '').'>';
                    $content .= '<label>';
                    if ($addFilters) {
                        $content .= '<input type="checkbox" name="questions_filter[]" value="'.$row['question_id'].'" checked="checked"/>';
                    }
                    $content .= $row['survey_question'];
                    $content .= '</label></th>';
                }
            }
            $questions[$row['question_id']] = $row;
        }
        $content .= '</tr>';

        // Second header row (user + extra fields + options)
        $content .= '<tr><th>&nbsp;</th>';
        if (!(isset($_POST['submit_question_filter']) && $_POST['submit_question_filter'] ||
                isset($_POST['export_report']) && $_POST['export_report']) || !empty($_POST['fields_filter'])
        ) {
            if ($addExtraFields) {
                foreach ($extra_user_fields as $field) {
                    $content .= '<th>'.$field[3].'</th>';
                }
            }
        }

        $optionRows = $em->createQueryBuilder()
            ->select(
                'sq.iid AS question_id',
                'sq.type AS type',
                'sqo.iid AS question_option_id',
                'sqo.optionText AS option_text'
            )
            ->from(CSurveyQuestion::class, 'sq')
            ->leftJoin(CSurveyQuestionOption::class, 'sqo', 'WITH', 'sqo.question = sq')
            ->where('sq.surveyQuestion NOT LIKE :tagMarker')
            ->andWhere('sq.survey = :survey')
            ->orderBy('sq.sort', 'ASC')
            ->addOrderBy('sqo.sort', 'ASC')
            ->setParameter('tagMarker', '%{{%')
            ->setParameter('survey', (int) $surveyId)
            ->getQuery()
            ->getArrayResult()
        ;

        $display_percentage_header = 1;
        $possible_answers = [];
        foreach ($optionRows as $row) {
            if (!(isset($_POST['submit_question_filter']) && $_POST['submit_question_filter']) ||
                (is_array($_POST['questions_filter']) && in_array($row['question_id'], $_POST['questions_filter']))
            ) {
                if ('open' == $row['type'] || 'comment' == $row['type']) {
                    $content .= '<th>&nbsp;-&nbsp;</th>';
                    $possible_answers[$row['question_id']][$row['question_option_id']] = $row['question_option_id'];
                    $display_percentage_header = 1;
                } elseif ('percentage' == $row['type'] && $display_percentage_header) {
                    $content .= '<th>&nbsp;%&nbsp;</th>';
                    $possible_answers[$row['question_id']][$row['question_option_id']] = $row['question_option_id'];
                    $display_percentage_header = 0;
                } elseif ('percentage' == $row['type']) {
                    $possible_answers[$row['question_id']][$row['question_option_id']] = $row['question_option_id'];
                } elseif ('pagebreak' != $row['type'] && 'percentage' != $row['type']) {
                    $content .= '<th>'.$row['option_text'].'</th>';
                    $possible_answers[$row['question_id']][$row['question_option_id']] = $row['question_option_id'];
                    $display_percentage_header = 1;
                }
            }
        }
        $content .= '</tr>';

        // Collect answers grouped by user
        $old_user = '';
        $answers_of_user = [];
        $answerQb = $em->createQueryBuilder()
            ->select(
                'IDENTITY(a.question) AS question_id',
                'a.optionId AS option_id',
                'a.value AS value',
                'a.user AS user'
            )
            ->from(CSurveyAnswer::class, 'a')
            ->where('a.survey = :survey')
            ->orderBy('a.iid', 'ASC')
            ->addOrderBy('a.user', 'ASC')
            ->setParameter('survey', (int) $surveyId)
        ;
        // User filter
        if (!empty($userId)) {
            $answerQb->andWhere('a.user = :user')->setParameter('user', (int) $userId);
        }
        if (true === api_get_configuration_value('show_surveys_base_in_sessions')) {
            self::addSessionCondition($answerQb, 'a.sessionId', api_get_session_id());
        }
        if (null !== $sessionId) {
            if (empty($sessionId)) {
                $answerQb->andWhere('(a.sessionId = :callerSessionId OR a.sessionId IS NULL)');
            } else {
                $answerQb->andWhere('a.sessionId = :callerSessionId');
            }
            $answerQb->setParameter('callerSessionId', $sessionId);
        }
        if (!empty($lpItemId)) {
            $answerQb->andWhere('a.lpItemId = :lpItem')->setParameter('lpItem', (int) $lpItemId);
        }
        $i = 1;
        foreach ($answerQb->getQuery()->getArrayResult() as $row) {
            if ($old_user != $row['user'] && '' != $old_user) {
                $userParam = (0 != $survey->getAnonymous()) ? $i : $old_user;
                if (0 != $survey->getAnonymous()) { $i++; }
                $content .= self::display_complete_report_row(
                    $survey, $possible_answers, $answers_of_user, $userParam, $questions, $display_extra_user_fields
                );
                $answers_of_user = [];
            }
            if (isset($questions[$row['question_id']]) &&
                'open' != $questions[$row['question_id']]['type'] &&
                'comment' != $questions[$row['question_id']]['type']
            ) {
                $answers_of_user[$row['question_id']][$row['option_id']] = $row;
            } else {
                $answers_of_user[$row['question_id']][0] = $row;
            }
            $old_user = $row['user'];
        }

        $userParam = (0 != $survey->getAnonymous()) ? $i : $old_user;
        $content .= self::display_complete_report_row(
            $survey, $possible_answers, $answers_of_user, $userParam, $questions, $display_extra_user_fields
        );

        $content .= '</table></form>';
        $content .= '</div></div></div>'; // close card+container

        return $content;
    }

    /**
     * Return user answers in a row.
     *
     * @return string
     */
    public static function display_complete_report_row(
        CSurvey $survey,
        $possible_options,
        $answers_of_user,
        $user,
        $questions,
        $display_extra_user_fields = false
    ) {
        $user = Security::remove_XSS($user);
        $surveyId = $survey->getIid();

        if (empty($surveyId)) {
            return '';
        }

        $content = '<tr>';
        $url = self::generateSurveyReportingLink($surveyId);
        if (0 == $survey->getAnonymous()) {
            if (0 !== (int) $user) {
                $userInfo = api_get_user_info($user);
                $user_displayed = '-';
                if (!empty($userInfo)) {
                    $user_displayed = $userInfo['complete_name_with_username'];
                }

                $content .= '<th>
                    <a href="'.$url.'&action=userreport&user='.$user.'">'
                        .$user_displayed.'
                    </a>
                    </th>'; // the user column
            } else {
                $content .= '<th>'.$user.'</th>'; // the user column
            }
        } else {
            $content .= '<th>'.get_lang('Anonymous').' '.$user.'</th>';
        }

        if ($display_extra_user_fields) {
            // Show user fields data, if any, for this user
            $user_fields_values = UserManager::get_extra_user_data(
                $user,
                false,
                false,
                false,
                true
            );
            foreach ($user_fields_values as &$value) {
                $content .= '<td align="center">'.$value.'</td>';
            }
        }

        if (is_array($possible_options)) {
            foreach ($possible_options as $question_id => &$possible_option) {
                if ('open' === $questions[$question_id]['type'] || 'comment' === $questions[$question_id]['type']) {
                    $content .= '<td align="center">';
                    if (isset($answers_of_user[$question_id]) && isset($answers_of_user[$question_id]['0'])) {
                        $content .= $answers_of_user[$question_id]['0']['option_id'];
                    }
                    $content .= '</td>';
                } else {
                    foreach ($possible_option as $option_id => $value) {
                        if ('multiplechoiceother' === $questions[$question_id]['type']) {
                            foreach ($answers_of_user[$question_id] as $key => $newValue) {
                                $parts = explode('@:@', (string) $key);
                                if (isset($parts[0])) {
                                    $data = $answers_of_user[$question_id][$key];
                                    unset($answers_of_user[$question_id][$key]);
                                    $newKey = $parts[0];
                                    $answers_of_user[$question_id][$newKey] = $data;
                                }
                            }
                        }
                        if ('percentage' === $questions[$question_id]['type']) {
                            if (!empty($answers_of_user[$question_id][$option_id])) {
                                $content .= "<td align='center'>";
                                $content .= $answers_of_user[$question_id][$option_id]['value'];
                                $content .= "</td>";
                            }
                        } else {
                            $content .= '<td align="center">';
                            if (!empty($answers_of_user[$question_id][$option_id])) {
                                if (0 != $answers_of_user[$question_id][$option_id]['value']) {
                                    $content .= $answers_of_user[$question_id][$option_id]['value'];
                                } else {
                                    $content .= 'v';
                                }
                            }
                        }
                    }
                }
            }
        }

        $content .= '</tr>';

        return $content;
    }

    public static function export_complete_report_xls(CSurvey $survey, $filename, $user_id = 0, $returnFile = false)
    {
        $course_id = api_get_course_int_id();
        $user_id = (int) $user_id;
        $surveyId = $survey->getIid();

        if (empty($course_id) || empty($surveyId)) {
            return false;
        }

        $list = self::buildCompleteReportXlsRows($survey, $user_id);

        if (!$returnFile) {
            Export::arrayToXls($list, $filename);

            return null;
        }

        // The file is written in the archive folder under the given name: keep the name from leaving it.
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename(preg_replace('/\.xlsx$/', '', (string) $filename)));

        return Export::arrayToXls($list, $safeName, true);
    }

    /**
     * Builds the rows of the xls export of the complete report: question line, option line, then one line per
     * user (or per answer run).
     */
    private static function buildCompleteReportXlsRows(CSurvey $survey, int $user_id): array
    {
        $surveyId = $survey->getIid();

        // Show extra fields blank space (enough for extra fields on next line)
        // Show user fields section with a big th colspan that spans over all fields
        $extra_user_fields = UserManager::get_extra_fields(
            0,
            0,
            5,
            'ASC',
            false,
            true
        );
        $list = [];
        $num = count($extra_user_fields);
        for ($i = 0; $i < $num; $i++) {
            $list[0][] = '';
        }

        $display_extra_user_fields = true;

        $em = Container::getEntityManager();

        // First line (questions)
        $questionRows = $em->createQueryBuilder()
            ->select(
                'questions.iid AS question_id',
                'questions.type AS type',
                'questions.surveyQuestion AS survey_question',
                'COUNT(options.iid) AS number_of_options'
            )
            ->from(CSurveyQuestion::class, 'questions')
            ->leftJoin(CSurveyQuestionOption::class, 'options', 'WITH', 'options.question = questions')
            ->where('questions.surveyQuestion NOT LIKE :tagMarker')
            ->andWhere("questions.type <> 'pagebreak'")
            ->andWhere('questions.survey = :survey')
            ->groupBy('questions.iid')
            ->orderBy('questions.sort', 'ASC')
            ->setParameter('tagMarker', '%{{%')
            ->setParameter('survey', (int) $surveyId)
            ->getQuery()
            ->getArrayResult()
        ;
        $line = 1;
        $column = 1;
        foreach ($questionRows as $row) {
            // We show the questions if
            // 1. there is no question filter and the export button has not been clicked
            // 2. there is a quesiton filter but the question is selected for display
            if (!(isset($_POST['submit_question_filter'])) ||
                (isset($_POST['submit_question_filter']) && is_array($_POST['questions_filter']) &&
                in_array($row['question_id'], $_POST['questions_filter']))
            ) {
                // We do not show comment and pagebreak question types
                if ('pagebreak' !== $row['type']) {
                    if (0 == $row['number_of_options'] && ('open' === $row['type'] || 'comment' === $row['type'])) {
                        $list[$line][$column] = api_html_entity_decode(
                            strip_tags($row['survey_question']),
                            ENT_QUOTES
                        );
                        $column++;
                    } else {
                        for ($ii = 0; $ii < $row['number_of_options']; $ii++) {
                            $list[$line][$column] = api_html_entity_decode(
                                strip_tags($row['survey_question']),
                                ENT_QUOTES
                            );
                            $column++;
                        }
                    }
                }
            }
        }

        $line++;
        $column = 1;
        // Show extra field values
        if ($display_extra_user_fields) {
            // Show the fields names for user fields
            foreach ($extra_user_fields as &$field) {
                $list[$line][$column] = api_html_entity_decode(strip_tags($field[3]), ENT_QUOTES);
                $column++;
            }
        }

        // Getting all the questions and options (second line)
        $optionRows = $em->createQueryBuilder()
            ->select(
                'survey_question.iid AS question_id',
                'survey_question.type AS type',
                'survey_question_option.iid AS question_option_id',
                'survey_question_option.optionText AS option_text'
            )
            ->from(CSurveyQuestion::class, 'survey_question')
            ->leftJoin(
                CSurveyQuestionOption::class,
                'survey_question_option',
                'WITH',
                'survey_question_option.question = survey_question'
            )
            ->where('survey_question.surveyQuestion NOT LIKE :tagMarker')
            ->andWhere("survey_question.type <> 'pagebreak'")
            ->andWhere('survey_question.survey = :survey')
            ->orderBy('survey_question.sort', 'ASC')
            ->addOrderBy('survey_question_option.sort', 'ASC')
            ->setParameter('tagMarker', '%{{%')
            ->setParameter('survey', (int) $surveyId)
            ->getQuery()
            ->getArrayResult()
        ;
        $possible_answers = [];
        $possible_answers_type = [];
        foreach ($optionRows as $row) {
            // We show the options if
            // 1. there is no question filter and the export button has not been clicked
            // 2. there is a quesiton filter but the question is selected for display
            if (!isset($_POST['submit_question_filter']) ||
                (isset($_POST['questions_filter']) && is_array($_POST['questions_filter']) &&
                in_array($row['question_id'], $_POST['questions_filter']))
            ) {
                // We do not show comment and pagebreak question types
                if ('pagebreak' !== $row['type']) {
                    $list[$line][$column] = api_html_entity_decode(
                        strip_tags($row['option_text']),
                        ENT_QUOTES
                    );
                    $possible_answers[$row['question_id']][$row['question_option_id']] = $row['question_option_id'];
                    $possible_answers_type[$row['question_id']] = $row['type'];
                    $column++;
                }
            }
        }

        // Getting all the answers of the users
        $line++;
        $column = 0;
        $old_user = '';
        $answers_of_user = [];
        $answerQb = $em->createQueryBuilder()
            ->select(
                'IDENTITY(a.question) AS question_id',
                'a.optionId AS option_id',
                'a.value AS value',
                'a.user AS user'
            )
            ->from(CSurveyAnswer::class, 'a')
            ->where('a.survey = :survey')
            ->orderBy('a.user', 'ASC')
            ->setParameter('survey', (int) $surveyId)
        ;
        if (0 != $user_id) {
            $answerQb->andWhere('a.user = :user')->setParameter('user', (string) $user_id);
        }

        $open_question_iterator = 1;
        foreach ($answerQb->getQuery()->getArrayResult() as $row) {
            if (!isset($possible_answers_type[$row['question_id']])) {
                // The question was left out by the question filter: its answers are not exported.
                continue;
            }
            if ($old_user != $row['user'] && '' != $old_user) {
                $return = self::export_complete_report_row_xls(
                    $survey,
                    $possible_answers,
                    $answers_of_user,
                    $old_user,
                    true
                );
                foreach ($return as $elem) {
                    $list[$line][$column] = $elem;
                    $column++;
                }
                $answers_of_user = [];
                $line++;
                $column = 0;
            }
            if ('open' === $possible_answers_type[$row['question_id']] || 'comment' === $possible_answers_type[$row['question_id']]) {
                $temp_id = 'open'.$open_question_iterator;
                $answers_of_user[$row['question_id']][$temp_id] = $row;
                $open_question_iterator++;
            } else {
                $answers_of_user[$row['question_id']][$row['option_id']] = $row;
            }
            $old_user = $row['user'];
        }

        $return = self::export_complete_report_row_xls(
            $survey,
            $possible_answers,
            $answers_of_user,
            $old_user,
            true
        );

        // this is to display the last user
        if (!empty($return)) {
            foreach ($return as $elem) {
                $list[$line][$column] = $elem;
                $column++;
            }
        }

        return $list;
    }

    /**
     * Add a line to the csv file.
     *
     * @param array Possible answers
     * @param array User's answers
     * @param mixed User ID or user details as string - Used as a string in the result string
     * @param bool Whether to display user fields or not
     *
     * @return array
     */
    public static function export_complete_report_row_xls(
        CSurvey $survey,
        $possible_options,
        $answers_of_user,
        $user,
        $display_extra_user_fields = false
    ) {
        $return = [];
        if (0 == $survey->getAnonymous()) {
            if (0 !== (int) $user) {
                $userInfo = api_get_user_info($user);
                if ($userInfo) {
                    $user_displayed = $userInfo['complete_name_with_username'];
                } else {
                    $user_displayed = '-';
                }
                $return[] = $user_displayed;
            } else {
                $return[] = $user;
            }
        } else {
            $return[] = '-'; // The user column
        }

        if ($display_extra_user_fields) {
            //show user fields data, if any, for this user
            $user_fields_values = UserManager::get_extra_user_data(
                $user,
                false,
                false,
                false,
                true
            );
            foreach ($user_fields_values as $value) {
                $return[] = api_html_entity_decode(strip_tags($value), ENT_QUOTES);
            }
        }

        if (is_array($possible_options)) {
            foreach ($possible_options as $question_id => &$possible_option) {
                if (is_array($possible_option) && count($possible_option) > 0) {
                    foreach ($possible_option as $option_id => &$value) {
                        $my_answers_of_user = $answers_of_user[$question_id] ?? [];
                        $key = array_keys($my_answers_of_user);
                        if (isset($key[0]) && 'open' === substr($key[0], 0, 4)) {
                            $return[] = api_html_entity_decode(
                                strip_tags($answers_of_user[$question_id][$key[0]]['option_id']),
                                ENT_QUOTES
                            );
                        } elseif (!empty($answers_of_user[$question_id][$option_id])) {
                            if (0 != $answers_of_user[$question_id][$option_id]['value']) {
                                $return[] = $answers_of_user[$question_id][$option_id]['value'];
                            } else {
                                $return[] = 'v';
                            }
                        } else {
                            $return[] = '';
                        }
                    }
                }
            }
        }

        return $return;
    }

    /**
     * Check if the hide_survey_edition configurations setting is enabled.
     *
     * @param string $surveyCode
     *
     * @return bool
     */
    public static function checkHideEditionToolsByCode($surveyCode)
    {
        $hideSurveyEdition = api_get_setting('survey.hide_survey_edition', true);

        if (empty($hideSurveyEdition) || 'false' === $hideSurveyEdition) {
            return false;
        }

        if (is_array($hideSurveyEdition)) {
            if ('*' === $hideSurveyEdition['codes']) {
                return true;
            }

            if (in_array($surveyCode, $hideSurveyEdition['codes'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns "yes" when given parameter is one, "no" for any other value.
     *
     * @param int Whether anonymous or not
     *
     * @return string "Yes" or "No" in the current language
     */
    public static function anonymous_filter($anonymous)
    {
        if (1 == $anonymous) {
            return get_lang('Yes');
        }

        return get_lang('No');
    }

    public static function get_number_of_surveys()
    {
        $repo = Container::getSurveyRepository();
        $course = api_get_course_entity();
        $session = api_get_session_entity();
        $qb = $repo->findAllByCourse($course, $session);

        return $repo->getCount($qb);

    }

    /**
     * This function gets all the survey data that is to be displayed in the sortable table.
     *
     * @param int    $from
     * @param int    $number_of_items
     * @param int    $column
     * @param string $direction
     * @param bool   $isDrh
     *
     * @return array
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     * @author Julio Montoya <gugli100@gmail.com>, Beeznest - Adding intvals
     *
     * @version January 2007
     */
    public static function get_survey_data(
        int    $from,
        int    $number_of_items,
        int    $column,
        string $direction,
        bool $isDrh = false
    ): array {
        $repo = Container::getSurveyRepository();
        $course = api_get_course_entity();
        $sessionId = api_get_session_id();
        $session = api_get_session_entity();

        $qb = $repo->findAllByCourse($course, $session);
        /** @var CSurvey[] $surveys */
        $surveys = $qb->getQuery()->getResult();

        $mandatoryAllowed = ('true' === api_get_setting('survey.allow_mandatory_survey'));

        $from = (int) $from;
        $number_of_items = (int) $number_of_items;
        $column = (int) $column;
        if (!in_array(strtolower($direction), ['asc', 'desc'])) {
            $direction = 'asc';
        }

        $efv = new ExtraFieldValue('survey');
        $list = [];

        if ($sessionId > 0) {
            foreach ($surveys as $survey) {
                $surveySession = $survey->getFirstResourceLink()->getSession();
                if ($surveySession && $surveySession->getId() == $sessionId) {
                    $list[] = self::prepare_survey_array($survey, $efv, $mandatoryAllowed, $isDrh);
                }
            }

            $lpRepo = Container::getLpRepository();
            $lpsInSessionQb = $lpRepo->findAllByCourse($course, $session);
            $lpsInSession = $lpsInSessionQb->getQuery()->getResult();

            foreach ($lpsInSession as $lpInSession) {
                $lpInSessionSession = $lpInSession->getFirstResourceLink()->getSession();

                if ($lpInSessionSession && $lpInSessionSession->getId() == $sessionId) {
                    foreach ($lpInSession->getItems() as $sessionItem) {
                        if ($sessionItem->getItemType() === 'survey') {
                            $itemId = (int) $sessionItem->getPath();
                            $survey = $repo->find($itemId);
                            if ($survey && $survey->getFirstResourceLink()->getSession() == null) {
                                $list[] = self::prepare_survey_array($survey, $efv, $mandatoryAllowed, $isDrh, false);
                            }
                        }
                    }
                }
            }
        } else {
            foreach ($surveys as $survey) {
                $list[] = self::prepare_survey_array($survey, $efv, $mandatoryAllowed, $isDrh);
            }
        }

        return $list;
    }


    private static function prepare_survey_array($survey, $efv, $mandatoryAllowed, $isDrh, $canEdit = true) {
        $array = [];
        $surveyId = $survey->getIid();
        $array[0] = $surveyId;
        $type = $survey->getSurveyType();

        $title = Security::remove_XSS($survey->getTitle());
        if (self::checkHideEditionToolsByCode($survey->getCode())) {
            $array[1] = $title;
        } else {
            // Doodle
            if (3 == $type) {
                $array[1] = Display::url($title, self::buildVueSurveyUrl($surveyId, 'meeting'));
            } else {
                $array[1] = Display::url($title, self::buildVueSurveyUrl($surveyId, 'questions'));
            }
        }

        $array[2] = $survey->getCode();
        $array[3] = $survey->getQuestions()->count();
        $array[4] = UserManager::formatUserFullName($survey->getCreator());

        $array[5] = '';
        $from = $survey->getAvailFrom() ? $survey->getAvailFrom()->format('Y-m-d H:i:s') : null;
        if (null !== $from) {
            $array[5] = api_convert_and_format_date(
                $from,
                DATE_TIME_FORMAT_LONG
            );
        }

        $array[6] = '';
        $till = $survey->getAvailTill() ? $survey->getAvailTill()->format('Y-m-d H:i:s') : null;
        if (null !== $till) {
            $array[6] = api_convert_and_format_date(
                $till,
                DATE_TIME_FORMAT_LONG
            );
        }

        $invitationsUrl = self::buildVueSurveyUrl($surveyId, 'invitations');
        $array[7] = Display::url($survey->getAnswered(), $invitationsUrl).' / '.Display::url($survey->getInvited(), $invitationsUrl);

        $array[8] = $survey->getAnonymous();
        if ($mandatoryAllowed) {
            $efvMandatory = $efv->get_values_by_handler_and_field_variable(
                $surveyId,
                'is_mandatory'
            );

            $array[9] = $efvMandatory ? $efvMandatory['value'] : 0;
            $array[10] = $surveyId;
        } else {
            $array[9] = $surveyId;
        }

        if ($isDrh) {
            $array[1] = $title;
            $array[7] = strip_tags($survey->getInvited());
        }

        $array['can_edit'] = $canEdit;

        return $array;
    }

    /**
     * @param string $code      invitation code
     * @param int    $sessionId
     *
     * @return string
     */
    /**
     * Builds the Vue survey reporting URL. the legacy survey/reporting.php page was removed,
     * so every link that used to point at it comes through here instead.
     *
     * $reportType selects the tab SurveyReportingView opens on, and takes the same legacy
     * action names the old page used. There is no comparative report in the Vue view, so
     * that one lands on the overview.
     *
     * @param int         $surveyId
     * @param int|null    $userId
     * @param string|null $reportType legacy action name, or a Vue report key
     *
     * @return string empty when the course has no resource node to build the route from
     */
    public static function generateSurveyReportingLink($surveyId, $userId = null, $reportType = null)
    {
        $course = api_get_course_entity(api_get_course_int_id());
        $nodeId = (int) ($course?->getResourceNode()?->getId() ?? 0);

        if ($nodeId <= 0) {
            return '';
        }

        $reportKeys = [
            'userreport' => 'user',
            'completereport' => 'complete',
            'questionreport' => 'question',
            'user' => 'user',
            'complete' => 'complete',
            'question' => 'question',
        ];

        $params = [
            'cid' => (int) api_get_course_int_id(),
            'sid' => (int) api_get_session_id(),
            'gid' => (int) api_get_group_id(),
        ];

        if (!empty($reportType) && isset($reportKeys[$reportType])) {
            $params['report'] = $reportKeys[$reportType];
        }

        if (!empty($userId)) {
            $params['user'] = $userId;
            $params['report'] = 'user';
        }

        return rtrim(api_get_path(WEB_PATH), '/').\sprintf(
            '/resources/survey/%d/%d/reporting?%s',
            $nodeId,
            (int) $surveyId,
            http_build_query($params)
        );
    }

    /**
     * URL of a page of the Vue Surveys tool for the current course ('questions', 'meeting', 'invitations'...).
     * The legacy pages these links used to open were removed.
     */
    private static function buildVueSurveyUrl(int $surveyId, string $page): string
    {
        $nodeId = (int) (api_get_course_entity(api_get_course_int_id())?->getResourceNode()?->getId() ?? 0);

        return rtrim(api_get_path(WEB_PATH), '/').\sprintf(
            '/resources/survey/%d/%d/%s?%s',
            $nodeId,
            $surveyId,
            $page,
            http_build_query([
                'cid' => (int) api_get_course_int_id(),
                'sid' => (int) api_get_session_id(),
                'gid' => (int) api_get_group_id(),
            ])
        );
    }

    /**
     * Restricts a query to one session the way api_get_session_condition() did: the base course (session 0)
     * also matches rows stored with a NULL session.
     *
     * @param string $field DQL path of the session, e.g. 'a.sessionId' or 'i.session'
     */
    private static function addSessionCondition(QueryBuilder $qb, string $field, int $sessionId): void
    {
        if (empty($sessionId)) {
            $qb->andWhere("($field = :surveySessionId OR $field IS NULL)");
        } else {
            $qb->andWhere("$field = :surveySessionId");
        }
        $qb->setParameter('surveySessionId', $sessionId);
    }
}
