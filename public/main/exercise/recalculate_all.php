<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;

require_once __DIR__.'/../inc/global.inc.php';

api_protect_course_script(true);

if (!isset($_REQUEST['exercise'])) {
    api_not_allowed(true);
}

$exerciseId = (int) $_REQUEST['exercise'];

if (!ExerciseLib::exerciseBelongsToCourse($exerciseId, api_get_course_int_id(), api_get_session_id())) {
    api_not_allowed(true);
}

// Overwriting scores is a write: it takes an actual course/session teacher or coach, never a platform-wide role,
// and the token of the report page.
$canManageAttempts = Container::$container->get(IsAllowedToEditHelper::class)->check(tutor: true, coach: true, sessionCoach: true);

if (!$canManageAttempts
    || !Security::check_token('request', null, 'exercise')
    || api_resource_is_locked_by_gradebook($exerciseId, LINK_EXERCISE)
) {
    api_not_allowed(true);
}

$result = ExerciseLib::get_exam_results_data(
    0,
    0,
    null,
    'asc',
    $exerciseId,
    '',
    false,
    api_get_course_int_id(),
    false,
    false,
    [],
    false,
    false,
    true
);

foreach ($result as $track) {
    /** @var TrackEExercise $trackedExercise */
    $trackedExercise = ExerciseLib::recalculateResult(
        $track['id'],
        $track['user_id'],
        $exerciseId
    );

    if (!$trackedExercise) {
        Display::addFlash(
            Display::return_message(get_lang('Submit failed: bad form data. Please contact your system administrator.').'<br>ID: '.$track['id'], 'warning', false)
        );
    }
}

$url = api_get_path(WEB_CODE_PATH).'exercise/exercise_report.php?'.api_get_cidreq()."&exerciseId=$exerciseId";
header("Location: $url");
exit;
