<?php

/* For license terms, see /license.txt */

use Chamilo\PluginBundle\Zoom\Meeting;

$course_plugin = 'zoom'; // needed in order to load the plugin lang variables

require_once __DIR__.'/config.php';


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

// userIsConferenceManager() (below) checks the MEETING's own course/session explicitly, so it
// never depends on the ambient context. But api_protect_course_script() and this page's
// breadcrumbs do, so a mismatch between the ambient context and the meeting's own course is
// refused here as defense in depth, BEFORE either of those runs.
$returnURL = 'meetings.php';
$urlExtra = '';
if ($meeting->isCourseMeeting()) {
    // Built from the MEETING's own course/session/group - never from api_get_cidreq(), which
    // only reflects whatever course the current request happens to be browsing.
    $urlExtra = $plugin->getMeetingContextQuery($meeting);

    if (!$plugin->ambientContextMatchesMeeting($meeting)) {
        if (headers_sent() || '' === $urlExtra) {
            api_not_allowed(true);
        }
        header('Location: '.api_get_path(WEB_PLUGIN_PATH).'Zoom/activity.php?meetingId='.$meeting->getMeetingId().'&'.$urlExtra);
        exit;
    }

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
