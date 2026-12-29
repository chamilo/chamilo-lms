<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\TrackEExercises;

require_once __DIR__.'/../inc/global.inc.php';

api_protect_course_script(true);

if (!isset($_REQUEST['user'], $_REQUEST['exercise'], $_REQUEST['id'])) {
    exit;
}

$isAllowedToEdit = api_is_allowed_to_edit(true, true);

if (!$isAllowedToEdit) {
    exit;
}

$studentId = (int) $_REQUEST['user'];
$exerciseId = (int) $_REQUEST['exercise'];
$exeId = (int) $_REQUEST['id'];

// Only recalculate an attempt of the current course and session.
if (!ExerciseLib::attemptBelongsToCourse(
    $exeId,
    null,
    api_is_platform_admin() ? null : ExerciseLib::getSessionIdOfListedAttempts()
)) {
    exit;
}

/** @var TrackEExercises|null $trackedExercise */
$trackedExercise = ExerciseLib::recalculateResult(
    $_REQUEST['id'],
    $_REQUEST['user'],
    $_REQUEST['exercise']
);

// The attempt has no question list, or it is not of this learner and test.
if (null === $trackedExercise) {
    exit;
}

$totalScore = $trackedExercise->getExeResult();
$totalWeight = $trackedExercise->getExeWeighting();

echo $totalScore.'/'.$totalWeight;
