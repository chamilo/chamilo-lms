<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AiFeatureAccessHelper;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizCategory;

/**
 * Exercise list: This script shows the list of exercises for administrators and students.
 *
 * @author Olivier Brouckaert, original author
 * @author Wolfgang Schneider, code/html cleanup
 * @author Julio Montoya <gugli100@gmail.com>, lots of cleanup + several improvements
 * Modified by hubert.borderiou (question category)
 */
require_once __DIR__.'/../inc/global.inc.php';
$aiFeatureAccessHelper = Container::$container->get(AiFeatureAccessHelper::class);
$current_course_tool = TOOL_QUIZ;

// Setting the tabs
$this_section = SECTION_COURSES;

api_protect_course_script(true);

$limitTeacherAccess = ('true' === api_get_setting('exercise.limit_exercise_teacher_access'));

$allowDelete = Exercise::allowAction('delete');
$allowClean = Exercise::allowAction('clean_results');

// State-changing actions of this page carry the 'exercise' token as sec_token (links and bulk form of the list).
$check = hash_equals(Security::get_existing_token('exercise'), (string) ($_REQUEST['sec_token'] ?? ''));

$currentUrl = api_get_self().'?'.api_get_cidreq();

$is_allowedToEdit = api_is_allowed_to_edit(null, true);
$is_tutor = api_is_allowed_to_edit(true);
$is_tutor_course = api_is_course_tutor();
$courseInfo = api_get_course_info();
$courseEntity = api_get_course_entity();
$courseId = $courseEntity->getId();
$sessionEntity = api_get_session_entity();
$sessionId = $sessionEntity?->getId() ?: 0;
$isDrhOfCourse = CourseManager::isUserSubscribedInCourseAsDrh(
    api_get_user_id(),
    $courseInfo
);

$TBL_DOCUMENT = Database::get_course_table(TABLE_DOCUMENT);
$TBL_EXERCISE_QUESTION = Database::get_course_table(TABLE_QUIZ_TEST_QUESTION);
$TBL_EXERCISES = Database::get_course_table(TABLE_QUIZ_TEST);
$TBL_TRACK_EXERCISES = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);

// Clear the exercise session
Exercise::cleanSessionVariables();

//General POST/GET/SESSION/COOKIES parameters recovery
$origin = api_get_origin();
$exerciseId = isset($_REQUEST['exerciseId']) ? (int) $_REQUEST['exerciseId'] : null;
$file = isset($_REQUEST['file']) ? Database::escape_string($_REQUEST['file']) : null;
$learnpath_id = isset($_REQUEST['learnpath_id']) ? (int) $_REQUEST['learnpath_id'] : null;
$learnpath_item_id = isset($_REQUEST['learnpath_item_id']) ? (int) $_REQUEST['learnpath_item_id'] : null;
$categoryId = isset($_REQUEST['category_id']) ? (int) $_REQUEST['category_id'] : 0;
$action = $_REQUEST['action'] ?? '';
$keyword = isset($_REQUEST['keyword']) ? Security::remove_XSS($_REQUEST['keyword']) : '';

$exerciseRepo = Container::getQuizRepository();
$exerciseEntity = null;
if (!empty($exerciseId)) {
    // Only a test of the current course (and session): an id of another course resolves to null.
    $exerciseEntity = $exerciseRepo->findInCourseContext((int) $exerciseId, $courseEntity, $sessionEntity);
}

if (api_is_in_gradebook()) {
    $interbreadcrumb[] = [
        'url' => Category::getUrl(),
        'name' => get_lang('Assessments'),
    ];
}

$nameTools = get_lang('Tests');
// Simple actions
if ($is_allowedToEdit && !empty($action)) {
    // Every action but the read-only QTI2 export changes data and was a plain GET: require the token.
    if ('exportqti2' !== $action && !$check) {
        api_not_allowed(true);
    }
    $objExerciseTmp = new Exercise();
    $isBulk = in_array($action, ['delete','enable','disable','visible','invisible'], true)
        && !empty($_POST['id']);

    if (!$isBulk) {
        // Exercise::read() does not scope by course: the test must belong to the current course (and session).
        if (empty($exerciseId)
            || !ExerciseLib::exerciseBelongsToCourse((int) $exerciseId, (int) $courseId, (int) $sessionId)
            || !$objExerciseTmp->read($exerciseId)
        ) {
            api_not_allowed(true);
        }
        $exercise_action_locked = api_resource_is_locked_by_gradebook($exerciseId, LINK_EXERCISE);
    }

    switch ($action) {
        case 'add_shortcut':
            $repo = Container::getShortcutRepository();
            $user = api_get_user_entity();
            $repo->addShortCut($exerciseEntity, $user, $courseEntity, api_get_session_entity());

            Display::addFlash(Display::return_message(get_lang('Updated')));

            break;
        case 'remove_shortcut':
            $repo = Container::getShortcutRepository();
            $repo->removeShortCut($exerciseEntity);

            Display::addFlash(Display::return_message(get_lang('Deleted')));

            break;
        case 'enable_launch':
            $objExerciseTmp->cleanCourseLaunchSettings();
            $objExerciseTmp->enableAutoLaunch();
            Display::addFlash(Display::return_message(get_lang('Updated')));

            break;
        case 'disable_launch':
            $objExerciseTmp->cleanCourseLaunchSettings();

            break;
        case 'delete':
            if (!$allowDelete) { api_not_allowed(true); }
            $idsRaw = $_REQUEST['id'] ?? null;
            $ids = $idsRaw ? (is_array($idsRaw) ? $idsRaw : explode(',', (string)$idsRaw))
                : ($exerciseId ? [$exerciseId] : []);
            $ids = array_filter(array_map('intval', $ids));
            // Only tests of the current course (and session) may be deleted.
            $ids = array_filter($ids, static fn (int $id): bool => ExerciseLib::exerciseBelongsToCourse($id, (int) $courseId, (int) $sessionId));

            $deleted = 0; $skipped = 0;
            foreach ($ids as $id) {
                if ($objExerciseTmp->read($id) && $objExerciseTmp->delete()) {
                    $deleted++;
                } else {
                    $skipped++;
                }
            }

            Display::addFlash(Display::return_message(
                sprintf(get_lang('%s items deleted (%d skipped)'), $deleted, $skipped),
                $deleted ? 'confirmation' : 'warning'
            ));
            header('Location: '.$currentUrl); exit;
        case 'enable':
        case 'disable':
        case 'visible': // Bulk "Activate" of the list
        case 'invisible': // Bulk "Deactivate" of the list
            if ($limitTeacherAccess && !api_is_platform_admin()) {
                // Teacher change exercise
                break;
            }

            // The posted selection of a bulk action, or the single test: only tests of the current course (and session).
            $quizzes = [$exerciseEntity];
            if ($isBulk) {
                $quizzes = array_map(
                    static fn ($id): ?CQuiz => $exerciseRepo->findInCourseContext((int) $id, $courseEntity, $sessionEntity),
                    (array) $_POST['id']
                );
            }

            foreach (array_filter($quizzes) as $quiz) {
                if ('enable' === $action || 'visible' === $action) {
                    $exerciseRepo->setVisibilityPublished($quiz, $courseEntity, $sessionEntity);
                } else {
                    $exerciseRepo->setVisibilityDraft($quiz, $courseEntity, $sessionEntity);
                }
            }
            Display::addFlash(Display::return_message(get_lang('The visibility has been changed.'), 'confirmation'));

            break;
        case 'disable_results':
            //disable the results for the learners
            $objExerciseTmp->disable_results();
            $objExerciseTmp->save();
            Display::addFlash(Display::return_message(get_lang('Results disabled for learners'), 'confirmation'));

            break;
        case 'enable_results':
            //disable the results for the learners
            $objExerciseTmp->enable_results();
            $objExerciseTmp->save();
            Display::addFlash(Display::return_message(get_lang('Results enabled for learners'), 'confirmation'));

            break;
        case 'clean_results':
            if (false === $allowClean) {
                // Teacher change exercise
                break;
            }

            // Clean student results
            if (false == $exercise_action_locked) {
                $quantity_results_deleted = $objExerciseTmp->cleanResults(true);
                $title = $objExerciseTmp->selectTitle();

                Display::addFlash(
                    Display::return_message(
                        $title.': '.sprintf(
                            get_lang('%d results cleaned'),
                            $quantity_results_deleted
                        ),
                        'confirmation'
                    )
                );
            }

            break;
        case 'copy_exercise':
            api_set_more_memory_and_time_limits();
            $objExerciseTmp->copyExercise();
            Display::addFlash(Display::return_message(
                get_lang('Exercise copied'),
                'confirmation'
            ));

            break;
        case 'clean_all_test':
            if ($check) {
                if ($limitTeacherAccess && !api_is_platform_admin()) {
                    api_not_allowed(true);
                }

                // list of exercises in a course/session
                // we got variable $courseId $courseInfo session api_get_session_id()
                $exerciseList = ExerciseLib::get_all_exercises_for_course_id(
                    $courseId,
                    $sessionId,
                    false
                );

                $quantity_results_deleted = 0;
                foreach ($exerciseList as $exeItem) {
                    // delete result for test, if not in a gradebook
                    $exercise_action_locked = api_resource_is_locked_by_gradebook($exeItem['id'], LINK_EXERCISE);
                    if (false == $exercise_action_locked) {
                        $objExerciseTmp = new Exercise();
                        if ($objExerciseTmp->read($exeItem['id'])) {
                            $quantity_results_deleted += $objExerciseTmp->cleanResults(true);
                        }
                    }
                }

                Display::addFlash(Display::return_message(
                    sprintf(
                        get_lang('%d results cleaned'),
                        $quantity_results_deleted
                    ),
                    'confirm'
                ));

                header('Location: '.$currentUrl);
                exit;
            }

            break;
        case 'exportqti2':
            if ($limitTeacherAccess && !api_is_platform_admin()) {
                api_not_allowed(true);
            }
            // Only export an exercise of the current course (and session), not any exercise id.
            $exerciseInCourse = Container::getQuizRepository()->findInCourseContext(
                (int) $exerciseId,
                api_get_course_entity(),
                api_get_session_entity()
            );
            if (null === $exerciseInCourse) {
                api_not_allowed(true);
            }
            require_once __DIR__.'/export/qti2/qti2_export.php';
            $export = export_exercise_to_qti($exerciseId, true);

            $xmlReader = new XMLReader();
            $xmlReader->xml($export);
            $xmlReader->setParserProperty(XMLReader::VALIDATE, true);
            $isValid = $xmlReader->isValid();

            if ($isValid) {
                $name = 'qti2_export_'.$exerciseId.'.zip';
                $zip = api_create_zip($name);
                $zip->addFile('qti2export_'.$exerciseId.'.xml', $export);
                $zip->finish();
                exit;
            } else {
                Display::addFlash(
                    Display::return_message(
                        get_lang(
                            'There was an error writing the XML file. Please ask the administrator to check the error logs.'
                        ),
                        'error'
                    )
                );
                header('Location: '.$currentUrl);
                exit;
            }

            break;
        case 'up_category':
        case 'down_category':
            $categoryIdFromGet = isset($_REQUEST['category_id_edit']) ? $_REQUEST['category_id_edit'] : 0;
            $em = Database::getManager();
            $repo = Container::getQuizCategoryRepository();
            $category = $repo->find((int) $categoryIdFromGet);
            // The category must belong to the current course.
            if (null === $category || (int) $category->getCourse()->getId() !== (int) $courseId) {
                api_not_allowed(true);
            }
            $currentPosition = $category->getPosition();

            if ('up_category' === $action) {
                $currentPosition--;
            } else {
                $currentPosition++;
            }
            $category->setPosition($currentPosition);
            $em->persist($category);
            $em->flush();
            Display::addFlash(Display::return_message(get_lang('Update successful')));

            header('Location: '.$currentUrl);
            exit;

            break;
    }

    // destruction of Exercise
    unset($objExerciseTmp);
    Security::clear_token();
    header('Location: '.$currentUrl);
    exit;
}

Event::event_access_tool(TOOL_QUIZ);

$logInfo = [
    'tool' => TOOL_QUIZ,
    'tool_id' => (int) $exerciseId,
    'action' => isset($_REQUEST['learnpath_id']) ? 'learnpath_id' : '',
    'action_details' => isset($_REQUEST['learnpath_id']) ? (int) $_REQUEST['learnpath_id'] : '',
];
Event::registerLog($logInfo);

if ('learnpath' !== $origin) {
    //so we are not in learnpath tool
    Display::display_header($nameTools, get_lang('Test'));
    if (isset($_GET['message']) && in_array($_GET['message'], ['ExerciseEdited'])) {
        echo Display::return_message(get_lang('Test name and settings have been saved.'), 'confirmation');
    }
} else {
    Display::display_reduced_header();
}
Display::display_introduction_section(TOOL_QUIZ);

// Selects $limit exercises at the same time
// maximum number of exercises on a same page
$limit = Exercise::PAGINATION_ITEMS_PER_PAGE;

$token = Security::get_existing_token('exercise');
if ($is_allowedToEdit && 'learnpath' !== $origin) {
    $actionsLeft = '<a href="'.api_get_path(WEB_CODE_PATH).'exercise/exercise_admin.php?'.api_get_cidreq().'">'.
        Display::getMdiIcon('order-bool-ascending-variant', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Create a new test')).'</a>';
    $actionsLeft .= '<a href="'.api_get_path(WEB_CODE_PATH).'exercise/question_create.php?'.api_get_cidreq().'">'.
        Display::getMdiIcon('help-box', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Add a question')).'</a>';

    if ('true' === api_get_setting('exercise.allow_exercise_categories')) {
        $actionsLeft .= '<a href="'.api_get_path(WEB_CODE_PATH).'exercise/category.php?'.api_get_cidreq().'">';
        $actionsLeft .= Display::getMdiIcon('folder-multiple', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Category'));
        $actionsLeft .= '</a>';
    }

    // Question category
    $actionsLeft .= '<a href="'.api_get_path(WEB_CODE_PATH).'exercise/tests_category.php?'.api_get_cidreq().'">';
    $actionsLeft .= Display::getMdiIcon('folder-multiple', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Questions category'));
    $actionsLeft .= '</a>';
    $actionsLeft .= '<a href="'.api_get_path(WEB_CODE_PATH).'exercise/question_pool.php?'.api_get_cidreq().'">';
    $actionsLeft .= Display::getMdiIcon('database', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Recycle existing questions'));
    $actionsLeft .= '</a>';

    if (api_is_allowed_to_edit(null, true)
        && $aiFeatureAccessHelper->isFeatureEnabledForCourse('exercise_generator', api_get_course_int_id())) {
        $actionsLeft .= '<a href="exercise_aiken_generator.php?'.api_get_cidreq().'">'.
            Display::getMdiIcon('robot', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('AI Aiken generator')).'</a>';
    }
    //echo Display::url(Display::getMdiIcon('eye', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Media')), 'media.php?' . api_get_cidreq());
    // end question category
    /*$actionsLeft .= '<a href="'.api_get_path(WEB_CODE_PATH).'exercise/hotpotatoes.php?'.api_get_cidreq().'">'.
        Display::getMdiIcon('fire-circle', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Import Hotpotatoes')).'</a>';*/
    // link to import qti2 ...
    $actionsLeft .= '<a href="'.api_get_path(WEB_CODE_PATH).'exercise/qti2.php?'.api_get_cidreq().'">'.
        Display::getMdiIcon('archive-arrow-up', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Import exercises Qti2')).'</a>';
    $actionsLeft .= '<a href="'.api_get_path(WEB_CODE_PATH).'exercise/aiken.php?'.api_get_cidreq().'">'.
        Display::getMdiIcon('microsoft-word', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Import Aiken quiz')).'</a>';
    $actionsLeft .= '<a href="'.api_get_path(WEB_CODE_PATH).'exercise/upload_exercise.php?'.api_get_cidreq().'">'.
        Display::getMdiIcon('microsoft-excel	', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Import quiz from Excel')).'</a>';

    $cleanAll = null;
    if ($allowClean) {
        $cleanAll = Display::url(
            Display::getMdiIcon('clean_all', 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Are you sure to delete all test\'s results ?')),
            '#',
            [
                'data-item-question' => addslashes(get_lang('Clear all learners results for every exercises ?')),
                'data-href' => api_get_path(WEB_CODE_PATH).'exercise/exercise.php?'.api_get_cidreq().'&action=clean_all_test&sec_token='.$token,
                'data-toggle' => 'modal',
                'data-target' => '#confirm-delete',
            ]
        );
    }

    if ($limitTeacherAccess) {
        if (api_is_platform_admin()) {
            $actionsLeft .= $cleanAll;
        }
    } else {
        $actionsLeft .= $cleanAll;
    }
    $form = new FormValidator('search_simple', 'get', $currentUrl, null, null, FormValidator::LAYOUT_INLINE);
    $form->addCourseHiddenParams();

    if ('true' === api_get_setting('exercise.allow_exercise_categories')) {
        $manager = new ExerciseCategoryManager();
        $options = $manager->getCategoriesForSelect(api_get_course_int_id());
        if (!empty($options)) {
            $form->addSelect(
                'category_id',
                get_lang('Category'),
                $options,
                ['placeholder' => get_lang('Please select an option'), 'disable_js' => true]
            );
        }
    }

    $form->addText(
        'keyword',
        null,
        false,
        [
            'placeholder' => get_lang('Search'),
        ]
    );
    $form->addButtonSearch(get_lang('Search'));
    $actionsRight = $form->returnForm();
}

if ($is_allowedToEdit) {
    echo Display::toolbarAction(
        'toolbarUser',
        [$actionsLeft, $actionsRight]
    );
}

if ('true' !== api_get_setting('exercise.allow_exercise_categories')) {
    echo Exercise::exerciseGridResource(0, $keyword);
} else {
    if (empty($categoryId)) {
        echo Display::page_subheader(get_lang('General'));
        echo Exercise::exerciseGridResource(0, $keyword);
        $counter = 0;
        $manager = new ExerciseCategoryManager();
        $categories = $manager->getCategories($courseId);
        $modifyUrl = api_get_self().'?'.api_get_cidreq();
        $total = count($categories);
        $upIcon = Display::getMdiIcon('arrow-up-bold', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Move up'));
        $downIcon = Display::getMdiIcon('arrow-down-bold', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Move down'));
        /** @var CQuizCategory $category */
        foreach ($categories as $category) {
            $categoryIdItem = $category->getId();
            $up = '';
            $down = '';
            if ($is_allowedToEdit) {
                $up = Display::url($upIcon, $modifyUrl.'&action=up_category&sec_token='.$token.'&category_id_edit='.$categoryIdItem);
                if (0 === $counter) {
                    $up = Display::url(Display::getMdiIcon('arrow-up-bold', 'ch-tool-icon-disabled', null, ICON_SIZE_SMALL, get_lang('Move up')), '#');
                }
                $down = Display::url($downIcon, $modifyUrl.'&action=down_category&sec_token='.$token.'&category_id_edit='.$categoryIdItem);
                $counter++;
                if ($total === $counter) {
                    $down = Display::url(Display::getMdiIcon('arrow-down-bold', 'ch-tool-icon-disabled', null, ICON_SIZE_SMALL, get_lang('Move down')), '#');
                }
            }
            echo Display::page_subheader($category->getTitle().$up.$down);
            echo Exercise::exerciseGridResource($category->getId(), $keyword);
        }
    } else {
        $manager = new ExerciseCategoryManager();
        $category = $manager->get($categoryId);
        echo Display::page_subheader($category['name']);
        echo Exercise::exerciseGridResource($category['id'], $keyword);
    }
}

if ('learnpath' !== $origin) {
    // We are not in learnpath tool
    Display::display_footer();
}
