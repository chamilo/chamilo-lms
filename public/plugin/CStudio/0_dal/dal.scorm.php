<?php

declare(strict_types=1);

/**
 * Learning path tracking written by the SCORM runtime of CStudio (c_lp_view and c_lp_item_view): bound parameters only.
 */

/**
 * Tracking view (c_lp_view.iid) of a user in a learning path of a course and session, 0 when there is none.
 */
function cstudio_lp_view_id(int $lpId, int $courseId, int $userId, int $sessionId): int
{
    $VDB = new VirtualDatabase();
    $sql = 'SELECT iid FROM c_lp_view WHERE lp_id = :lp AND c_id = :course AND user_id = :user AND ';
    $params = ['lp' => $lpId, 'course' => $courseId, 'user' => $userId];
    if (0 === $sessionId) {
        $sql .= '(session_id = 0 OR session_id IS NULL)';
    } else {
        $sql .= 'session_id = :session';
        $params['session'] = $sessionId;
    }

    return (int) $VDB->fetchValue($sql, 'iid', $params);
}

/**
 * Moves forward the lesson location and the progress of a tracking view; they never go backwards.
 */
function cstudio_lp_view_save_location(int $viewId, int $location, int $percent): void
{
    $VDB = new VirtualDatabase();
    // lesson_location is a text column holding a number: only the numeric values are compared, as numbers. The
    // filter is made here and not with REGEXP, which not every database system has.
    $items = $VDB->fetchAll(
        "SELECT iid, lesson_location FROM c_lp_item_view WHERE lp_view_id = :view AND lesson_location != ''",
        ['view' => $viewId]
    );
    foreach ($items as $item) {
        $current = (string) $item['lesson_location'];
        if (1 === preg_match('/^-?[0-9]+$/D', $current) && (float) $current < $location) {
            $VDB->execute(
                'UPDATE c_lp_item_view SET lesson_location = :loc WHERE iid = :iid',
                ['loc' => (string) $location, 'iid' => (int) $item['iid']]
            );
        }
    }

    if ($percent < 75) {
        $VDB->execute("UPDATE c_lp_item_view SET status = 'incomplete' WHERE lp_view_id = :view", ['view' => $viewId]);
    }

    if ($percent > 0 && $percent < 101) {
        $VDB->execute(
            'UPDATE c_lp_view SET progress = :progress WHERE progress < :progress AND iid = :view',
            ['progress' => $percent, 'view' => $viewId]
        );
    }
}

/**
 * Sends a tracking view back to the start.
 */
function cstudio_lp_view_reset(int $viewId): void
{
    $VDB = new VirtualDatabase();
    $VDB->execute(
        "UPDATE c_lp_item_view SET lesson_location = '0', score = 0, status = 'incomplete' WHERE lp_view_id = :view",
        ['view' => $viewId]
    );
    $VDB->execute('UPDATE c_lp_view SET progress = 0 WHERE iid = :view', ['view' => $viewId]);
}
