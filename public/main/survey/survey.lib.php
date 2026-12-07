<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyAnswer;
use Chamilo\CourseBundle\Entity\CSurveyInvitation;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;

/**
 * Class SurveyManager.
 *
 * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University:
 * cleanup, refactoring and rewriting large parts (if not all) of the code
 * @author Julio Montoya <gugli100@gmail.com>, Personality Test modification
 * and rewriting large parts of the code
 * @author cfasanando
 *
 * @todo move this file to inc/lib
 * @todo use consistent naming for the functions (save vs store for instance)
 */
class SurveyManager
{
    /**
     * @param string $course_code
     * @param int    $session_id
     *
     * @return array
     * @assert ('') === false
     */
    public static function get_surveys($courseCode, int $sessionId = 0)
    {
        $courseId = api_get_course_int_id();
        $repo = Container::getSurveyRepository();
        $course = api_get_course_entity($courseId);
        $session = api_get_session_entity($sessionId);

        $qb = $repo->getResourcesByCourse($course, $session, null, null, true, true);

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * Retrieves all the survey information.
     *
     * @param int $survey_id the id of the survey
     * @param int $shared    this parameter determines if
     *                       we have to get the information of a survey from the central (shared) database or from the
     *                       course database
     * @param string course code optional
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     *
     * @version February 2007
     * @assert ('') === false
     *
     * @return array
     *
     * @todo this is the same function as in create_new_survey.php
     */
    public static function get_survey(
        $survey_id,
        $shared = 0,
        $course_code = '',
        $simple_return = false
    ) {
        $courseInfo = api_get_course_info();
        $survey_id = (int) $survey_id;

        if (empty($courseInfo) || empty($survey_id)) {
            return [];
        }

        $rows = Database::getManager()->createQueryBuilder()
            ->select(
                's.iid AS iid',
                'IDENTITY(s.resourceNode) AS resource_node_id',
                's.code AS code',
                's.title AS title',
                's.subtitle AS subtitle',
                's.lang AS lang',
                's.availFrom AS avail_from',
                's.availTill AS avail_till',
                's.isShared AS is_shared',
                's.template AS template',
                's.intro AS intro',
                's.surveyThanks AS surveythanks',
                's.creationDate AS creation_date',
                's.invited AS invited',
                's.answered AS answered',
                's.inviteMail AS invite_mail',
                's.reminderMail AS reminder_mail',
                's.mailSubject AS mail_subject',
                's.anonymous AS anonymous',
                's.accessCondition AS access_condition',
                's.shuffle AS shuffle',
                's.oneQuestionPerPage AS one_question_per_page',
                's.lft AS lft',
                's.rgt AS rgt',
                's.lvl AS lvl',
                's.surveyType AS survey_type',
                's.showFormProfile AS show_form_profile',
                's.formFields AS form_fields',
                's.visibleResults AS visible_results',
                's.resultsHiddenFromTeacher AS results_hidden_from_teacher',
                's.isMandatory AS is_mandatory',
                's.displayQuestionNumber AS display_question_number',
                's.duration AS duration'
            )
            ->from(CSurvey::class, 's')
            ->where('s.iid = :surveyId')
            ->setParameter('surveyId', $survey_id)
            ->getQuery()
            ->getArrayResult();
        $return = [];

        if ([] !== $rows) {
            $return = $rows[0];
            // The raw table row used to carry strings for dates and 0/1 for booleans: keep that shape.
            foreach (['avail_from', 'avail_till', 'creation_date'] as $dateKey) {
                if ($return[$dateKey] instanceof \DateTimeInterface) {
                    $return[$dateKey] = $return[$dateKey]->format('Y-m-d H:i:s');
                }
            }
            foreach (['shuffle', 'one_question_per_page', 'results_hidden_from_teacher', 'is_mandatory', 'display_question_number'] as $boolKey) {
                $return[$boolKey] = (int) $return[$boolKey];
            }
            if ($simple_return) {
                return $return;
            }
            $return['survey_code']           = $return['code'];
            $return['survey_title']          = $return['title'];
            $return['survey_subtitle']       = $return['subtitle'];
            $return['survey_language']       = $return['lang'];
            $return['start_date']            = $return['avail_from'];
            $return['end_date']              = $return['avail_till'];
            $return['survey_share']          = $return['is_shared'];
            $return['survey_introduction']   = $return['intro'];
            $return['survey_thanks']         = $return['surveythanks'];
            $return['input_name_list']       = $return['input_name_list'] ?? null;
            $return['c_id']                  = $return['c_id'] ?? 0;
            $return['session_id']            = $return['session_id'] ?? 0;
        }

        return $return;
    }

    public static function deleteSurvey(CSurvey $survey)
    {
        $repo = Container::getSurveyRepository();
        $surveyId = $survey->getIid();
        $repo->delete($survey);

        Event::addEvent(
            LOG_SURVEY_DELETED,
            LOG_SURVEY_ID,
            $surveyId,
            null,
            api_get_user_id(),
            api_get_course_int_id(),
            api_get_session_id()
        );

        // Deleting the questions of the survey
        self::delete_all_survey_questions($surveyId, false);

        // Update into item_property (delete)
        /*api_item_property_update(
            $course_info,
            TOOL_SURVEY,
            $survey_id,
            'SurveyDeleted',
            api_get_user_id()
        );*/

        SkillModel::deleteSkillsFromItem($surveyId, ITEM_TYPE_SURVEY);

        return true;
    }

    /**
     * This function retrieves all the information of a question.
     *
     * @param int  $question_id the id of the question
     * @param bool $shared
     *
     * @return array
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     *
     * @version January 2007
     *
     * @todo one sql call should do the trick
     */
    public static function get_question($question_id)
    {
        $em = Database::getManager();
        $course_id = api_get_course_int_id();
        $question_id = (int) $question_id;

        if (empty($question_id)) {
            return [];
        }

        // Getting the information of the question
        $rows = $em->createQueryBuilder()
            ->select(
                'IDENTITY(q.survey) AS survey_id',
                'IDENTITY(q.parent) AS parent_id',
                'IDENTITY(q.parentOption) AS parent_option_id',
                'q.iid AS iid',
                'q.type AS type',
                'q.surveyQuestion AS survey_question',
                'q.display AS display',
                'q.sharedQuestionId AS shared_question_id',
                'q.maxValue AS max_value',
                'q.isMandatory AS is_required'
            )
            ->from(CSurveyQuestion::class, 'q')
            ->where('q.iid = :questionId')
            ->orderBy('q.sort', 'ASC')
            ->setParameter('questionId', $question_id)
            ->getQuery()
            ->getArrayResult();
        $row = $rows[0] ?? false;

        $return['survey_id'] = $row['survey_id'];
        $return['parent_id'] = isset($row['parent_id']) ? $row['parent_id'] : 0;
        $return['parent_option_id'] = isset($row['parent_option_id']) ? $row['parent_option_id'] : 0;
        $return['question_id'] = $row['iid'];
        $return['type'] = $row['type'];
        $return['question'] = $row['survey_question'];
        $return['horizontalvertical'] = $row['display'];
        $return['shared_question_id'] = $row['shared_question_id'];
        $return['maximum_score'] = $row['max_value'];
        $return['is_required'] = isset($row['is_required']) ? (int) $row['is_required'] : null;

        // Getting the information of the question options
        $optionRows = $em->createQueryBuilder()
            ->select('o.iid AS iid', 'o.optionText AS option_text', 'o.value AS value')
            ->from(CSurveyQuestionOption::class, 'o')
            ->where('o.question = :questionId')
            ->orderBy('o.sort', 'ASC')
            ->setParameter('questionId', $question_id)
            ->getQuery()
            ->getArrayResult();
        $counter = 0;
        foreach ($optionRows as $row) {
            /** @todo this should be renamed to options instead of answers */
            $return['answers'][] = $row['option_text'];
            $return['values'][] = $row['value'];
            $return['answer_data'][$counter]['data'] = $row['option_text'];
            $return['answer_data'][$counter]['iid'] = $row['iid'];
            /** @todo this can be done more elegantly (used in reporting) */
            $return['answersid'][] = $row['iid'];
            $counter++;
        }

        return $return;
    }

    /**
     * This function gets all the question of any given survey.
     *
     * @param int $surveyId the id of the survey
     * @param int $courseId
     *
     * @return array containing all the questions of the survey
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     *
     * @version February 2007
     *
     * @todo one sql call should do the trick
     */
    public static function get_questions($surveyId, $courseId = 0)
    {
        $em = Database::getManager();

        $courseId = (int) $courseId;
        $surveyId = (int) $surveyId;

        // Getting the information of the question
        $questionRows = $em->createQueryBuilder()
            ->select(
                'q.iid AS iid',
                'q.type AS type',
                'q.surveyQuestion AS survey_question',
                'q.display AS display',
                'q.maxValue AS max_value',
                'q.sort AS sort',
                'q.surveyQuestionComment AS survey_question_comment'
            )
            ->from(CSurveyQuestion::class, 'q')
            ->where('q.survey = :surveyId')
            ->setParameter('surveyId', $surveyId)
            ->getQuery()
            ->getArrayResult();
        $questions = [];
        foreach ($questionRows as $row) {
            $questionId = $row['iid'];
            $questions[$questionId]['survey_id'] = $surveyId;
            $questions[$questionId]['question_id'] = $questionId;
            $questions[$questionId]['type'] = $row['type'];
            $questions[$questionId]['question'] = $row['survey_question'];
            $questions[$questionId]['horizontalvertical'] = $row['display'];
            $questions[$questionId]['maximum_score'] = $row['max_value'];
            $questions[$questionId]['sort'] = $row['sort'];
            $questions[$questionId]['survey_question_comment'] = $row['survey_question_comment'];

            // Getting the information of the question options
            $optionRows = $em->createQueryBuilder()
                ->select('o.optionText AS option_text')
                ->from(CSurveyQuestionOption::class, 'o')
                ->where('o.survey = :surveyId')
                ->andWhere('o.question = :questionId')
                ->setParameter('surveyId', $surveyId)
                ->setParameter('questionId', (int) $questionId)
                ->getQuery()
                ->getArrayResult();
            foreach ($optionRows as $rowOption) {
                $questions[$questionId]['answers'][] = $rowOption['option_text'];
            }
        }

        return $questions;
    }

    /**
     * This function deletes all the questions of a given survey
     * This function is normally only called when a survey is deleted.
     *
     * @param int $survey_id the id of the survey that has to be deleted
     *
     * @return bool
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     *
     * @version January 2007
     */
    public static function delete_all_survey_questions($survey_id, $shared = false)
    {
        $course_id = api_get_course_int_id();
        $survey_id = (int) $survey_id;


        // Deleting all the options of the questions of the survey
        //self::delete_all_survey_questions_options($survey_id, $shared);

        // Deleting all the answers on this survey
        //self::delete_all_survey_answers($survey_id);

        return true;
    }

    /**
     * This function deletes all the options of the questions of a given survey
     * This function is normally only called when a survey is deleted.
     *
     * @param int $survey_id the id of the survey that has to be deleted
     *
     * @return true
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     *
     * @version January 2007
     */
    public static function delete_all_survey_questions_options($survey_id, $shared = false)
    {
        // Deleting the options of the survey questions
        Database::getManager()->createQueryBuilder()
            ->delete(CSurveyQuestionOption::class, 'o')
            ->where('o.survey = :surveyId')
            ->setParameter('surveyId', (int) $survey_id)
            ->getQuery()
            ->execute();

        return true;
    }

    /**
     * SURVEY ANSWERS FUNCTIONS.
     */

    /**
     * This function deletes all the answers anyone has given on this survey
     * This function is normally only called when a survey is deleted.
     *
     * @param $survey_id the id of the survey that has to be deleted
     *
     * @return true
     *
     * @todo write the function
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     *
     * @version January 2007,december 2008
     */
    public static function delete_all_survey_answers($survey_id)
    {
        $survey_id = (int) $survey_id;
        Database::getManager()->createQueryBuilder()
            ->delete(CSurveyAnswer::class, 'a')
            ->where('a.survey = :surveyId')
            ->setParameter('surveyId', $survey_id)
            ->getQuery()
            ->execute();

        return true;
    }

    /**
     * This function gets all the persons who have filled the survey.
     *
     * @param int $survey_id
     *
     * @return array
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     *
     * @version February 2007
     */
    public static function get_people_who_filled_survey(
        $survey_id,
        $all_user_info = false,
        $course_id = null
    ) {
        $em = Database::getManager();

        // Variable initialisation
        $return = [];

        if (empty($course_id)) {
            $course_id = api_get_course_int_id();
        } else {
            $course_id = (int) $course_id;
        }

        $survey_id = (int) $survey_id;

        if ($all_user_info) {
            $qb = $em->createQueryBuilder()
                ->select(
                    'DISTINCT a.user AS invited_user',
                    'u.firstname AS firstname',
                    'u.lastname AS lastname',
                    'u.id AS user_id'
                )
                ->from(CSurveyAnswer::class, 'a')
                ->leftJoin(User::class, 'u', 'WITH', 'a.user = u.id')
                ->where('a.survey = :surveyId')
                ->setParameter('surveyId', $survey_id);
            if (api_sort_by_first_name()) {
                $qb->orderBy('u.firstname')->addOrderBy('u.lastname');
            } else {
                $qb->orderBy('u.lastname')->addOrderBy('u.firstname');
            }
        } elseif ('true' === api_get_setting('survey.survey_anonymous_show_answered')) {
            $qb = $em->createQueryBuilder()
                ->select('IDENTITY(i.user) AS user')
                ->from(CSurveyInvitation::class, 'i')
                ->where('i.answered = 1')
                ->andWhere('i.survey = :surveyId')
                ->setParameter('surveyId', $survey_id);
        } else {
            $qb = $em->createQueryBuilder()
                ->select('DISTINCT a.user AS user')
                ->from(CSurveyAnswer::class, 'a')
                ->where('a.survey = :surveyId')
                ->setParameter('surveyId', $survey_id);
        }

        foreach ($qb->getQuery()->getArrayResult() as $row) {
            if ($all_user_info) {
                $userInfo = api_get_user_info($row['user_id']);
                $row['user_info'] = $userInfo;
                $return[] = $row;
            } else {
                $return[] = $row['user'];
            }
        }

        return $return;
    }

    /**
     * @param array $userInfo
     * @param int   $answered (1 = answered 0 = not answered)
     *
     * @return string
     */
    public static function surveyReport($userInfo, $answered = 0)
    {
        $userId = isset($userInfo['user_id']) ? (int) $userInfo['user_id'] : 0;
        $answered = (int) $answered;

        if (empty($userId)) {
            return '';
        }

        $em = Database::getManager();
        $repo = $em->getRepository(CSurveyInvitation::class);
        $repoSurvey = $em->getRepository(CSurvey::class);
        $invitations = $repo->findBy([
            'user'     => api_get_user_entity($userId),
            'answered' => $answered ? 1 : 0,
        ]);
        $content = '';

        if (empty($answered)) {
            $content .= Display::page_subheader(get_lang('Unanswered'));
        } else {
            $content .= Display::page_subheader(get_lang('Answered'));
        }

        if (!empty($invitations)) {
            $table = new HTML_Table(['class' => 'table']);
            $table->setHeaderContents(0, 0, get_lang('Survey name'));
            $table->setHeaderContents(0, 1, get_lang('Course'));

            if (empty($answered)) {
                $table->setHeaderContents(0, 2, get_lang('Survey').' - '.get_lang('End Date'));
            }

            // Not answered
            /** @var CSurveyInvitation $invitation */
            $row = 1;
            foreach ($invitations as $invitation) {
                $course = $invitation->getCourse();
                $courseId = $course->getId();
                $courseCode = $course->getCode();
                $sessionId = $invitation->getSession() ? $invitation->getSession()->getId() : 0;

                if (!empty($answered)) {
                    // check if user is subscribed to the course/session
                    if (empty($sessionId)) {
                        $subscribe = CourseManager::is_user_subscribed_in_course($userId, $courseCode);
                    } else {
                        $subscribe = CourseManager::is_user_subscribed_in_course(
                            $userId,
                            $courseCode,
                            true,
                            $sessionId
                        );
                    }

                    // User is not subscribe skip!
                    if (empty($subscribe)) {
                        continue;
                    }
                }

                $survey = $invitation->getSurvey();
                if (null === $survey) {
                    continue;
                }

                $url = rtrim(api_get_path(WEB_PATH), '/').\sprintf(
                    '/resources/survey/%d/%d/reporting?%s',
                    (int) ($course->getResourceNode()?->getId() ?? 0),
                    (int) $survey->getIid(),
                    http_build_query(['cid' => $courseId, 'sid' => $sessionId, 'gid' => 0])
                );
                $title = $survey->getTitle();
                $title = Display::url($title, $url);
                $courseTitle = $course->getTitle();
                if (!empty($sessionId)) {
                    $courseTitle .= ' ('.$invitation->getSession()->getTitle().')';
                }

                $surveyData = self::get_survey($survey->getIid(), 0, $courseCode);
                $table->setCellContents($row, 0, $title);
                $table->setCellContents($row, 1, $courseTitle);

                if (empty($answered)) {
                    $table->setHeaderContents(
                        $row,
                        2,
                        api_get_local_time(
                            $survey->getAvailTill(),
                            null,
                            null,
                            true,
                            false
                        )
                    );
                }

                if (!empty($answered) && 0 == $survey->getAnonymous()) {
                    $answers = SurveyUtil::displayCompleteReport(
                        $survey,
                        $userId,
                        false,
                        false,
                        false
                    );
                    $table->setCellContents(++$row, 0, $answers);
                    $table->setCellContents(++$row, 1, '');
                }

                $row++;
            }
            $content .= $table->toHtml();
        } else {
            $content .= Display::return_message(get_lang('No data available'));
        }

        return $content;
    }

    /**
     * Tells whether a survey is published in the given course (and session when given). c_survey has no course
     * column: its course is the resource link of its node. Every page taking a survey id from the request must
     * call this before reading or writing through the helpers, which do not scope by course.
     * Content of the base course is visible inside a session.
     */
    public static function surveyBelongsToCourse(int $surveyId, int $courseId, ?int $sessionId = null): bool
    {
        if ($surveyId <= 0 || $courseId <= 0) {
            return false;
        }

        $sessionId = (int) $sessionId;
        $sessionCondition = $sessionId > 0
            ? 'AND (link.session_id IS NULL OR link.session_id = :sid)'
            : 'AND (link.session_id IS NULL OR link.session_id = 0)';
        $params = ['sid_survey' => $surveyId, 'cid' => $courseId];
        if ($sessionId > 0) {
            $params['sid'] = $sessionId;
        }

        $found = Database::getManager()->getConnection()->fetchOne(
            'SELECT s.iid
             FROM c_survey s
             INNER JOIN resource_link link ON link.resource_node_id = s.resource_node_id
             WHERE s.iid = :sid_survey AND link.c_id = :cid '.$sessionCondition.'
             LIMIT 1',
            $params
        );

        return false !== $found;
    }

    /**
     * Same as surveyBelongsToCourse() for the course and session of the current request.
     */
    public static function surveyBelongsToCurrentCourse(int $surveyId): bool
    {
        return self::surveyBelongsToCourse($surveyId, (int) api_get_course_int_id(), (int) api_get_session_id());
    }

    /**
     * Tells whether a question belongs to the given survey.
     */
    public static function surveyQuestionBelongsToSurvey(int $questionId, int $surveyId): bool
    {
        if ($questionId <= 0 || $surveyId <= 0) {
            return false;
        }

        $found = Database::getManager()->getConnection()->fetchOne(
            'SELECT iid FROM c_survey_question WHERE iid = ? AND survey_id = ?',
            [$questionId, $surveyId]
        );

        return false !== $found;
    }

    /**
     * Tells whether a user holds an invitation to the given survey in the given course: answering a survey is
     * only open to those invited (anonymous links work through their invitation code, not through this).
     */
    public static function userIsInvitedToSurvey(int $userId, int $surveyId, int $courseId): bool
    {
        if ($userId <= 0 || $surveyId <= 0 || $courseId <= 0) {
            return false;
        }

        return false !== Database::getManager()->getConnection()->fetchOne(
            'SELECT iid FROM c_survey_invitation WHERE user_id = ? AND survey_id = ? AND c_id = ? LIMIT 1',
            [$userId, $surveyId, $courseId]
        );
    }
}
