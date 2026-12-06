<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Session as SessionEntity;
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
     * @param $code
     *
     * @return string
     */
    public static function generate_unique_code(string $code, ?int $surveyId = null)
    {
        if (empty($code)) {
            return false;
        }
        $num = 0;
        $new_code = $code;
        while (true) {
            $qb = Database::getManager()->createQueryBuilder()
                ->select('s.iid')
                ->from(CSurvey::class, 's')
                ->where('s.code = :code')
                ->setParameter('code', $new_code);
            if (isset($surveyId)) {
                $qb->andWhere('s.iid = :surveyId')->setParameter('surveyId', (int) $surveyId);
            }

            if ([] !== $qb->getQuery()->getArrayResult()) {
                $num++;
                $new_code = $code.$num;
            } else {
                break;
            }
        }

        return $new_code;
    }

    /**
     * Deletes all survey invitations of a user.
     *
     * @param int $user_id
     *
     * @return bool
     * @assert ('') === false
     */
    public static function delete_all_survey_invitations_by_user($user_id)
    {
        $user_id = (int) $user_id;
        if (empty($user_id)) {
            return false;
        }
        $em = Database::getManager();

        $rows = $em->createQueryBuilder()
            ->select('i.iid AS iid', 'IDENTITY(i.survey) AS survey_id')
            ->from(CSurveyInvitation::class, 'i')
            ->where('IDENTITY(i.user) = :userId')
            ->andWhere('IDENTITY(i.course) <> 0')
            ->setParameter('userId', $user_id)
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $em->createQueryBuilder()
                ->delete(CSurveyInvitation::class, 'i')
                ->where('i.iid = :iid')
                ->andWhere('IDENTITY(i.course) <> 0')
                ->setParameter('iid', (int) $row['iid'])
                ->getQuery()
                ->execute();
            $em->createQueryBuilder()
                ->update(CSurvey::class, 's')
                ->set('s.invited', 's.invited - 1')
                ->where('s.iid = :surveyId')
                ->setParameter('surveyId', (int) $row['survey_id'])
                ->getQuery()
                ->execute();
        }
    }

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
                'IDENTITY(s.surveyParent) AS parent_id',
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
                's.surveyVersion AS survey_version',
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

    /**
     * @param string $code
     *
     * @return string
     */
    public static function generateSurveyCode($code)
    {
        return strtolower(CourseManager::generate_course_code($code));
    }

    /**
     * This function stores a survey in the database.
     *
     * @param array $values
     *
     * @return array $return the type of return message that has to be displayed and the message in it
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     *
     * @version February 2007
     */
    public static function store_survey($values)
    {
        $return = ['id' => 0];
        $session_id = api_get_session_id();
        $em = Database::getManager();
        $shared_survey_id = 0;
        $displayQuestionNumber = isset($values['display_question_number']);
        $repo = Container::getSurveyRepository();

        if (empty($values['survey_id'])) {
            $normalizedCode = self::generateSurveyCode($values['survey_code'] ?? '');
            $lang = $values['survey_language'] ?? api_get_language_isocode();

            $rs = $em->createQueryBuilder()
                ->select('s.iid')
                ->from(CSurvey::class, 's')
                ->where('s.code = :code')
                ->andWhere('s.lang = :lang')
                ->setParameter('code', $normalizedCode)
                ->setParameter('lang', $lang)
                ->getQuery()
                ->getArrayResult();
            if ([] !== $rs) {
                Display::addFlash(
                    Display::return_message(get_lang('This survey code soon exists in this language'), 'error')
                );
                return ['type' => 'error', 'id' => 0];
            }

            $values['anonymous'] = !empty($values['anonymous']) ? 1 : 0;
            $onePerPage = !empty($values['one_question_per_page']) ? 1 : 0;
            $shuffle    = !empty($values['shuffle']) ? 1 : 0;

            $survey = new CSurvey();
            if (0 == $values['anonymous']) {
                $values['show_form_profile'] = !empty($values['show_form_profile']) ? 1 : 0;
                $survey->setShowFormProfile($values['show_form_profile']);

                if (1 == $values['show_form_profile']) {
                    $fields = explode(',', $values['input_name_list'] ?? '');
                    $field_values = '';
                    foreach ($fields as $field) {
                        if ($field === '') { continue; }
                        $v = isset($values[$field]) && $values[$field] !== '' ? $values[$field] : 0;
                        $field_values .= $field.':'.$v.'@';
                    }
                    $survey->setFormFields($field_values);
                } else {
                    $survey->setFormFields('');
                }
            } else {
                $survey->setFormFields('');
                $survey->setShowFormProfile(0);
            }

            try {
                $platformTz = new \DateTimeZone(api_get_timezone());
                $start = (new \DateTime($values['start_date'], $platformTz))->setTimezone(new \DateTimeZone('UTC'));
                $end   = (new \DateTime($values['end_date'], $platformTz))->setTimezone(new \DateTimeZone('UTC'));
            } catch (\Exception $e) {
                Display::addFlash(Display::return_message(get_lang('Invalid date'), 'error'));
                return ['type' => 'error', 'id' => 0];
            }

            $course  = api_get_course_entity();
            $session = api_get_session_entity();

            $survey
                ->setCode($normalizedCode)
                ->setTitle($values['survey_title'])
                ->setSubtitle($values['survey_subtitle'] ?? '')
                ->setLang($lang)
                ->setAvailFrom($start)
                ->setAvailTill($end)
                ->setIsShared($shared_survey_id)
                ->setTemplate('template')
                ->setIntro($values['survey_introduction'])
                ->setSurveyThanks($values['survey_thanks'])
                ->setDisplayQuestionNumber($displayQuestionNumber)
                ->setAnonymous((string) ((int) $values['anonymous']))
                ->setVisibleResults((int) ($values['visible_results'] ?? SURVEY_VISIBLE_TUTOR))
                ->setSurveyType((int) ($values['survey_type'] ?? 0))
                ->setOneQuestionPerPage($onePerPage)
                ->setShuffle($shuffle)
                ->setParent($course)
                ->addCourseLink($course, $session);

            if (!empty($values['parent_id'])) {
                $parent = $repo->find((int) $values['parent_id']);
                if ($parent) {
                    $survey->setSurveyParent($parent);
                }
            }

            $repo->create($survey);
            $survey_id = (int) $survey->getIid();

            if ($survey_id > 0) {
                Event::addEvent(
                    LOG_SURVEY_CREATED,
                    LOG_SURVEY_ID,
                    $survey_id,
                    null,
                    api_get_user_id(),
                    api_get_course_int_id(),
                    api_get_session_id()
                );
            }

            if ((int) ($values['survey_type'] ?? 0) === 1 && !empty($values['parent_id'])) {
                self::copySurvey((int) $values['parent_id'], $survey_id);
            }

            Display::addFlash(
                Display::return_message(get_lang('The survey has been created successfully'), 'success')
            );
            $return['id'] = $survey_id;
        } else {
            $surveyId = (int) $values['survey_id'];

            /** @var CSurvey $survey */
            $survey = $repo->find($surveyId);
            if (!$survey) {
                Display::addFlash(Display::return_message(get_lang('Survey not found'), 'error'));
                return ['type' => 'error', 'id' => $surveyId];
            }

            $inputCode = isset($values['survey_code']) ? self::generateSurveyCode($values['survey_code']) : $survey->getCode();
            $inputLang = $values['survey_language'] ?? $survey->getLang();
            $codeChanged = ($inputCode !== $survey->getCode()) || ($inputLang !== $survey->getLang());

            if ($codeChanged) {
                $rs = $em->createQueryBuilder()
                    ->select('s.iid')
                    ->from(CSurvey::class, 's')
                    ->where('s.code = :code')
                    ->andWhere('s.lang = :lang')
                    ->andWhere('s.iid <> :surveyId')
                    ->setParameter('code', $inputCode)
                    ->setParameter('lang', $inputLang)
                    ->setParameter('surveyId', (int) $surveyId)
                    ->getQuery()
                    ->getArrayResult();
                if ([] !== $rs) {
                    Display::addFlash(
                        Display::return_message(get_lang('This survey code soon exists in this language'), 'error')
                    );
                    return ['type' => 'error', 'id' => $surveyId];
                }
                // Aplica nuevo code/lang si cambiaron
                $survey->setCode($inputCode);
                $survey->setLang($inputLang);
            }

            $values['anonymous']     = !empty($values['anonymous']) ? 1 : 0;
            $onePerPage              = !empty($values['one_question_per_page']) ? 1 : 0;
            $shuffle                 = !empty($values['shuffle']) ? 1 : 0;
            $showFormProfile         = !empty($values['show_form_profile']) ? 1 : 0;

            try {
                $platformTz = new \DateTimeZone(api_get_timezone());
                $start = !empty($values['start_date'])
                    ? (new \DateTime($values['start_date'], $platformTz))->setTimezone(new \DateTimeZone('UTC'))
                    : $survey->getAvailFrom();
                $end   = !empty($values['end_date'])
                    ? (new \DateTime($values['end_date'], $platformTz))->setTimezone(new \DateTimeZone('UTC'))
                    : $survey->getAvailTill();
            } catch (\Exception $e) {
                Display::addFlash(Display::return_message(get_lang('Invalid date'), 'error'));
                return ['type' => 'error', 'id' => $surveyId];
            }

            if (0 == $values['anonymous']) {
                $survey->setShowFormProfile($showFormProfile);
                if (1 == $showFormProfile) {
                    $fields = explode(',', $values['input_name_list'] ?? '');
                    $field_values = '';
                    foreach ($fields as $field) {
                        if ($field === '') { continue; }
                        $v = isset($values[$field]) && $values[$field] !== '' ? $values[$field] : 0;
                        $field_values .= $field.':'.$v.'@';
                    }
                    $survey->setFormFields($field_values);
                } else {
                    $survey->setFormFields('');
                }
            } else {
                $survey->setFormFields('');
                $survey->setShowFormProfile(0);
            }

            $survey
                ->setTitle($values['survey_title'])
                ->setSubtitle($values['survey_subtitle'] ?? '')
                ->setAvailFrom($start)
                ->setAvailTill($end)
                ->setIsShared($shared_survey_id)
                ->setTemplate('template')
                ->setIntro($values['survey_introduction'])
                ->setSurveyThanks($values['survey_thanks'])
                ->setAnonymous((string) ((int) $values['anonymous']))
                ->setVisibleResults((int) ($values['visible_results'] ?? SURVEY_VISIBLE_TUTOR))
                ->setDisplayQuestionNumber($displayQuestionNumber)
                ->setOneQuestionPerPage($onePerPage)
                ->setShuffle($shuffle);

            $em = Database::getManager();
            $em->persist($survey);
            $em->flush();

            Display::addFlash(
                Display::return_message(get_lang('The survey has been updated successfully'), 'confirmation')
            );
            $return['id'] = $surveyId;
        }

        $survey_id = (int) $return['id'];
        $gradebook_option = !empty($values['survey_qualify_gradebook']);
        $gradebook_link_type = 8;
        $link_info = GradebookUtils::isResourceInCourseGradebook(
            api_get_course_int_id(),
            $gradebook_link_type,
            $survey_id,
            $session_id
        );
        $gradebook_link_id = $link_info['id'] ?? false;

        if ($gradebook_option) {
            $survey_weight = isset($values['survey_weight'])
                ? (float) $values['survey_weight']
                : (isset($_POST['survey_weight']) ? (float) $_POST['survey_weight'] : 0.0);
            $max_score = 1;

            if (!$gradebook_link_id && isset($values['category_id'])) {
                GradebookUtils::add_resource_to_course_gradebook(
                    $values['category_id'],
                    api_get_course_int_id(),
                    $gradebook_link_type,
                    $survey_id,
                    '',
                    $survey_weight,
                    $max_score,
                    '',
                    1,
                    $session_id
                );
            } else {
                GradebookUtils::updateResourceFromCourseGradebook(
                    $gradebook_link_id,
                    api_get_course_int_id(),
                    $survey_weight
                );
            }
        } else {
            // Delete everything of the gradebook for this $linkId
            GradebookUtils::remove_resource_from_course_gradebook($gradebook_link_id);
        }

        return $return;
    }

    public static function deleteSurvey(CSurvey $survey)
    {
        $repo = Container::getSurveyRepository();
        $surveyId = $survey->getIid();
        $repo->delete($survey);

        $table_survey = Database::get_course_table(TABLE_SURVEY);
        $table_survey_question_group = Database::get_course_table(TABLE_SURVEY_QUESTION_GROUP);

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
     * Copy given survey to a new (optional) given survey ID.
     */
    public static function copySurvey(
        int $surveyId,
        ?int $newSurveyId = null,
        ?int $targetCourseId = null,
        ?int $targetSessionId = null
    ): ?int {
        $originalCourseId = api_get_course_int_id();
        if (!$targetCourseId) {
            $targetCourseId = $originalCourseId;
        }

        $repo = Container::getSurveyRepository();

        $surveyQuestionTable = Database::get_course_table(TABLE_SURVEY_QUESTION);
        $surveyOptionsTable = Database::get_course_table(TABLE_SURVEY_QUESTION_OPTION);

        $surveyData = self::get_survey($surveyId, 0, null, true);
        if (empty($surveyData)) {
            return null;
        }

        if (empty($newSurveyId)) {
            $surveyData['code'] = self::generate_unique_code($surveyData['code']);
            if ($targetCourseId === $originalCourseId) {
                $surveyData['title'] .= ' '.get_lang('Copy');
            }

            unset($surveyData['iid'], $surveyData['id']);

            // c_survey has no course/session column: the copy is linked to its target through its resource node.
            $course = api_get_course_entity($targetCourseId);
            $session = api_get_session_entity($targetSessionId ?? api_get_session_id());

            $survey = new CSurvey();
            $survey
                ->setSurveyType($surveyData['survey_type'])
                ->setSurveyVersion($surveyData['survey_version'])
                ->setCode($surveyData['code'])
                ->setTitle($surveyData['title'])
                ->setSubtitle((string) $surveyData['subtitle'])
                ->setLang((string) $surveyData['lang'])
                ->setAvailFrom(new \DateTime($surveyData['avail_from']))
                ->setAvailTill(new \DateTime($surveyData['avail_till']))
                ->setIsShared((string) $surveyData['is_shared'])
                ->setTemplate((string) $surveyData['template'])
                ->setIntro((string) $surveyData['intro'])
                ->setSurveyThanks((string) $surveyData['surveythanks'])
                ->setAnonymous($surveyData['anonymous'])
                ->setVisibleResults((int) $surveyData['visible_results'])
                ->setResultsHiddenFromTeacher((bool) ($surveyData['results_hidden_from_teacher'] ?? false))
                ->setShuffle($surveyData['shuffle'])
                ->setOneQuestionPerPage($surveyData['one_question_per_page'])
                ->setShowFormProfile($surveyData['show_form_profile'])
                ->setFormFields($surveyData['form_fields'])
                ->setParent($course)
                ->addCourseLink($course, $session);

            if (!empty($surveyData['parent_id'])) {
                $parent = $repo->find($surveyData['parent_id']);
                if ($parent) {
                    $survey->setSurveyParent($parent);
                }
            }

            $repo->create($survey);
            $newSurveyId = $survey->getIid();
        }

        if (empty($newSurveyId)) {
            return null;
        }

        $questionRows = Database::getManager()->createQueryBuilder()
            ->select(
                'q.iid AS iid',
                'q.surveyQuestion AS survey_question',
                'q.surveyQuestionComment AS survey_question_comment',
                'q.type AS type',
                'q.display AS display',
                'q.sort AS sort',
                'q.sharedQuestionId AS shared_question_id',
                'q.maxValue AS max_value',
                'q.surveyGroupPri AS survey_group_pri',
                'q.surveyGroupSec1 AS survey_group_sec1',
                'q.surveyGroupSec2 AS survey_group_sec2',
                'q.isMandatory AS is_required'
            )
            ->from(CSurveyQuestion::class, 'q')
            ->where('q.survey = :surveyId')
            ->setParameter('surveyId', $surveyId)
            ->getQuery()
            ->getArrayResult();
        $question_id = [];
        foreach ($questionRows as $row) {
            $params = [
                'survey_id' => $newSurveyId,
                'survey_question' => $row['survey_question'],
                'survey_question_comment' => $row['survey_question_comment'],
                'type' => $row['type'],
                'display' => $row['display'],
                'sort' => $row['sort'],
                'shared_question_id' => $row['shared_question_id'],
                'max_value' => $row['max_value'],
                'survey_group_pri' => $row['survey_group_pri'],
                'survey_group_sec1' => $row['survey_group_sec1'],
                'survey_group_sec2' => $row['survey_group_sec2'],
            ];

            if (isset($row['is_required'])) {
                $params['is_required'] = (int) $row['is_required'];
            }

            $insertId = Database::insert($surveyQuestionTable, $params);
            if ($insertId) {
                $question_id[$row['iid']] = $insertId;
            }
        }

        $optionRows = Database::getManager()->createQueryBuilder()
            ->select(
                'IDENTITY(o.question) AS question_id',
                'o.optionText AS option_text',
                'o.sort AS sort',
                'o.value AS value'
            )
            ->from(CSurveyQuestionOption::class, 'o')
            ->where('o.survey = :surveyId')
            ->setParameter('surveyId', $surveyId)
            ->getQuery()
            ->getArrayResult();
        foreach ($optionRows as $row) {
            $params = [
                'question_id' => $question_id[$row['question_id']] ?? 0,
                'survey_id' => $newSurveyId,
                'option_text' => $row['option_text'],
                'sort' => $row['sort'],
                'value' => $row['value'],
            ];
            Database::insert($surveyOptionsTable, $params);
        }

        return $newSurveyId;
    }

    /**
     * This function duplicates a survey (and also all the question in that survey.
     *
     * @param int $surveyId id of the survey that has to be duplicated
     * @param int $courseId id of the course which survey has to be duplicated
     *
     * @return true
     *
     * @author Eric Marguin <e.marguin@elixir-interactive.com>, Elixir Interactive
     *
     * @version October 2007
     */
    public static function empty_survey($surveyId, $courseId = 0)
    {
        // Database table definitions
        $em = Database::getManager();

        $courseId = (int) $courseId;
        $courseId = empty($courseId) ? api_get_course_int_id() : $courseId;
        $surveyId = (int) $surveyId;

        $datas = self::get_survey($surveyId);
        $sessionId = (int) api_get_session_id();

        $qb = $em->createQueryBuilder()
            ->delete(CSurveyInvitation::class, 'i')
            ->where('i.survey = :surveyId')
            ->setParameter('surveyId', $surveyId);
        if (0 != $sessionId) {
            $qb->andWhere('i.session = :sessionId')->setParameter('sessionId', $sessionId);
        }
        $qb->getQuery()->execute();

        $qb = $em->createQueryBuilder()
            ->delete(CSurveyAnswer::class, 'a')
            ->where('a.survey = :surveyId')
            ->setParameter('surveyId', $surveyId);
        if (0 != $sessionId) {
            $qb->andWhere('a.sessionId = :sessionId')->setParameter('sessionId', $sessionId);
        }
        $qb->getQuery()->execute();

        $qb = $em->createQueryBuilder()
            ->update(CSurvey::class, 's')
            ->where('s.iid = :surveyId')
            ->setParameter('surveyId', $surveyId);
        if (0 == $sessionId) {
            $qb->set('s.invited', '0')->set('s.answered', '0');
        } else {
            // Only the rows of the session were deleted: the counters follow the rows that survive.
            $qb->set('s.invited', '(SELECT COUNT(i2.iid) FROM '.CSurveyInvitation::class.' i2 WHERE i2.survey = :surveyId)')
                ->set('s.answered', '(SELECT COUNT(DISTINCT a2.user) FROM '.CSurveyAnswer::class.' a2 WHERE a2.survey = :surveyId)');
        }
        $qb->getQuery()->execute();

        Event::addEvent(
            LOG_SURVEY_CLEAN_RESULTS,
            LOG_SURVEY_ID,
            $surveyId,
            null,
            api_get_user_id(),
            api_get_course_int_id(),
            api_get_session_id()
        );

        return true;
    }

    /**
     * Updates c_survey.answered: number of people who have taken the survey (=filled at least one question).
     */
    public static function updateSurveyAnswered(CSurvey $survey, $user, $lpItemId = 0): void
    {
        $em = Database::getManager();
        $surveyId  = (int) $survey->getIid();
        $courseId  = (int) api_get_course_int_id();
        $sessionId = api_get_session_id();

        $survey->setAnswered($survey->getAnswered() + 1);
        $em->persist($survey);
        $em->flush();

        $userId = is_numeric($user) ? (int) $user : (int) api_get_user_id();

        $qb = $em->createQueryBuilder()
            ->update(CSurveyInvitation::class, 'i')
            ->set('i.answeredAt', ':answeredAt')
            ->set('i.answered', '1')
            ->where('IDENTITY(i.user) = :userId')
            ->andWhere('IDENTITY(i.survey) = :surveyId')
            ->setParameter('answeredAt', api_get_utc_datetime())
            ->setParameter('userId', $userId)
            ->setParameter('surveyId', $surveyId);
        if ($sessionId > 0) {
            $qb->andWhere('IDENTITY(i.session) = :sessionId')->setParameter('sessionId', (int) $sessionId);
        } else {
            $qb->andWhere('(i.session IS NULL OR IDENTITY(i.session) = 0)');
        }
        if ($courseId > 0) {
            $qb->andWhere('IDENTITY(i.course) = :courseId')->setParameter('courseId', $courseId);
        }
        if ($lpItemId) {
            $qb->andWhere('i.lpItemId = :lpItemId')->setParameter('lpItemId', (int) $lpItemId);
        }
        $qb->getQuery()->execute();
    }

    /**
     * This function return the "icon" of the question type.
     *
     * @param string $type
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     *
     * @version February 2007
     */
    public static function icon_question($type)
    {
        // the possible question types
        $possible_types = [
            'personality',
            'yesno',
            'multiplechoice',
            'multipleresponse',
            'open',
            'dropdown',
            'comment',
            'pagebreak',
            'percentage',
            'score',
        ];

        // the images array
        $icon_question = [
            'yesno' => 'thumbs-up-down',
            'personality' => 'thumbs-up-down',
            'multiplechoice' => 'format-list-bulleted',
            'multipleresponse' => 'format-list-bulleted-square',
            'open' => 'form-textarea',
            'dropdown' => 'form-dropdown',
            'percentage' => 'percent-box-outline',
            'score' => 'format-annotation-plus',
            'comment' => 'format-align-top',
            'pagebreak' => 'format-page-break',
        ];

        if (in_array($type, $possible_types)) {
            return $icon_question[$type];
        }

        return false;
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
                'q.isMandatory AS is_required',
                'q.surveyGroupPri AS survey_group_pri',
                'q.surveyGroupSec1 AS survey_group_sec1',
                'q.surveyGroupSec2 AS survey_group_sec2'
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

        if (0 != $row['survey_group_pri']) {
            $return['assigned'] = $row['survey_group_pri'];
            $return['choose'] = 1;
        } else {
            $return['assigned1'] = $row['survey_group_sec1'];
            $return['assigned2'] = $row['survey_group_sec2'];
            $return['choose'] = 2;
        }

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

    public static function saveQuestion(CSurvey $survey, array $form_content, bool $showMessage = true, array $dataFromDatabase = [])
    {
        $surveyId = $survey->getIid();

        $error = false;
        $message = '';
        if (strlen($form_content['question']) > 1) {
            // Checks length of the question
            $empty_answer = false;
            if (1 == $survey->getSurveyType()) {
                if (empty($form_content['choose'])) {
                    return 'PleaseChooseACondition';
                }

                if ((2 == $form_content['choose']) &&
                    ($form_content['assigned1'] == $form_content['assigned2'])
                ) {
                    return 'ChooseDifferentCategories';
                }
            }

            if ('percentage' !== $form_content['type']) {
                if (isset($form_content['answers'])) {
                    for ($i = 0; $i < count($form_content['answers']); $i++) {
                        if (strlen($form_content['answers'][$i]) < 1) {
                            $empty_answer = true;
                            break;
                        }
                    }
                }
            }

            if ('score' === $form_content['type']) {
                if (strlen($form_content['maximum_score']) < 1) {
                    $empty_answer = true;
                }
            }

            $em = Database::getManager();
            $course_id = api_get_course_int_id();
            if (!$empty_answer) {
                // Table definitions
                $tbl_survey_question = Database::get_course_table(TABLE_SURVEY_QUESTION);

                // Getting all the information of the survey
                $survey_data = self::get_survey($surveyId);

                // The question being edited and the condition (parent question/option) come from the posted
                // form: they must belong to this very survey.
                $invalidMessage = 'The form contains incorrect or incomplete data. Please check your input.';
                if (!empty($form_content['question_id']) && is_numeric($form_content['question_id']) &&
                    !self::surveyQuestionBelongsToSurvey((int) $form_content['question_id'], (int) $surveyId)
                ) {
                    return ['error' => true, 'message' => $invalidMessage];
                }
                if (!empty($form_content['parent_id']) && !empty($form_content['parent_option_id']) &&
                    !self::questionOptionBelongsToQuestion(
                        (int) $form_content['parent_option_id'],
                        (int) $form_content['parent_id'],
                        (int) $surveyId
                    )
                ) {
                    return ['error' => true, 'message' => $invalidMessage];
                }

                // Storing a new question
                if (empty($form_content['question_id']) || !is_numeric($form_content['question_id'])) {
                    // Finding the max sort order of the questions in the given survey
                    $max_sort = $em->createQueryBuilder()
                        ->select('MAX(q.sort)')
                        ->from(CSurveyQuestion::class, 'q')
                        ->where('q.survey = :surveyId')
                        ->setParameter('surveyId', (int) $surveyId)
                        ->getQuery()
                        ->getSingleScalarResult();

                    $question = new CSurveyQuestion();

                    // Some variables defined for survey-test type
                    if (isset($_POST['choose'])) {
                        if (1 == $_POST['choose']) {
                            $question->setSurveyGroupPri($_POST['assigned']);
                        } elseif (2 == $_POST['choose']) {
                            $question->setSurveyGroupSec1($_POST['assigned1']);
                            $question->setSurveyGroupSec2($_POST['assigned2']);
                        }
                    }

                    $question
                        ->setSurveyQuestionComment($form_content['question_comment'] ?? '')
                        ->setMaxValue($form_content['maximum_score'] ?? 0)
                        ->setDisplay($form_content['horizontalvertical'] ?? '')
                        //->setCId($course_id)
                        ->setSurvey($survey)
                        ->setSurveyQuestion($form_content['question'])
                        ->setType($form_content['type'])
                        ->setSort($max_sort + 1)
                        ->setSharedQuestionId((int) $form_content['shared_question_id'])
                    ;

                    $question->setIsMandatory(isset($form_content['is_required']));

                    if (!empty($form_content['parent_id']) && !empty($form_content['parent_option_id'])) {
                        $question->setParent($em->getRepository(CSurveyQuestion::class)->find($form_content['parent_id']));
                        $question->setParentOption(
                            $em->getRepository(CSurveyQuestionOption::class)->find($form_content['parent_option_id'])
                        );
                    }

                    $em->persist($question);
                    $em->flush();

                    $question_id = $question->getIid();
                    if ($question_id) {
                        $form_content['question_id'] = $question_id;
                        $message = 'The question has been added.';
                        $error = false;
                    }
                } else {
                    $repo = $em->getRepository(CSurveyQuestion::class);
                    $repoOption = $em->getRepository(CSurveyQuestionOption::class);
                    /** @var CSurveyQuestion $question */
                    $question = $repo->find($form_content['question_id']);

                    if (isset($_POST['choose'])) {
                        if (1 == $_POST['choose']) {
                            $question->setSurveyGroupPri($_POST['assigned']);
                            $question->setSurveyGroupSec1(0);
                            $question->setSurveyGroupSec2(0);
                        } elseif (2 == $_POST['choose']) {
                            $question->setSurveyGroupPri(0);
                            $question->setSurveyGroupSec1($_POST['assigned1']);
                            $question->setSurveyGroupSec2($_POST['assigned2']);
                        }
                    }

                    $maxScore = isset($form_content['maximum_score']) ? (int) $form_content['maximum_score'] : 0;
                    $questionComment = $form_content['question_comment'] ?? '';
                    $question
                        ->setSurveyQuestionComment($questionComment)
                        ->setSurveyQuestion($form_content['question'])
                        ->setDisplay($form_content['horizontalvertical'])
                        ->setMaxValue($maxScore)
                    ;

                    $question->setIsMandatory(isset($form_content['is_required']));
                    $params['parent_id'] = 0;
                    $params['parent_option_id'] = 0;
                    if (isset($form_content['parent_id']) &&
                        isset($form_content['parent_option_id']) &&
                        !empty($form_content['parent_id']) &&
                        !empty($form_content['parent_option_id'])
                    ) {
                        $question->setParent($repo->find($form_content['parent_id']));
                        $question->setParentOption($repoOption->find($form_content['parent_option_id']));
                    }

                    $em->persist($question);
                    $em->flush();
                    $message = 'QuestionUpdated';
                    $error = false;
                }
                // Storing the options of the question
                self::saveQuestionOptions($survey, $question, $form_content, $dataFromDatabase);
            } else {
                $message = 'PleasFillAllAnswer';
                $error = true;
            }
        } else {
            $message = 'PleaseEnterAQuestion';
            $error = true;
        }

        if ($showMessage) {
            if (!empty($message)) {
                Display::addFlash(Display::return_message(get_lang($message)));
            }
        }
        $result = [
            'error' => $error,
            'message' => $message,
        ];

        return $result;
    }

    /**
     * Moves a survey question within the ordered list.
     *
     * @param string $direction The direction to move the question ('moveup' or 'movedown').
     * @param int    $surveyQuestionId The ID of the survey question to move.
     * @param int    $surveyId The ID of the survey to which the question belongs.
     */
    public static function moveSurveyQuestion(string $direction, int $surveyQuestionId, int $surveyId): void
    {
        $em = Database::getManager();
        $repo = $em->getRepository(CSurveyQuestion::class);
        $sortDirection = $direction === 'moveup' ? 'DESC' : 'ASC';
        $questions = $repo->findBy(['survey' => $surveyId], ['sort' => $sortDirection]);

        $found = false;
        foreach ($questions as $question) {
            if ($found) {
                $secondQuestion = $question;
                $found = false;
                break;
            }
            if ($question->getIid() == $surveyQuestionId) {
                $found = true;
                $firstQuestion = $question;
            }
        }

        if (isset($firstQuestion) && isset($secondQuestion)) {
            $tempSort = $firstQuestion->getSort();
            $firstQuestion->setSort($secondQuestion->getSort());
            $secondQuestion->setSort($tempSort);

            $em->persist($firstQuestion);
            $em->persist($secondQuestion);
            $em->flush();
        }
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

    public static function deleteQuestion($questionId)
    {
        $questionId = (int) $questionId;
        if (empty($questionId)) {
            return false;
        }

        $em = Database::getManager();
        $repo = Container::getSurveyQuestionRepository();
        $question = $repo->find($questionId);
        if ($question) {
            $em->remove($question);
            $em->flush();

            return true;
        }

        return false;
    }

    public static function saveQuestionOptions(CSurvey $survey, CSurveyQuestion $question, $form_content, $dataFromDatabase = [])
    {
        $course_id = api_get_course_int_id();
        $type = $form_content['type'];

        // A percentage question type has options 1 -> 100
        if ('percentage' === $type) {
            for ($i = 1; $i < 101; $i++) {
                $form_content['answers'][] = $i;
            }
        }
        $em = Database::getManager();

        // Table definition
        $table = Database::get_course_table(TABLE_SURVEY_QUESTION_OPTION);

        // We are editing a question so we first have to remove all the existing options from the database
        $optionsToDelete = [];
        if (isset($dataFromDatabase['answer_data'])) {
            foreach ($dataFromDatabase['answer_data'] as $data) {
                if ('other' === $data['data'] && 'multiplechoiceother' === $type) {
                    continue;
                }

                if (!in_array($data['iid'], $form_content['answersid'])) {
                    $optionsToDelete[] = $data['iid'];
                }
            }
        }

        if (!empty($optionsToDelete)) {
            foreach ($optionsToDelete as $iid) {
                $iid = (int) $iid;
                $em->createQueryBuilder()
                    ->delete(CSurveyQuestionOption::class, 'o')
                    ->where('o.iid = :iid')
                    ->andWhere('o.question = :questionId')
                    ->setParameter('iid', $iid)
                    ->setParameter('questionId', (int) $form_content['question_id'])
                    ->getQuery()
                    ->execute();
            }
        }

        $counter = 1;
        if (isset($form_content['answers']) && is_array($form_content['answers'])) {
            for ($i = 0; $i < count($form_content['answers']); $i++) {
                $values = isset($form_content['values']) ? (int) $form_content['values'][$i] : 0;
                $answerId = 0;
                if (isset($form_content['answersid']) && isset($form_content['answersid'][$i])) {
                    $answerId = $form_content['answersid'][$i];
                }
                if (empty($answerId)) {
                    $option = new CSurveyQuestionOption();
                    $option
                        ->setQuestion($question)
                        ->setOptionText($form_content['answers'][$i])
                        ->setSurvey($survey)
                        ->setValue($values)
                        ->setSort($counter)
                    ;
                    $em->persist($option);
                    $em->flush();
                    $insertId = $option->getIid();
                    if ($insertId) {
                        $counter++;
                    }
                } else {
                    $repo = $em->getRepository(CSurveyQuestionOption::class);
                    /** @var CSurveyQuestionOption $option */
                    $option = $repo->find($answerId);
                    if ($option) {
                        $option
                            ->setOptionText($form_content['answers'][$i])
                            ->setValue($values)
                            ->setSort($counter)
                        ;
                        $em->persist($option);
                        $em->flush();
                    }
                    $counter++;
                }
            }
        }

        if ('multiplechoiceother' === $type) {
            if (empty($dataFromDatabase['answer_data'])) {
                $params = [
                    'question_id' => $form_content['question_id'],
                    'survey_id' => $form_content['survey_id'],
                    'option_text' => 'other',
                    'value' => 0,
                    'sort' => $counter,
                ];
                Database::insert($table, $params);
            } else {
                $params = [
                    'option_text' => 'other',
                    'value' => 0,
                    'sort' => $counter,
                ];
                Database::update(
                    $table,
                    $params,
                    [
                        'question_id = ? AND survey_id = ? AND option_text = ?' => [
                            $form_content['question_id'],
                            $form_content['survey_id'],
                            'other',
                        ],
                    ]
                );
            }
        }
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
     * @return bool
     */
    public static function survey_generation_hash_available()
    {
        if (extension_loaded('mcrypt')) {
            return true;
        }

        return false;
    }

    /**
     * @param int $survey_id
     * @param int $course_id
     * @param int $session_id
     * @param int $group_id
     *
     * @return string
     */
    public static function generate_survey_hash(int $survey_id, int $course_id, int $session_id, int $group_id): string
    {
        $securityKey = api_get_env_variable('kernel.secret');

        return hash(
            'sha512',
            $securityKey.'_'.$course_id.'_'.$session_id.'_'.$group_id.'_'.$survey_id
        );
    }

    /**
     * @param int    $survey_id
     * @param int    $course_id
     * @param int    $session_id
     * @param int    $group_id
     * @param string $hash
     *
     * @return bool
     */
    public static function validate_survey_hash($survey_id, $course_id, $session_id, $group_id, $hash)
    {
        $generatedHash = self::generate_survey_hash($survey_id, $course_id, $session_id, $group_id);
        if ($generatedHash == $hash) {
            return true;
        }

        return false;
    }

    /**
     * @param int $survey_id
     * @param int $course_id
     * @param int $session_id
     * @param int $group_id
     *
     * @return string
     */
    public static function generate_survey_link(
        $survey_id,
        $course_id,
        $session_id,
        $group_id
    ) {
        $code = self::generate_survey_hash(
            $survey_id,
            $course_id,
            $session_id,
            $group_id
        );

        return api_get_path(WEB_CODE_PATH).'survey/link.php?h='.$code.'&i='.$survey_id.'&c='.intval($course_id).'&s='
            .intval($session_id).'&g='.$group_id;
    }

    /**
     * This function empty surveys (invitations and answers).
     *
     * @param int $surveyId id of the survey to empty
     *
     * @return bool
     */
    public static function emptySurveyFromId($surveyId)
    {
        // Database table definitions
        $em = Database::getManager();
        $surveyId = (int) $surveyId;
        $surveyData = self::get_survey($surveyId);
        if (empty($surveyData)) {
            return false;
        }

        $em->createQueryBuilder()
            ->delete(CSurveyInvitation::class, 'i')
            ->where('i.survey = :surveyId')
            ->setParameter('surveyId', $surveyId)
            ->getQuery()
            ->execute();

        $em->createQueryBuilder()
            ->delete(CSurveyAnswer::class, 'a')
            ->where('a.survey = :surveyId')
            ->setParameter('surveyId', $surveyId)
            ->getQuery()
            ->execute();

        $em->createQueryBuilder()
            ->update(CSurvey::class, 's')
            ->set('s.invited', '0')
            ->set('s.answered', '0')
            ->where('s.iid = :surveyId')
            ->setParameter('surveyId', $surveyId)
            ->getQuery()
            ->execute();

        return true;
    }

    /**
     * Copy/duplicate one question (into the same survey).
     * Note: Relies on the question iid to find all necessary info.
     *
     * @param int $questionId
     *
     * @return int The new question's iid, or 0 on error
     */
    public static function copyQuestion($questionId)
    {
        if (empty($questionId)) {
            return 0;
        }
        $questionId = (int) $questionId;
        $questionTable = Database::get_course_table(TABLE_SURVEY_QUESTION);
        $optionsTable = Database::get_course_table(TABLE_SURVEY_QUESTION_OPTION);

        $em = Database::getManager();

        // Get questions
        $rows = $em->createQueryBuilder()
            ->select(
                'IDENTITY(q.survey) AS survey_id',
                'q.surveyQuestion AS survey_question',
                'q.surveyQuestionComment AS survey_question_comment',
                'q.type AS type',
                'q.display AS display',
                'q.sharedQuestionId AS shared_question_id',
                'q.maxValue AS max_value',
                'q.surveyGroupPri AS survey_group_pri',
                'q.surveyGroupSec1 AS survey_group_sec1',
                'q.surveyGroupSec2 AS survey_group_sec2',
                'q.isMandatory AS is_required'
            )
            ->from(CSurveyQuestion::class, 'q')
            ->where('q.iid = :questionId')
            ->setParameter('questionId', $questionId)
            ->getQuery()
            ->getArrayResult();
        if ([] === $rows) {
            // Could not find this question
            return 0;
        }
        $row = $rows[0];
        $params = [
            //'c_id' => $row['c_id'],
            'survey_id' => $row['survey_id'],
            'survey_question' => trim($row['survey_question']),
            'survey_question_comment' => $row['survey_question_comment'],
            'type' => $row['type'],
            'display' => $row['display'],
            'shared_question_id' => $row['shared_question_id'],
            'max_value' => $row['max_value'],
            'survey_group_pri' => $row['survey_group_pri'],
            'survey_group_sec1' => $row['survey_group_sec1'],
            'survey_group_sec2' => $row['survey_group_sec2'],
        ];
        if (isset($row['is_required'])) {
            $params['is_required'] = (int) $row['is_required'];
        }
        // Get question position
        $maxSort = $em->createQueryBuilder()
            ->select('MAX(q.sort)')
            ->from(CSurveyQuestion::class, 'q')
            ->where('q.survey = :surveyId')
            ->setParameter('surveyId', (int) $row['survey_id'])
            ->getQuery()
            ->getSingleScalarResult();
        $params['sort'] = $maxSort + 1;
        // Insert the new question
        $insertId = Database::insert($questionTable, $params);
        if (false == $insertId) {
            return 0;
        }

        // Get questions options
        $optionRows = $em->createQueryBuilder()
            ->select(
                'IDENTITY(o.survey) AS survey_id',
                'o.optionText AS option_text',
                'o.sort AS sort',
                'o.value AS value'
            )
            ->from(CSurveyQuestionOption::class, 'o')
            ->where('o.question = :questionId')
            ->setParameter('questionId', $questionId)
            ->getQuery()
            ->getArrayResult();
        foreach ($optionRows as $row) {
            $params = [
                //'c_id' => $row['c_id'],
                'question_id' => $insertId,
                'survey_id' => $row['survey_id'],
                'option_text' => $row['option_text'],
                'sort' => $row['sort'],
                'value' => $row['value'],
            ];
            Database::insert($optionsTable, $params);
        }

        return $insertId;
    }

    /**
     * @param array $surveyData
     *
     * @return bool
     */
    public static function removeMultiplicateQuestions(CSurvey $survey, $courseId)
    {
        $surveyId = $survey->getIid();
        $courseId = (int) $courseId;

        if (empty($surveyId) || empty($courseId)) {
            return false;
        }

        $questions = $survey->getQuestions();
        foreach ($questions as $question) {
            // Questions marked with "geneated" were created using the "multiplicate" feature.
            if ('generated' === $question->getSurveyQuestionComment()) {
                self::deleteQuestion($question->getIid());
            }
        }
    }

    /**
     * @return bool
     */
    public static function multiplicateQuestions(CSurvey $survey, $courseId)
    {
        $surveyId = $survey->getIid();

        if (empty($surveyId)) {
            return false;
        }

        $questions = self::get_questions($surveyId);

        if (empty($questions)) {
            return false;
        }

        $extraFieldValue = new ExtraFieldValue('survey');
        $groupData = $extraFieldValue->get_values_by_handler_and_field_variable($surveyId, 'group_id');
        $groupId = null;
        if ($groupData && !empty($groupData['value'])) {
            $groupId = (int) $groupData['value'];
        }

        if (null === $groupId) {
            $obj = new UserGroupModel();
            $options['where'] = [' usergroup.course_id = ? ' => $courseId];
            $classList = $obj->getUserGroupInCourse($options);

            $classToParse = [];
            foreach ($classList as $class) {
                $users = $obj->get_users_by_usergroup($class['id']);
                if (empty($users)) {
                    continue;
                }
                $classToParse[] = [
                    'name' => $class['name'],
                    'users' => $users,
                ];
            }
            self::parseMultiplicateUserList($classToParse, $questions, $courseId, $survey, true);
        } else {
            $groupInfo = GroupManager::get_group_properties($groupId);
            if (!empty($groupInfo)) {
                $users = GroupManager::getStudents($groupInfo['iid'], true);
                if (!empty($users)) {
                    $users = array_column($users, 'id');
                    self::parseMultiplicateUserList(
                        [
                            [
                                'name' => $groupInfo['name'],
                                'users' => $users,
                            ],
                        ],
                        $questions,
                        $courseId,
                        $survey,
                        false
                    );
                }
            }
        }

        return true;
    }

    public static function parseMultiplicateUserList($itemList, $questions, $courseId, CSurvey $survey, $addClassNewPage = false)
    {
        if (empty($itemList) || empty($questions)) {
            return false;
        }

        $surveyId = $survey->getIid();
        $classTag = '{{class_name}}';
        $studentTag = '{{student_full_name}}';
        $classCounter = 0;

        $newQuestionList = [];
        foreach ($questions as $question) {
            $newQuestionList[$question['sort']] = $question;
        }
        ksort($newQuestionList);

        $order = ('true' === api_get_setting('survey.survey_duplicate_order_by_name'));
        foreach ($itemList as $class) {
            $className = $class['name'];
            $users = $class['users'];
            $userInfoList = [];
            foreach ($users as $userId) {
                $userInfoList[] = api_get_user_info($userId);
            }

            if ($order) {
                usort(
                    $userInfoList,
                    function ($a, $b) {
                        return $a['lastname'] > $b['lastname'];
                    }
                );
            }

            foreach ($newQuestionList as $question) {
                $text = $question['question'];
                if (false !== strpos($text, $classTag)) {
                    $replacedText = str_replace($classTag, $className, $text);
                    $values = [
                        'c_id' => $courseId,
                        'question_comment' => 'generated',
                        'type' => $question['type'],
                        'display' => $question['horizontalvertical'],
                        'horizontalvertical' => $question['horizontalvertical'],
                        'question' => $replacedText,
                        'survey_id' => $surveyId,
                        'question_id' => 0,
                        'shared_question_id' => 0,
                        'answers' => $question['answers'] ?? null,
                    ];
                    self::saveQuestion($survey, $values, false);
                    $classCounter++;
                    continue;
                }

                foreach ($userInfoList as $userInfo) {
                    if (false !== strpos($text, $studentTag)) {
                        $replacedText = str_replace($studentTag, $userInfo['complete_name'], $text);
                        $values = [
                            'c_id' => $courseId,
                            'question_comment' => 'generated',
                            'type' => $question['type'],
                            'display' => $question['horizontalvertical'],
                            'maximum_score' => $question['maximum_score'],
                            'question' => $replacedText,
                            'survey_id' => $surveyId,
                            'question_id' => 0,
                            'shared_question_id' => 0,
                        ];

                        $answers = [];
                        if (!empty($question['answers'])) {
                            foreach ($question['answers'] as $answer) {
                                $replacedText = str_replace($studentTag, $userInfo['complete_name'], $answer);
                                $answers[] = $replacedText;
                            }
                        }
                        $values['answers'] = $answers;
                        self::saveQuestion($survey, $values, false);
                    }
                }

                if ($addClassNewPage && $classCounter < count($itemList)) {
                    // Add end page
                    $values = [
                        'c_id' => $courseId,
                        'question_comment' => 'generated',
                        'type' => 'pagebreak',
                        'display' => 'horizontal',
                        'question' => get_lang('Question for next class'),
                        'survey_id' => $surveyId,
                        'question_id' => 0,
                        'shared_question_id' => 0,
                    ];
                    self::saveQuestion($survey, $values, false);
                }
            }
        }

        return true;
    }

    public static function hasDependency(CSurvey $survey)
    {
        $surveyId = $survey->getIid();

        $count = Database::getManager()->createQueryBuilder()
            ->select('COUNT(q.iid)')
            ->from(CSurveyQuestion::class, 'q')
            ->where('q.survey = :surveyId')
            ->andWhere('IDENTITY(q.parentOption) <> 0')
            ->setParameter('surveyId', (int) $surveyId)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * @return int
     */
    public static function getCountPages(CSurvey $survey)
    {
        $surveyId = $survey->getIid();

        $em = Database::getManager();

        // pagebreak
        $numberPageBreaks = $em->createQueryBuilder()
            ->select('COUNT(q.iid)')
            ->from(CSurveyQuestion::class, 'q')
            ->where('q.surveyQuestion NOT LIKE :template')
            ->andWhere("q.type = 'pagebreak'")
            ->andWhere('q.survey = :surveyId')
            ->setParameter('template', '%{{%')
            ->setParameter('surveyId', (int) $surveyId)
            ->getQuery()
            ->getSingleScalarResult();

        // No pagebreak
        $countOfQuestions = $em->createQueryBuilder()
            ->select('COUNT(q.iid)')
            ->from(CSurveyQuestion::class, 'q')
            ->where('q.surveyQuestion NOT LIKE :template')
            ->andWhere("q.type <> 'pagebreak'")
            ->andWhere('q.survey = :surveyId')
            ->setParameter('template', '%{{%')
            ->setParameter('surveyId', (int) $surveyId)
            ->getQuery()
            ->getSingleScalarResult();

        if (1 == $survey->getOneQuestionPerPage()) {
            if (!empty($countOfQuestions)) {
                return $countOfQuestions;
            }

            return 1;
        }

        if (empty($numberPageBreaks)) {
            return 1;
        }

        return $numberPageBreaks + 1;
    }

    /**
     * Check whether this survey has ended. If so, display message and exit this script.
     */
    public static function checkTimeAvailability(?CSurvey $survey): void
    {
        if (null === $survey) {
            api_not_allowed(true);
        }

        if (api_is_allowed_to_edit()) {
            return;
        }

        $utcZone = new DateTimeZone('UTC');
        $startDate = $survey->getAvailFrom();
        $endDate = $survey->getAvailTill();
        $currentDate = new DateTime('now', $utcZone);

        $returnMessage = false;
        if ($currentDate < $startDate) {
            $returnMessage =  Display:: return_message(
                get_lang('This survey is not yet available. Please try again later. Thank you.'),
                'warning',
                false
            );
        }

        if ($currentDate > $endDate) {
            $returnMessage = Display:: return_message(
                get_lang('Sorry, this survey is not available anymore. Thank you for trying.'),
                'warning',
                false
            );
        }

        if (false !== $returnMessage) {
            $content = Display::page_header($survey->getTitle());
            $content .= $returnMessage;
            $template = new Template();
            $template->assign('actions', Display::toolbarAction('toolbar', []));
            $template->assign('content', $content);
            $template->display_one_col_template();
            exit;
        }
    }

    public static function getUserInvitationsForSurveyInCourse(
        int    $userId,
        string $surveyCode,
        int    $courseId,
        int    $sessionId = 0,
        int    $groupId = 0,
        int    $lpItemId = 0
    ): array {

        $em = Database::getManager();
        $invitationRepo = $em->getRepository(CSurveyInvitation::class);
        $surveyRepo = $em->getRepository(CSurvey::class);

        $survey = $surveyRepo->findOneBy(['code' => $surveyCode]);
        if (!$survey) {
            return [];
        }

        $criteria = [
            'user'    => api_get_user_entity($userId),
            'course'  => api_get_course_entity($courseId),
            'session' => api_get_session_entity($sessionId),
            'survey'  => $survey,
        ];

        if (!empty($groupId)) {
            $criteria['group'] = api_get_group_entity($groupId);
        }

        if (is_int($lpItemId) && $lpItemId > 0) {
            $criteria['lpItemId'] = $lpItemId;
        }

        return $invitationRepo->findBy($criteria, ['invitationDate' => 'DESC']);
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
        $mainUrl = api_get_path(WEB_CODE_PATH).'survey/survey.php?';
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

                $url = $mainUrl.'survey_id='.$survey->getIid().'&cid='.$courseId.'&sid='.$sessionId;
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

    public static function sendToTutors(CSurvey $survey)
    {
        $surveyId = $survey->getIid();

        $extraFieldValue = new ExtraFieldValue('survey');
        $groupData = $extraFieldValue->get_values_by_handler_and_field_variable($surveyId, 'group_id');
        if ($groupData && !empty($groupData['value'])) {
            $groupInfo = GroupManager::get_group_properties($groupData['value']);
            if ($groupInfo) {
                $tutors = GroupManager::getTutors($groupInfo);
                if (!empty($tutors)) {
                    SurveyUtil::saveInviteMail(
                        $survey,
                        ' ',
                        ' ',
                        false
                    );

                    foreach ($tutors as $tutor) {
                        $subject = sprintf(get_lang('Group survey for %s'), $groupInfo['name']);
                        $content = sprintf(
                            get_lang('Hi %s <br/><br/>As group tutor for the group %s you are invited to participate at the following survey :'),
                            $tutor['complete_name'],
                            $groupInfo['name']
                        );

                        SurveyUtil::saveInvitations(
                            $survey,
                            ['users' => $tutor['user_id']],
                            $subject,
                            $content,
                            false,
                            true,
                            false,
                            true
                        );
                    }
                    Display::addFlash(Display::return_message(get_lang('Updated'), 'confirmation', false));
                }
                SurveyUtil::updateInvitedCount($survey);

                return true;
            }
        }

        return false;
    }

    public static function getInvitationsAnswered(
        string $surveyCode,
        int $courseId,
        int $sessionId = 0
    ): array {
        $em = Database::getManager();

        $qb = $em->createQueryBuilder();
        $qb->select('i')
            ->from(CSurveyInvitation::class, 'i')
            ->innerJoin('i.survey', 's')
            ->andWhere('s.code = :code')
            ->andWhere('IDENTITY(i.course) = :courseId')
            ->andWhere('i.answered = 1')
            ->setParameter('code', $surveyCode)
            ->setParameter('courseId', $courseId)
            ->orderBy('i.invitationDate', 'DESC');

        if ($sessionId > 0) {
            $qb->andWhere('IDENTITY(i.session) = :sid')
                ->setParameter('sid', (int) $sessionId);
        } else {
            $qb->andWhere(
                $qb->expr()->orX(
                    'i.session IS NULL',
                    'IDENTITY(i.session) = 0'
                )
            );
        }

        $query = $qb->getQuery();

        return $query->getResult();
    }

    /**
     * Every answer given to a survey, as rows with the answering user (the identifier stored in the answer: a user id
     * or an invitation code), the question id, the option id and the value, in saving order (the export by class of
     * survey/survey_list.php). c_survey_answer has no course column: the course is the one of the survey.
     *
     * @return array<int, array{user: string, question_id: int, option_id: string, value: int}>
     */
    public static function getAnswerRowsOfSurvey(int $surveyId): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('a.user AS user', 'IDENTITY(a.question) AS question_id', 'a.optionId AS option_id', 'a.value AS value')
            ->from(CSurveyAnswer::class, 'a')
            ->where('IDENTITY(a.survey) = :surveyId')
            ->setParameter('surveyId', $surveyId)
            ->orderBy('a.iid', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(
            static fn (array $row): array => [
                'user' => (string) $row['user'],
                'question_id' => (int) $row['question_id'],
                'option_id' => (string) $row['option_id'],
                'value' => (int) $row['value'],
            ],
            $rows
        );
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
     * The invitation of a course with the given code (survey/meeting.php), as a row with its iid, survey_id, user_id
     * (null for an anonymous invitation) and invitation_code.
     *
     * @return array{iid: int, survey_id: int|null, user_id: int|null, invitation_code: string}|null
     */
    public static function getInvitationRowByCode(int $courseId, string $invitationCode): ?array
    {
        return Container::getEntityManager()->createQueryBuilder()
            ->select('i.iid AS iid', 'IDENTITY(i.survey) AS survey_id', 'IDENTITY(i.user) AS user_id', 'i.invitationCode AS invitation_code')
            ->from(CSurveyInvitation::class, 'i')
            ->where('IDENTITY(i.course) = :courseId')
            ->andWhere('i.invitationCode = :invitationCode')
            ->setParameter('courseId', $courseId)
            ->setParameter('invitationCode', $invitationCode)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()[0] ?? null;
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
     * Tells whether an option belongs to the given question, and the question to the given survey (the condition of
     * a dependent question must point inside its own survey).
     */
    public static function questionOptionBelongsToQuestion(int $optionId, int $questionId, int $surveyId): bool
    {
        if ($optionId <= 0 || $questionId <= 0 || $surveyId <= 0) {
            return false;
        }

        $found = Database::getManager()->getConnection()->fetchOne(
            'SELECT o.iid FROM c_survey_question_option o
             INNER JOIN c_survey_question q ON q.iid = o.question_id
             WHERE o.iid = ? AND o.question_id = ? AND q.survey_id = ?',
            [$optionId, $questionId, $surveyId]
        );

        return false !== $found;
    }

    /**
     * Tells whether a user may write a survey into the given target course (and session): the course must exist,
     * the session (when given) must contain the course, and the user must be a platform admin, a teacher of the
     * course, a coach of the course in that session or a session admin of that session. copy_survey.php used to trust the target
     * posted by the form.
     */
    public static function canCopySurveyTo(int $userId, int $courseId, int $sessionId, bool $isPlatformAdmin, bool $isSessionAdmin = false): bool
    {
        if ($courseId <= 0 || $sessionId < 0 || $userId <= 0) {
            return false;
        }

        $connection = Database::getManager()->getConnection();
        if (false === $connection->fetchOne('SELECT id FROM course WHERE id = ? AND deleted_at IS NULL', [$courseId])) {
            return false;
        }

        if ($sessionId > 0 && false === $connection->fetchOne(
            'SELECT id FROM session_rel_course WHERE session_id = ? AND c_id = ?',
            [$sessionId, $courseId]
        )) {
            return false;
        }

        if ($isPlatformAdmin) {
            return true;
        }

        if (false !== $connection->fetchOne(
            'SELECT id FROM course_rel_user WHERE c_id = ? AND user_id = ? AND status = 1',
            [$courseId, $userId]
        )) {
            return true;
        }

        if ($sessionId <= 0) {
            return false;
        }

        if (false !== $connection->fetchOne(
            'SELECT id FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = 2',
            [$sessionId, $courseId, $userId]
        )) {
            return true;
        }

        // A session admin may write into the sessions he is registered to as session admin (relation_type 4).
        return $isSessionAdmin && false !== $connection->fetchOne(
            'SELECT id FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?',
            [$sessionId, $userId, SessionEntity::SESSION_ADMIN]
        );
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
