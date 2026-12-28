<?php

/* For license terms, see /license.txt */

use Chamilo\PluginBundle\Zoom\Meeting;

$course_plugin = 'zoom'; // needed in order to load the plugin lang variables

require_once __DIR__.'/config.php';


if (!function_exists('zoom_plugin_restore_course_context')) {
    /**
     * Forces cid/sid/gid to the meeting's OWN course/session/group, overwriting whatever the
     * caller supplied. A meeting must always be authorized against the course it actually belongs
     * to, never against a course context the caller chose (e.g. a course the caller does control),
     * or any check made afterwards (subscription, manager) would run against the wrong course.
     */
    function zoom_plugin_restore_course_context(Meeting $meeting): string
    {
        $course = $meeting->getCourse();
        if (null === $course) {
            return '';
        }

        $_GET['cid'] = $course->getId();
        $_REQUEST['cid'] = $course->getId();

        $session = $meeting->getSession();
        $sessionId = null !== $session ? (int) $session->getId() : 0;
        $_GET['sid'] = $sessionId;
        $_REQUEST['sid'] = $sessionId;

        $group = $meeting->getGroup();
        $groupId = 0;
        if (null !== $group) {
            if (method_exists($group, 'getIid')) {
                $groupId = (int) $group->getIid();
            } elseif (method_exists($group, 'getId')) {
                $groupId = (int) $group->getId();
            }
        }
        $_GET['gid'] = $groupId;
        $_REQUEST['gid'] = $groupId;

        return api_get_cidreq();
    }
}


$plugin = ZoomPlugin::create();
$tool_name = $plugin->get_lang('ZoomVideoConferences');
$meetingId = isset($_REQUEST['meetingId']) ? (int) $_REQUEST['meetingId'] : 0;
if (empty($meetingId)) {
    api_not_allowed(true);
}

$content = '';
/** @var Meeting $meeting */
$meeting = $plugin->getMeetingRepository()->findOneBy(['meetingId' => $meetingId]);
if (null === $meeting) {
    api_not_allowed(true);
}

// The course context must be forced to the MEETING's own course (not the caller-supplied one)
// BEFORE userIsConferenceManager() runs: that check relies on the current course context
// (api_get_course_id()/api_is_course_admin()), so it must never evaluate against a course the
// caller happens to manage instead of the one the meeting actually belongs to.
$returnURL = 'meetings.php';
$urlExtra = '';
if ($meeting->isCourseMeeting()) {
    $urlExtra = zoom_plugin_restore_course_context($meeting);
    api_protect_course_script(true);
    $returnURL = 'start.php?'.$urlExtra;
    $group = $meeting->getGroup();
    if (api_is_in_group() && null !== $group) {
        $interbreadcrumb[] = [
            'url' => api_get_path(WEB_CODE_PATH).'group/group.php?'.$urlExtra,
            'name' => get_lang('Groups'),
        ];
        $interbreadcrumb[] = [
            'url' => api_get_path(WEB_CODE_PATH).'group/group_space.php?'.$urlExtra,
            'name' => get_lang('Group area').' '.$group->getTitle(),
        ];
    }
}

if (!$plugin->userIsConferenceManager($meeting)) {
    api_not_allowed(true);
}

$interbreadcrumb[] = [
    'url' => $returnURL,
    'name' => $plugin->get_lang('ZoomVideoConferences'),
];
$tpl = new Template($meeting->getMeetingId());
$tpl->assign('actions', $plugin->getToolbar());
$tpl->assign('meeting', $meeting);
$tpl->assign('url_extra', $urlExtra);
$tpl->assign('content', $tpl->fetch('Zoom/view/activity.tpl'));
$tpl->display_one_col_template();
