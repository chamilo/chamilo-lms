<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\ResourceType;
use Chamilo\CoreBundle\Entity\TrackEExerciseConfirmation;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Event\ExerciseQuestionAnsweredEvent;
use Chamilo\CoreBundle\Helpers\RowLock;
use Chamilo\CoreBundle\Service\Exercise\ExerciseAttemptLogService;
use Chamilo\CourseBundle\Entity\CDocument;
use ChamiloSession as Session;
use Doctrine\Persistence\ObjectRepository;
use Symfony\Component\HttpFoundation\File\UploadedFile;

require_once __DIR__.'/../global.inc.php';
$current_course_tool = TOOL_QUIZ;
$debug = false;
api_protect_course_script(true);
$action = $_REQUEST['a'];
$course_id = api_get_course_int_id();
$session_id = isset($_REQUEST['session_id']) ? (int) $_REQUEST['session_id'] : api_get_session_id();
$course_code = isset($_REQUEST['cidReq']) ? $_REQUEST['cidReq'] : api_get_course_id();
$currentUserId = api_get_user_id();
// Cast once, here: every later use (including the row lock taken before saving an attempt) must
// resolve to the exact same id as this first read, never a different type coercion of it.
$exeId = isset($_REQUEST['exe_id']) ? (int) $_REQUEST['exe_id'] : 0;

switch ($action) {
    case 'get_exercise_by_course':
        $course_id = (isset($_GET['course_id']) && !empty($_GET['course_id'])) ? (int) $_GET['course_id'] : 0;
        $session_id = (!empty($_GET['session_id'])) ? (int) $_GET['session_id'] : 0;
        // The access check above was made for the current course: listing the tests (drafts included) of another
        // course requires being its teacher (or a platform admin).
        if ($course_id !== (int) api_get_course_int_id()
            && !api_is_platform_admin()
            && !CourseManager::isCourseTeacher($currentUserId, $course_id)
        ) {
            api_not_allowed(true);
        }
        $data = [];
        $onlyActiveExercises = !(api_is_platform_admin(true) || api_is_course_admin());
        $results = ExerciseLib::get_all_exercises_for_course_id(
            $course_id,
            $session_id,
            $onlyActiveExercises
        );
        // Close the session as we don't need it any further
        session_write_close();

        if (!empty($results)) {
            foreach ($results as $exercise) {
                $data[] = ['id' => $exercise['id'], 'text' => html_entity_decode($exercise['title'])];
            }
        }

        echo json_encode($data);
        break;
    case 'update_duration':
        if (Session::read('login_as')) {
            if ($debug) {
                error_log("User is 'login as' don't update duration time.");
            }
            exit;
        }

        if (empty($exeId)) {
            if ($debug) {
                error_log('Exe id not provided.');
            }
            exit;
        }

        /** @var Exercise $exerciseInSession */
        $exerciseInSession = Session::read('objExercise');

        if (empty($exerciseInSession)) {
            if ($debug) {
                error_log('Exercise obj not provided.');
            }
            exit;
        }

        // If exercise was updated x seconds before, then don't updated duration.
        $onlyUpdateValue = 10;

        $em = Database::getManager();
        /** @var TrackEExercise $attempt */
        $attempt = $em->getRepository(TrackEExercise::class)->find($exeId);

        if (null === $attempt) {
            if ($debug) {
                error_log("Attempt #$exeId doesn't exists.");
            }
            exit;
        }

        $nowObject = api_get_utc_datetime(null, false, true);
        $now = $nowObject->getTimestamp();
        $exerciseId = $attempt->getQuiz()?->getIid();
        $userId = $attempt->getUser()->getId();

        if ($userId != $currentUserId) {
            if ($debug) {
                error_log("User $currentUserId trying to change time for user $userId");
            }
            exit;
        }

        if ($exerciseInSession->iId !== $exerciseId) {
            if ($debug) {
                error_log('Cannot update, exercise are different.');
            }
            exit;
        }

        if ('incomplete' !== $attempt->getStatus()) {
            if ($debug) {
                error_log('Cannot update exercise is already completed.');
            }
            exit;
        }

        // Check if we are dealing with the same exercise.
        $timeWithOutUpdate = $now - $attempt->getExeDate()->getTimestamp();
        if ($timeWithOutUpdate > $onlyUpdateValue) {
            $key = ExerciseLib::get_time_control_key(
                $exerciseId,
                $attempt->getOrigLpId(),
                $attempt->getOrigLpItemId()
            );
            $durationFromObject = $attempt->getExeDuration();
            $previousTime = Session::read('duration_time_previous');
            // Close the session as we don't need it any further
            session_write_close();

            if (isset($previousTime[$key]) &&
                !empty($previousTime[$key])
            ) {
                $sessionTime = $previousTime[$key];
                $duration = $sessionTime = $now - $sessionTime;
                if (!empty($durationFromObject)) {
                    $duration += $durationFromObject;
                }
                $duration = (int) $duration;
                if (!empty($duration)) {
                    if ($debug) {
                        error_log('Exe_id: #'.$exeId);
                        error_log("Key: $key");
                        error_log("Exercise to update: #$exerciseId of user: #$userId");
                        error_log("Duration time found in DB before update: $durationFromObject");
                        error_log("Current spent time $sessionTime before an update");
                        error_log("Accumulate duration to save in DB: $duration");
                        error_log('End date (UTC) before update: '.$attempt->getExeDate()->format('Y-m-d H:i:s'));
                        error_log('End date (UTC) to be save in DB: '.$nowObject->format('Y-m-d H:i:s'));
                    }
                    $attempt
                        ->setExeDuration($duration)
                        ->setExeDate($nowObject);
                    $em->persist($attempt);
                    $em->flush();
                }
            } else {
                if ($debug) {
                    error_log("Nothing to update, 'duration_time_previous' session not set");
                    error_log("Key: $key");
                }
            }
        } else {
            if ($debug) {
                error_log("Can't update, time was already updated $timeWithOutUpdate seconds ago");
            }
        }

        break;
    case 'get_live_stats':
        if (!api_is_allowed_to_edit(null, true)) {
            break;
        }
        // Close the session as we don't need it any further
        session_write_close();

        // 1. Setting variables needed by jqgrid
        $exercise_id = (int) $_GET['exercise_id'];
        if (!ExerciseLib::exerciseBelongsToCourse($exercise_id, (int) $course_id, (int) api_get_session_id())) {
            break;
        }
        $page = (int) $_REQUEST['page']; //page
        $limit = (int) $_REQUEST['rows']; //quantity of rows
        $sidx = (int) $_REQUEST['sidx']; //index to filter
        $sord = $_REQUEST['sord']; //asc or desc

        if (!in_array($sord, ['asc', 'desc'])) {
            $sord = 'desc';
        }
        // get index row - i.e. user click to sort $sord = $_GET['sord'];
        // get the direction
        if (!$sidx) {
            $sidx = 1;
        }

        $minutes = (int) $_REQUEST['minutes'];
        $since = new DateTime(api_get_utc_datetime(time() - 60 * $minutes));

        $allRows = ExerciseLib::getLiveAttemptRows($exercise_id, $since, $sidx, $sord);
        $count = count($allRows);

        //3. Calculating first, end, etc
        $total_pages = 0;
        if ($count > 0) {
            if (!empty($limit)) {
                $total_pages = ceil($count / $limit);
            }
        }

        if ($page > $total_pages) {
            $page = $total_pages;
        }

        $start = $limit * $page - $limit;
        if ($start < 0) {
            $start = 0;
        }

        $results = $limit > 0 ? array_slice($allRows, $start, $limit) : $allRows;

        $oExe = new Exercise();
        $oExe->read($exercise_id);

        $response = new stdClass();
        $response->page = $page;
        $response->total = $total_pages;
        $response->records = $count;
        $i = 0;

        if (!empty($results)) {
            foreach ($results as $row) {
                $response->rows[$i]['id'] = $row['exe_id'];
                if (!empty($oExe->expired_time)) {
                    $remaining = strtotime($row['start_date']) +
                        ($oExe->expired_time * 60) -
                        strtotime(api_get_utc_datetime(time()));
                    $h = floor($remaining / 3600);
                    $m = floor(($remaining - ($h * 3600)) / 60);
                    $s = ($remaining - ($h * 3600) - ($m * 60));
                    $timeInfo = api_convert_and_format_date(
                            $row['start_date'],
                            DATE_TIME_FORMAT_LONG
                        ).' ['.($h > 0 ? $h.':' : '').sprintf('%02d', $m).':'.sprintf('%02d', $s).']';
                } else {
                    $timeInfo = api_convert_and_format_date(
                        $row['start_date'],
                        DATE_TIME_FORMAT_LONG
                    );
                }
                $array = [
                    htmlspecialchars((string) $row['firstname'], ENT_QUOTES, 'UTF-8'),
                    htmlspecialchars((string) $row['lastname'], ENT_QUOTES, 'UTF-8'),
                    $timeInfo,
                    $row['count_questions'],
                    round($row['score'] * 100).'%',
                ];
                $response->rows[$i]['cell'] = $array;
                $i++;
            }
        }
        echo json_encode($response);
        break;
    case 'update_question_order':
        $course_info = api_get_course_info_by_id($course_id);
        $isAllowedToEdit = api_is_allowed_to_edit(null, true);
        // Close the session as we don't need it any further
        session_write_close();

        $course_id = $course_info['real_id'];
        $exercise_id = isset($_REQUEST['exercise_id']) ? (int) $_REQUEST['exercise_id'] : null;

        if (empty($exercise_id)) {
            return Display::return_message(get_lang('Error'), 'error');
        }
        if ($isAllowedToEdit && ExerciseLib::exerciseBelongsToCourse($exercise_id, (int) $course_id, (int) api_get_session_id())) {
            $new_question_list = $_POST['question_id_list'];
            $TBL_QUESTIONS = Database::get_course_table(TABLE_QUIZ_TEST_QUESTION);
            $counter = 1;
            foreach ($new_question_list as $new_order_id) {
                Database::update(
                    $TBL_QUESTIONS,
                    ['question_order' => $counter],
                    [
                        'question_id = ? AND quiz_id = ? ' => [
                            (int) $new_order_id,
                            $exercise_id,
                        ],
                    ]
                )
                ;
                $counter++;
            }
            echo Display::return_message(get_lang('Saved.'), 'confirmation');
        }
        break;
    case 'add_question_to_reminder':
        /** @var Exercise $objExercise */
        $objExercise = Session::read('objExercise');

        if (empty($objExercise) || empty($exeId)) {
            echo 0;
            exit;
        }

        // The attempt must belong to the current user.
        $reminderStatInfo = $objExercise->get_stat_track_exercise_info_by_exe_id($exeId);
        if (empty($reminderStatInfo)
            || (int) $reminderStatInfo['exe_user_id'] !== (int) $currentUserId
            // In a finished attempt, the list holds the questions the teacher has to correct.
            || 'incomplete' !== $reminderStatInfo['status']
        ) {
            echo 0;
            exit;
        }
            $option = isset($_GET['option']) ? $_GET['option'] : '';
            switch ($option) {
                case 'add_all':
                    $questionListInSession = Session::read('questionList');
                    // Close the session as we don't need it any further
                    session_write_close();

                    $objExercise->addAllQuestionToRemind($exeId, $questionListInSession);
                    break;
                case 'remove_all':
                    // Close the session as we don't need it any further
                    session_write_close();

                    $objExercise->removeAllQuestionToRemind($exeId);
                    break;
                default:
                    $objExercise->editQuestionToRemind(
                        $exeId,
                        $_REQUEST['question_id'],
                        $_REQUEST['action']
                    );
                    break;
            }
        echo 1;
        exit;
        break;
    case 'check_answers':
        if (false === api_is_allowed_to_session_edit()) {
            echo 'error';
            exit;
        }

        /** @var Exercise $objExercise */
        $objExercise = Session::read('objExercise');
        $questionList = Session::read('questionList');
        $exeId = Session::read('exe_id');

        // If exercise or question is not set then exit.
        if (empty($questionList) || empty($objExercise)) {
            echo 'error';
            exit;
        }

        $statInfo = $objExercise->get_stat_track_exercise_info_by_exe_id($exeId);

        echo Display::page_subheader(get_lang('Questions to be reviewed'));
        echo $objExercise->getReminderTable($questionList, $statInfo, true);
        break;
    case 'save_question_description':
        if (!api_get_configuration_value('allow_quick_question_description_popup')) {
            exit;
        }
        if (!api_is_allowed_to_edit(null, true)) {
            exit;
        }

        /** @var \Exercise $objExercise */
        $objExercise = Session::read('objExercise');
        if (empty($objExercise)) {
            exit;
        }
        // Close the session as we don't need it any further
        session_write_close();

        $questionId = isset($_REQUEST['question_id']) ? (int) $_REQUEST['question_id'] : null;
        $image = isset($_REQUEST['image']) ? $_REQUEST['image'] : '';

        $questionList = $objExercise->getQuestionList();

        if (!in_array($questionId, $questionList)) {
            echo '0';
            exit;
        }

        $em = Database::getManager();
        $repo = $em->getRepository(CQuizQuestion::class);
        /** @var CQuizQuestion $question */
        $question = $repo->find($questionId);
        if (null !== $question) {
            $question->setDescription('<img src="'.$image.'" />');
            $em->persist($question);
            $em->flush();
            echo 1;
            exit;
        }
        echo 0;
        exit;
        break;
    case 'save_exercise_by_now':
        header('Content-Type: application/json');
        $course_info = api_get_course_info_by_id($course_id);
        $course_id = $course_info['real_id'];
        // The permission below is about the session of the request, so the answers go to that one only.
        $session_id = api_get_session_id();

        // Use have permissions to edit exercises results now?
        if (false === api_is_allowed_to_session_edit()) {
            echo json_encode(['error' => true]);
            if ($debug) {
                error_log(
                    'Exercises attempt '.$exeId.': Failed saving question(s) in course/session '.
                    $course_id.'/'.$session_id.
                    ': The user ('.api_get_user_id().') does not have the permission to access this session now'
                );
            }
            exit;
        }
        // "all" or "simple" strings means that there's one or all questions exercise type
        $type = isset($_REQUEST['type']) ? $_REQUEST['type'] : null;

        // Questions choices.
        $choice = isset($_REQUEST['choice']) ? $_REQUEST['choice'] : [];

        // certainty degree choice
        $choiceDegreeCertainty = $_REQUEST['choiceDegreeCertainty'] ?? [];

        // Hot spot coordinates from all questions.
        $hot_spot_coordinates = isset($_REQUEST['hotspot']) ? $_REQUEST['hotspot'] : [];

        // There is a reminder?
        $remind_list = isset($_REQUEST['remind_list']) && !empty($_REQUEST['remind_list'])
            ? array_keys($_REQUEST['remind_list']) : [];

        // Needed in manage_answer.
        $learnpath_id = isset($_REQUEST['learnpath_id']) ? (int) $_REQUEST['learnpath_id'] : 0;
        $learnpath_item_id = isset($_REQUEST['learnpath_item_id']) ? (int) $_REQUEST['learnpath_item_id'] : 0;

        if ($debug) {
            error_log("exe_id = $exeId");
            error_log("type = $type");
            error_log('choice = '.print_r($choice, 1).' ');
            error_log('hot_spot_coordinates = '.print_r($hot_spot_coordinates, 1));
            error_log('remind_list = '.print_r($remind_list, 1));
            error_log('--------------------------------');
        }

        /** @var Exercise $objExercise */
        $objExercise = Session::read('objExercise');

        // Question info.
        $question_id = isset($_REQUEST['question_id']) ? (int) $_REQUEST['question_id'] : null;
        $question_list = Session::read('questionList');

        // If exercise or question is not set then exit.
        if (empty($question_list) || empty($objExercise)) {
            echo json_encode(['error' => true]);
            if ($debug) {
                if (empty($question_list)) {
                    error_log('question_list is empty');
                }
                if (empty($objExercise)) {
                    error_log('objExercise is empty');
                }
            }
            exit;
        }

        // Getting information of the current exercise.
        $exercise_stat_info = $objExercise->get_stat_track_exercise_info_by_exe_id($exeId);

        // The attempt must exist and belong to the current user.
        if (empty($exercise_stat_info) || (int) $exercise_stat_info['exe_user_id'] !== (int) $currentUserId) {
            echo json_encode(['error' => true]);
            if ($debug) {
                error_log("User $currentUserId cannot save attempt #$exeId: not found or not the owner");
            }
            exit;
        }

        if (!$objExercise->canSaveAnswersInAttempt($exercise_stat_info)) {
            // The page goes to the results when its attempt is finished or has no time left.
            echo json_encode(['error' => true, 'closed' => $objExercise->isAttemptOfRequest($exercise_stat_info)]);
            if ($debug) {
                error_log(
                    "Attempt #$exeId refused: status '{$exercise_stat_info['status']}', test {$exercise_stat_info['exe_exo_id']},".
                    " course {$exercise_stat_info['c_id']}, session {$exercise_stat_info['session_id']},".
                    " limit {$exercise_stat_info['expired_time_control']}"
                );
            }
            exit;
        }

        // The PHP session holds the questions of the attempt opened last, which may be another one.
        if (!empty($exercise_stat_info['data_tracking'])) {
            $question_list = array_map('intval', explode(',', $exercise_stat_info['data_tracking']));
        }

        // Lock the attempt row for the rest of this request: the check above reads without locking,
        // so two concurrent requests for the same exe_id could otherwise both pass it, then both
        // delete/rewrite the attempt's answers before either one's final save landed. Taking the
        // lock now, before any destructive write (delete_attempt/manage_answer) below, and only
        // committing once everything succeeded, makes the whole save atomic: if this request later
        // aborts for any reason, exiting with the transaction uncommitted rolls back every write it
        // made, instead of leaving the attempt half-rewritten.
        $lockConnection = Container::getEntityManager()->getConnection();
        $lockConnection->beginTransaction();
        // $exeId was already cast to int where first read, so this lock and the ORM re-fetch
        // just below are guaranteed to resolve to the same row. Fail closed immediately if the row is
        // gone (e.g. deleted by a concurrent request that won its own race), rather than relying only
        // on attemptCanBeSaved() further down to notice an empty re-fetch.
        $lockedId = $lockConnection->fetchOne('SELECT exe_id FROM track_e_exercises WHERE exe_id = ?'.RowLock::forUpdate($lockConnection), [$exeId]);
        if (false === $lockedId) {
            $lockConnection->rollBack();
            echo json_encode(['error' => true]);
            if ($debug) {
                error_log("User $currentUserId cannot save attempt #$exeId: attempt no longer exists");
            }
            exit;
        }
        // Re-fetch the full row now that it is locked: everything computed below (score, LP ids,
        // duration, data_tracking...) must come from this fresh read, never from the unlocked one
        // above, which a concurrent request could have changed in the meantime.
        $exercise_stat_info = $objExercise->get_stat_track_exercise_info_by_exe_id($exeId);
        if (!ExerciseLib::attemptCanBeSaved(
            $exercise_stat_info,
            (int) $objExercise->getId(),
            (int) $course_id,
            (int) api_get_session_id(),
            (int) $currentUserId,
            $question_list
        )) {
            $lockConnection->rollBack();
            echo json_encode(['error' => true, 'closed' => true]);
            if ($debug) {
                error_log("User $currentUserId cannot save attempt #$exeId: attempt was finalized concurrently");
            }
            exit;
        }

        $exercise_id = $exercise_stat_info['exe_exo_id'];
        $attemptList = [];

        // First time here we create an attempt (getting the exe_id).
        if (!empty($exercise_stat_info)) {
            // We know the user we get the exe_id.
            $exeId = $exercise_stat_info['exe_id'];
            $total_score = $exercise_stat_info['score'];

            // Getting the list of attempts
            $attemptList = Event::getAllExerciseEventByExeId($exeId);
        }

        // No exe id? Can't save answer.
        if (empty($exeId)) {
            // Fires an error.
            echo json_encode(['error' => true]);
            if ($debug) {
                error_log('exe_id is empty');
            }
            exit;
        }

        Session::write('exe_id', $exeId);

        $attemptLogManager = Container::getEntityManager();
        $attemptForLog = $attemptLogManager->find(TrackEExercise::class, (int) $exeId);
        $attemptLogService = null;
        if ($attemptForLog instanceof TrackEExercise
            && (int) $attemptForLog->getUser()->getId() === (int) $currentUserId
            && (int) $attemptForLog->getCourse()->getId() === (int) $course_id
            && (int) ($attemptForLog->getSession()?->getId() ?? 0) === (int) $session_id
            && (int) ($attemptForLog->getQuiz()?->getIid() ?? 0) === (int) $exercise_id
        ) {
            $attemptLogService = new ExerciseAttemptLogService($attemptLogManager);
        }

        // Updating Reminder algorithm.
        if (ONE_PER_PAGE == $objExercise->type) {
            $bd_reminder_list = explode(',', $exercise_stat_info['questions_to_check']);
            if (empty($remind_list)) {
                $remind_list = $bd_reminder_list;
                $new_list = [];
                foreach ($bd_reminder_list as $item) {
                    if ($item != $question_id) {
                        $new_list[] = $item;
                    }
                }
                $remind_list = $new_list;
            } else {
                if (isset($remind_list[0])) {
                    if (!in_array($remind_list[0], $bd_reminder_list)) {
                        array_push($bd_reminder_list, $remind_list[0]);
                    }
                    $remind_list = $bd_reminder_list;
                }
            }
        }

        // Getting the total weight if the request is simple.
        $total_weight = 0;
        if ('simple' === $type) {
            foreach ($question_list as $my_question_id) {
                $objQuestionTmp = Question::read($my_question_id, $objExercise->course);
                $total_weight += $objQuestionTmp->selectWeighting();
            }
        }
        unset($objQuestionTmp);
        if ($debug) {
            error_log('Starting questions loop in save_exercise_by_now');
        }

        $now = time();
        if ('all' === $type) {
            // Check we have at least one non-empty answer in the array
            // provided by the user's click on the "Finish test" button.
            $atLeastOneAnswer = false;
            foreach ($question_list as $my_question_id) {
                if (!empty($choice[$my_question_id])) {
                    $atLeastOneAnswer = true;
                    break;
                }
            }
            if (!$atLeastOneAnswer) {
                // Check if time is over.
                if (0 != $objExercise->expired_time) {
                    $clockExpiredTime = ExerciseLib::get_session_time_control_key(
                        $objExercise->id,
                        $learnpath_id,
                        $learnpath_item_id
                    );
                    if (!empty($clockExpiredTime)) {
                        $timeLeft = api_strtotime($clockExpiredTime, 'UTC') - $now;
                        if ($timeLeft <= 0) {
                            // There's no time, but still no answers ...
                            echo json_encode(['ok' => true, 'savedAnswerMessage' => '']);
                            exit;
                        }
                    }
                }
                error_log(
                    'In '.__FILE__.'::action save_exercise_by_now,'.
                    ' from user '.api_get_user_id().
                    ' for track_e_exercises.exe_id = '.$exeId.
                    ', we received an empty set of answers.'.
                    'Preventing submission to avoid overwriting w/ null.'
                );
                echo json_encode(['error' => true]);
                exit;
            }
        }

        // Looping the question list from database (not from the user answer)
        foreach ($question_list as $my_question_id) {
            if ('simple' === $type && $question_id != $my_question_id) {
                if ($debug) {
                    error_log('Skipping question '.$my_question_id.' in single-question save action');
                }
                continue;
            }

            $my_choice = isset($choice[$my_question_id]) ? $choice[$my_question_id] : null;

            $objQuestionTmp = Question::read($my_question_id, $objExercise->course);

            $myChoiceDegreeCertainty = null;
            if (MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY === $objQuestionTmp->type) {
                if (isset($choiceDegreeCertainty[$my_question_id])) {
                    $myChoiceDegreeCertainty = $choiceDegreeCertainty[$my_question_id];
                }
            }
            if ($objQuestionTmp->type === UPLOAD_ANSWER) {
                $my_choice = 'assets:' . count($uploadAnswerAssetIds[$my_question_id] ?? []);
            }
            // Getting free choice data.
            if (in_array($objQuestionTmp->type, [FREE_ANSWER, ORAL_EXPRESSION])) {
                if ('all' === $type) {
                    $my_choice = $_REQUEST['free_choice'][$my_question_id] ?? $my_choice;
                } elseif ('simple' === $type && isset($_REQUEST['free_choice'][$my_question_id]) && $_REQUEST['free_choice'][$my_question_id] !== '') {
                    $my_choice = $_REQUEST['free_choice'][$my_question_id];
                }
                if (is_string($my_choice)) {
                    $my_choice = trim($my_choice);
                }
            }

            if ('all' === $type) {
                // If saving the whole exercise (not only one question),
                // record the sum of individual max scores (called
                // "exe_weighting" in track_e_exercises)
                $total_weight += $objQuestionTmp->selectWeighting();
            }

            // This variable came from exercise_submit_modal.php.
            $hotspot_delineation_result = null;
            if (isset($_SESSION['hotspot_delineation_result']) &&
                isset($_SESSION['hotspot_delineation_result'][$objExercise->getId()])
            ) {
                $hotspot_delineation_result = $_SESSION['hotspot_delineation_result'][$objExercise->getId()][$my_question_id];
            }

            if ('simple' === $type) {
                // Getting old attempt in order to decrease the total score.
                $old_result = $objExercise->manage_answer(
                    $exeId,
                    $my_question_id,
                    null,
                    'exercise_show',
                    [],
                    false,
                    true,
                    false,
                    $objExercise->selectPropagateNeg()
                );
                // Removing old score.
                $total_score = $total_score - $old_result['score'];
            }

            $questionDuration = 0;
            if ('true' === api_get_setting('exercise.allow_time_per_question')) {
                $extraFieldValue = new ExtraFieldValue('question');
                $value = $extraFieldValue->get_values_by_handler_and_field_variable($objQuestionTmp->iid, 'time');
                if (!empty($value) && isset($value['value']) && !empty($value['value'])) {
                    $questionDuration = Event::getAttemptQuestionDuration($exeId, $objQuestionTmp->iid);
                    if (empty($questionDuration)) {
                        echo json_encode(['error' => true]);
                        if ($debug) {
                            error_log("Question duration = 0, in exeId: $exeId, question_id: $my_question_id");
                        }
                        exit;
                    }
                }
            }
            // Deleting old attempt.
            if (isset($attemptList) && !empty($attemptList[$my_question_id])) {
                if ($debug) {
                    error_log("delete_attempt exe_id : $exeId, my_question_id: $my_question_id");
                }
                Event::delete_attempt(
                    $exeId,
                    api_get_user_id(),
                    $course_id,
                    $session_id,
                    $my_question_id
                );
                if (in_array($objQuestionTmp->type, [HOT_SPOT, HOT_SPOT_COMBINATION])) {
                    Event::delete_attempt_hotspot(
                        $exeId,
                        api_get_user_id(),
                        $course_id,
                        $session_id,
                        $my_question_id
                    );
                }

                if (isset($attemptList[$my_question_id]) &&
                    isset($attemptList[$my_question_id]['marks'])
                ) {
                    $total_score -= $attemptList[$my_question_id]['marks'];
                }
            }

            // We're inside *one* question. Go through each possible answer for this question
            if (MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY === $objQuestionTmp->type) {
                $myChoiceTmp = [];
                $myChoiceTmp['choice'] = $my_choice;
                $myChoiceTmp['choiceDegreeCertainty'] = $myChoiceDegreeCertainty;
                $result = $objExercise->manage_answer(
                    $exeId,
                    $my_question_id,
                    $myChoiceTmp,
                    'exercise_result',
                    $hot_spot_coordinates,
                    true,
                    false,
                    false,
                    $objExercise->selectPropagateNeg(),
                    $hotspot_delineation_result,
                    true,
                    false,
                    false,
                    $questionDuration
                );
            } else {
                $result = $objExercise->manage_answer(
                    $exeId,
                    $my_question_id,
                    $my_choice,
                    'exercise_result',
                    $hot_spot_coordinates,
                    true,
                    false,
                    false,
                    $objExercise->selectPropagateNeg(),
                    $hotspot_delineation_result,
                    true,
                    false,
                    false,
                    $questionDuration
                );
            }

            //  Adding the new score.
            $total_score += $result['score'];

            if ($debug) {
                error_log("total_score: $total_score ");
                error_log("total_weight: $total_weight ");
            }

            $duration = 0;
            if ('all' == $type) {
                $exercise_stat_info = $objExercise->get_stat_track_exercise_info_by_exe_id($exeId);
            }

            $key = ExerciseLib::get_time_control_key(
                $exercise_id,
                $exercise_stat_info['orig_lp_id'],
                $exercise_stat_info['orig_lp_item_id']
            );

            $durationTime = Session::read('duration_time');
            if (isset($durationTime[$key]) && !empty($durationTime[$key])) {
                if ($debug) {
                    error_log('Session time :'.$durationTime[$key]);
                }
                $duration = $now - $durationTime[$key];
                if (!empty($exercise_stat_info['exe_duration'])) {
                    $duration += $exercise_stat_info['exe_duration'];
                }
                $duration = (int) $duration;
            } else {
                if (!empty($exercise_stat_info['exe_duration'])) {
                    $duration = $exercise_stat_info['exe_duration'];
                }
            }

            if ($debug) {
                error_log('duration to save in DB:'.$duration);
            }

            Session::write('duration_time', [$key => $now]);
            // updateEventExercise() only writes while the row is still 'incomplete' at that exact
            // moment: false means a concurrent request already finalized it (e.g. the result page),
            // so this save must stop instead of keeping on scoring a now-closed attempt.
            if (!Event::updateEventExercise(
                $exeId,
                $objExercise->getId(),
                $total_score,
                $total_weight,
                $session_id,
                $exercise_stat_info['orig_lp_id'],
                $exercise_stat_info['orig_lp_item_id'],
                $exercise_stat_info['orig_lp_item_view_id'],
                $duration,
                $question_list,
                'incomplete',
                $remind_list
            )) {
                $lockConnection->rollBack();
                echo json_encode(['error' => true]);
                if ($debug) {
                    error_log("User $currentUserId cannot save attempt #$exeId: attempt was finalized concurrently");
                }
                exit;
            }

            if ('true' === api_get_setting('exercise.allow_time_per_question')) {
                $questionStart = Session::read('question_start', []);
                if (!empty($questionStart)) {
                    if (isset($questionStart[$my_question_id])) {
                        unset($questionStart[$my_question_id]);
                    }
                    array_filter($questionStart);
                    Session::write('question_start', $questionStart);
                }
            }

            Container::getEventDispatcher()->dispatch(
                new ExerciseQuestionAnsweredEvent(
                    [
                        'exe_id' => (int) $exeId,
                        'exercise' => [
                            'id' => $objExercise->id,
                            'title' => $objExercise->selectTitle(true),
                        ],
                        'question' => [
                            'id' => (int) $my_question_id,
                            'weight' => (float) $result['weight'],
                        ],
                    ]
                ),
                Events::EXERCISE_QUESTION_ANSWERED
            );

            if (null !== $attemptLogService) {
                $attemptLogService->record(
                    $attemptForLog,
                    (int) $my_question_id,
                    'saved',
                    [
                        'choice' => $my_choice,
                        'degreeCertainty' => $myChoiceDegreeCertainty,
                        'hotspot' => $hot_spot_coordinates[$my_question_id] ?? null,
                    ],
                    (int) $questionDuration,
                );
            }

            // Destruction of the Question object
            unset($objQuestionTmp);
            if ($debug) {
                error_log('---------- end question ------------');
            }
        } // end foreach question_list
        if (null !== $attemptLogService) {
            $attemptLogManager->flush();
        }

        if ($debug) {
            error_log('Finished questions loop in save_exercise_by_now');
        }
        $questionsCount = count(explode(',', $exercise_stat_info['data_tracking']));
        $savedAnswersCount = $objExercise->countUserAnswersSavedInExercise($exeId);

        // Everything saved successfully: release the row lock taken above by committing. Every exit
        // before this point left the transaction uncommitted, which rolled back any partial write.
        $lockConnection->commit();

        if ($savedAnswersCount !== $questionsCount) {
            $savedQuestionsMessage = Display::span(
                sprintf(get_lang('%d / %d answers saved.'), $savedAnswersCount, $questionsCount),
                ['class' => 'text-warning']
            );
        } else {
            $savedQuestionsMessage = Display::span(
                sprintf(get_lang('%d / %d answers saved.'), $savedAnswersCount, $questionsCount),
                ['class' => 'text-success']
            );
        }

        if ('all' === $type) {
            if ($debug) {
                error_log("result: ok - all");
                error_log(" ------ end ajax call ------- ");
            }
            echo json_encode(['ok' => true, 'savedAnswerMessage' => $savedQuestionsMessage]);
            exit;
        }

        if (ONE_PER_PAGE == $objExercise->type) {
            if ($debug) {
                error_log('result: one_per_page');
                error_log(' ------ end ajax call ------- ');
            }
            echo json_encode(['type' => 'one_per_page', 'savedAnswerMessage' => $savedQuestionsMessage]);
            exit;
        }
        if ($debug) {
            error_log('result: ok');
            error_log(' ------ end ajax call ------- ');
        }
        echo json_encode(['ok' => true, 'savedAnswerMessage' => $savedQuestionsMessage]);
        break;
    case 'show_question':
        $isAllowedToEdit = api_is_allowed_to_edit(null, true, false, false);

        if (!$isAllowedToEdit) {
            api_not_allowed(true);
            exit;
        }

        $questionId = isset($_GET['question']) ? (int) $_GET['question'] : 0;
        $exerciseId = isset($_REQUEST['exercise']) ? (int) $_REQUEST['exercise'] : 0;

        if (!$questionId || !$exerciseId) {
            break;
        }

        // Exercise::read() and Question::read() do not scope by course.
        if (!ExerciseLib::exerciseBelongsToCourse($exerciseId, (int) $course_id, (int) api_get_session_id())
            || !ExerciseLib::questionBelongsToCourse($questionId, (int) $course_id, (int) api_get_session_id())
        ) {
            api_not_allowed(true);
        }

        $objExercise = new Exercise();
        $objExercise->read($exerciseId);
        $objQuestion = Question::read($questionId);
        $id = '';
        if ('true' === api_get_setting('exercise.show_question_id')) {
            $id = '<small class="text-muted">#'.$objQuestion->course['code'].'-'.$objQuestion->iid.'</small><br>';
        }
        echo $id;
        echo '<p class="lead">'.$objQuestion->get_question_type_name().'</p>';
        if (FILL_IN_BLANKS === $objQuestion->type) {
            echo '<script>
                $(function() {
                    $(".selectpicker").selectpicker({});
                });
            </script>';
        }

        // Allows render MathJax elements in a ajax call
        if ('true' === api_get_setting('include_asciimathml_script')) {
            echo '<script> MathJax.Hub.Queue(["Typeset",MathJax.Hub]);</script>';
        }

        ExerciseLib::showQuestion(
            $objExercise,
            $questionId,
            false,
            null,
            null,
            false,
            true,
            false,
            true,
            true
        );
        break;
    case 'get_quiz_embeddable':
        $exercises = ExerciseLib::get_all_exercises_for_course_id(
            api_get_course_int_id(),
            api_get_session_id(),
            false
        );
        // Close the session as we don't need it any further
        session_write_close();

        $exercises = array_filter(
            $exercises,
            function (array $exercise) {
                return ExerciseLib::isQuizEmbeddable($exercise);
            }
        );

        $result = [];

        $codePath = api_get_path(WEB_CODE_PATH);

        foreach ($exercises as $exercise) {
            $title = Security::remove_XSS(api_html_entity_decode($exercise['title']));

            $result[] = [
                'id' => $exercise['iid'],
                'title' => strip_tags($title),
            ];
        }

        header('Content-Type: application/json');
        echo json_encode($result);
        break;
    case 'browser_test':
        // Close the session as we don't need it any further
        session_write_close();
        $quizCheckButtonEnabled = ('true' === api_get_setting('exercise.quiz_check_button_enable'));

        if ($quizCheckButtonEnabled) {
            if (isset($_POST['sleep'])) {
                sleep(2);
            }

            echo 'ok';
        }

        break;
    case 'quiz_confirm_saved_answers':
        if ('true' !== api_get_setting('exercise.quiz_confirm_saved_answers')) {
            break;
        }

        $trackConfirmationId = isset($_POST['tc_id']) ? (int) $_POST['tc_id'] : 0;
        $cId = api_get_course_int_id();
        $sessionId = api_get_session_id();
        $userId = api_get_user_id();
        $confirmed = !empty($_POST['quiz_confirm_saved_answers_check']);
        // Close the session as we don't need it any further
        session_write_close();

        $em = Database::getManager();
        $repo = $em->getRepository(TrackEExerciseConfirmation::class);

        try {
            if (!$trackConfirmationId) {
                throw new Exception(get_lang('An error occurred.'));
            }

            /** @var TrackEExerciseConfirmation $trackConfirmation */
            $trackConfirmation = $repo->findOneBy(
                [
                    'id' => $trackConfirmationId,
                    'userId' => $userId,
                    'courseId' => $cId,
                    'sessionId' => $sessionId,
                ],
                ['createdAt' => 'DESC']
            );

            if (!$trackConfirmation) {
                throw new Exception(get_lang('Not found'));
            }

            $trackConfirmation
                ->setConfirmed($confirmed)
                ->setUpdatedAt(api_get_utc_datetime(null, false, true));

            $em->persist($trackConfirmation);
            $em->flush();

            http_response_code(200);
        } catch (Exception $exception) {
            http_response_code(500);

            echo Display::return_message($exception->getMessage(), 'error');
        }

        break;
    case 'sign_attempt':
        api_block_anonymous_users();

        if (!class_exists('ExerciseSignaturePlugin') || !ExerciseSignaturePlugin::create()->isEnabled()) {
            echo 'Exercise signature is not available.';
            exit;
        }

        $postedExeId = isset($_POST['exe_id']) ? (int) $_POST['exe_id'] : 0;
        if (empty($postedExeId) && isset($_GET['exe_id'])) {
            $postedExeId = (int) $_GET['exe_id'];
        }
        if (!empty($postedExeId)) {
            $exeId = $postedExeId;
        }

        $file = '';
        if (isset($_POST['file']) && is_string($_POST['file'])) {
            $file = $_POST['file'];
        } elseif (isset($_REQUEST['file']) && is_string($_REQUEST['file'])) {
            $file = $_REQUEST['file'];
        }

        if (empty($exeId)) {
            echo 'Missing exercise attempt id.';
            exit;
        }

        if (empty($file)) {
            echo 'Missing signature image.';
            exit;
        }

        // Close the session before processing the signature.
        session_write_close();

        $track = ExerciseLib::get_exercise_track_exercise_info((int) $exeId);
        // Only the owner can sign an attempt, in the current course.
        if (empty($track)
            || (int) $track['exe_user_id'] !== (int) $currentUserId
            || (int) $track['c_id'] !== (int) $course_id
        ) {
            echo 'Exercise attempt was not found.';
            exit;
        }

        if (method_exists('ExerciseSignaturePlugin', 'saveSignatureWithReason')) {
            $result = ExerciseSignaturePlugin::saveSignatureWithReason($currentUserId, $track, $file);
            if (!empty($result['success'])) {
                echo 1;
                exit;
            }

            echo !empty($result['message']) ? $result['message'] : 'The signature could not be saved.';
            break;
        }

        $result = ExerciseSignaturePlugin::saveSignature($currentUserId, $track, $file);
        if ($result) {
            echo 1;
            exit;
        }

        echo 'The signature could not be saved.';
        break;
    case 'upload_answer':
        api_block_anonymous_users();

        $questionId = isset($_REQUEST['question_id']) ? (int) $_REQUEST['question_id'] : 0;
        if (!$questionId) {
            echo json_encode(['files' => [], 'error' => 'Missing question_id']);
            exit;
        }

        // Chunk upload "send" phase
        if (isset($_REQUEST['chunkAction']) && 'send' === $_REQUEST['chunkAction']) {
            if (!empty($_FILES)) {
                $tempDirectory = api_get_path(SYS_ARCHIVE_PATH);
                $files = $_FILES['files'];
                $fileList = [];
                foreach ($files as $name => $array) {
                    foreach ($array as $i => $data) {
                        $fileList[$i][$name] = $data;
                    }
                }
                foreach ($fileList as $file) {
                    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
                        continue;
                    }
                    $safeBaseName = basename((string) ($file['name'] ?? 'file.bin'));
                    $tmpFile = 'exa_'.$currentUserId.'_'.$questionId.'_'.disable_dangerous_file(api_replace_dangerous_char($safeBaseName));
                    $chunkPath = $tempDirectory.$tmpFile;
                    if (!Security::check_abs_path($chunkPath, $tempDirectory)) {
                        http_response_code(400);
                        echo json_encode(['files' => [], 'errorStatus' => 1, 'error' => 'Invalid file path']);
                        exit;
                    }

                    $courseQuota = (int) DocumentManager::get_course_quota();
                    $maxUploadSize = min($courseQuota > 0 ? $courseQuota : 50 * 1024 * 1024, 100 * 1024 * 1024);
                    $existingSize = is_file($chunkPath) ? (int) filesize($chunkPath) : 0;
                    $chunkSize = (int) filesize($file['tmp_name']);
                    if ($existingSize + $chunkSize > $maxUploadSize) {
                        @unlink($chunkPath);
                        http_response_code(413);
                        echo json_encode(['files' => [], 'errorStatus' => 1, 'error' => 'File exceeds maximum allowed size']);
                        exit;
                    }

                    $stream = fopen($file['tmp_name'], 'rb');
                    if (false !== $stream) {
                        file_put_contents($chunkPath, $stream, FILE_APPEND | LOCK_EX);
                        fclose($stream);
                    }
                }
            }
            echo json_encode(['files' => $_FILES, 'errorStatus' => 0]);
            exit;
        }

        if (!empty($_FILES)) {
            $files = $_FILES['files'];
            $fileList = [];
            foreach ($files as $name => $array) {
                foreach ($array as $i => $data) {
                    $fileList[$i][$name] = $data;
                }
            }

            $resultList = [];

            $em = Container::getEntityManager();

            /** @var ObjectRepository<ResourceType> $resourceTypeRepo */
            $resourceTypeRepo = $em->getRepository(ResourceType::class);

            /** @var ResourceType|null $resourceType */
            $resourceType = $resourceTypeRepo->findOneBy(['title' => 'attempt_file']);
            if (null === $resourceType) {
                echo json_encode(['files' => [], 'error' => 'Missing ResourceType \"attempt_file\"']);
                exit;
            }

            $resourceNodeRepo = Container::getResourceNodeRepository();
            $basePath = rtrim(api_get_path(WEB_PATH), '/');

            foreach ($fileList as $file) {
                $originalName = api_replace_dangerous_char(
                    disable_dangerous_file($file['name'] ?? 'file.bin')
                );
                $tmpPath = $file['tmp_name'];

                if (isset($_REQUEST['chunkAction']) && 'done' === $_REQUEST['chunkAction']) {
                    $tempDirectory = api_get_path(SYS_ARCHIVE_PATH);
                    $safeBaseName = basename((string) ($file['name'] ?? $originalName));
                    $chunkName = 'exa_'.$currentUserId.'_'.$questionId.'_'.disable_dangerous_file(api_replace_dangerous_char($safeBaseName));
                    $tmpPath = $tempDirectory.$chunkName;
                    if (!Security::check_abs_path($tmpPath, $tempDirectory) || !is_file($tmpPath)) {
                        continue;
                    }
                }

                $uploadedFile = new UploadedFile(
                    $tmpPath,
                    $originalName,
                    $file['type'] ?? 'application/octet-stream',
                    $file['error'] ?? UPLOAD_ERR_OK,
                    true
                );

                $node = new ResourceNode();
                $node->setTitle($originalName);
                $node->setResourceType($resourceType);
                // The uploader reads the file back until it is attached to the attempt.
                $node->setCreator(api_get_user_entity($currentUserId));
                $em->persist($node);

                $resourceFile = new ResourceFile();
                $resourceFile->setResourceNode($node);
                $resourceFile->setFile($uploadedFile);
                $em->persist($resourceFile);

                $em->flush();

                if (isset($_REQUEST['chunkAction']) && 'done' === $_REQUEST['chunkAction']) {
                    @unlink($tmpPath);
                }

                $key     = 'upload_answer_assets_'.$questionId;
                $current = (array) ChamiloSession::read($key);
                $current[] = (int) $node->getId();
                ChamiloSession::write($key, array_values(array_unique($current)));

                $relativeUrl = '';
                try {
                    $relativeUrl = $resourceNodeRepo->getResourceFileUrl($node);
                } catch (\Throwable $e) {
                    $relativeUrl = '';
                }

                $url = $relativeUrl ? $basePath.$relativeUrl : '';

                $resultList[] = [
                    'name'     => api_htmlentities($originalName),
                    'asset_id' => (string) $node->getId(),
                    'url'      => $url,
                    'size'     => isset($file['size']) ? \Chamilo\CoreBundle\Helpers\FormatHelper::formatFileSize((int) $file['size']) : '',
                    'type'     => api_htmlentities($file['type'] ?? ''),
                    'result'   => Display::return_icon('accept.png', get_lang('Uploaded')),
                ];
            }

            echo json_encode(['files' => $resultList]);
            exit;
        }

        echo json_encode(['files' => [], 'error' => 'No files']);
        exit;
    case 'audio-recording-help':
        // Close the session as we don't need it any further
        session_write_close();

        $content = get_lang('While recording, you can pause whenever you want. If you are not satisfied, register again. This will overwrite the previous version. Satisfied ? To send the recording to your teacher, click on “Stop recording” then select “End exercise”. The teacher will be able to listen to your recording and give you feedback! All your transmitted recordings can be viewed on the exercise home page.');

        $html = '
        <div class="audio-recorder-info">
        <i class="mdi mdi-microphone" style="font-size: 24px;"></i>
        <p>' . htmlspecialchars($content) . '</p>
        </div>';

        echo $html;
        break;
    case 'list_aiken_documents':
        header('Content-Type: application/json');

        if (!api_is_allowed_to_edit(null, true)) {
            echo json_encode(['documents' => [], 'error' => 'Forbidden']);
            exit;
        }

        // Close the session as we don't need it any further
        session_write_close();

        $courseId = api_get_course_int_id();
        if (empty($courseId)) {
            echo json_encode(['documents' => []]);
            exit;
        }

        $em = Database::getManager();

        $qb = $em->createQueryBuilder();
        $qb
            ->select('DISTINCT d')
            ->from(CDocument::class, 'd')
            ->innerJoin('d.resourceNode', 'rn')
            ->innerJoin('rn.resourceFiles', 'rf')
            ->innerJoin('rn.resourceLinks', 'rl')
            ->where('d.filetype = :fileType')
            ->andWhere('IDENTITY(rl.course) = :courseId')
            ->setParameter('fileType', 'file')
            ->setParameter('courseId', (int) $courseId)
            ->orderBy('d.iid', 'DESC')
        ;

        $documents = [];
        $results = $qb->getQuery()->getResult();

        foreach ($results as $doc) {
            if (!$doc instanceof CDocument) {
                continue;
            }

            $node = $doc->getResourceNode();
            if (null === $node) {
                continue;
            }

            $files = $node->getResourceFiles();
            if ($files->isEmpty()) {
                continue;
            }

            /** @var ResourceFile|null $file */
            $file = $files->first();
            if (null === $file) {
                continue;
            }

            $filename = (string) $file->getOriginalName();
            $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

            // Aiken from document currently supports PDF/TXT in the backend flow.
            if (!in_array($extension, ['pdf', 'txt'], true)) {
                continue;
            }

            $title = trim((string) $node->getTitle());
            if ('' === $title) {
                $title = $filename;
            }

            $documents[] = [
                'document_id' => (int) $doc->getIid(),
                'resource_file_id' => (int) $file->getId(),
                'resource_node_id' => (int) $node->getId(),
                'title' => $title,
                'filename' => $filename,
                'mime_type' => (string) $file->getMimeType(),
                'extension' => $extension,
                'size' => null,
            ];
        }

        echo json_encode(['documents' => $documents]);
        exit;
    default:
        echo '';
}
exit;
