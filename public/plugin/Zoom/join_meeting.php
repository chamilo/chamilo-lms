<?php

/* For license terms, see /license.txt */

use Chamilo\PluginBundle\Zoom\Meeting;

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


api_block_anonymous_users();

$course_plugin = 'zoom'; // needed in order to load the plugin lang variables
$meetingId = isset($_REQUEST['meetingId']) ? (int) $_REQUEST['meetingId'] : 0;
if (empty($meetingId)) {
    api_not_allowed(true);
}

$plugin = ZoomPlugin::create();
// Looked up only by Zoom's own meetingId, never by the local sequential id: the latter is
// enumerable (1, 2, 3, ...) and would let anyone walk through every meeting on the platform.
/** @var Meeting|null $meeting */
$meeting = $plugin->getMeetingRepository()->findOneBy(['meetingId' => $meetingId]);
if (null === $meeting) {
    api_not_allowed(true, $plugin->get_lang('MeetingNotFound'));
}

$urlExtra = '';
if ($meeting->isCourseMeeting()) {
    $originalCid = $_GET['cid'] ?? null;
    $originalSid = $_GET['sid'] ?? null;
    $originalGid = $_GET['gid'] ?? null;

    // The caller's own cid/sid/gid are never trusted: zoom_plugin_restore_course_context() always
    // overwrites them with the meeting's own course/session/group before any authorization check.
    $urlExtra = zoom_plugin_restore_course_context($meeting);
    $contextChanged = (string) $originalCid !== (string) $_GET['cid']
        || (string) $originalSid !== (string) $_GET['sid']
        || (string) $originalGid !== (string) $_GET['gid'];

    if ($contextChanged && '' !== $urlExtra && !headers_sent()) {
        header('Location: '.api_get_path(WEB_PLUGIN_PATH).'Zoom/join_meeting.php?meetingId='.$meeting->getMeetingId().'&'.$urlExtra);
        exit;
    }

    api_protect_course_script(true);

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

$content = '';
try {
    $startJoinURL = $plugin->getStartOrJoinMeetingURL($meeting);
    $meetingInfo = $meeting->getMeetingInfoGet();
    $meetingTitle = null !== $meetingInfo ? (string) ($meetingInfo->topic ?? '') : '';
    if ('' === $meetingTitle) {
        $meetingTitle = $plugin->get_title();
    }
    $introduction = trim((string) $meeting->getIntroduction());

    $content .= '<section class="rounded-2xl border border-gray-25 bg-white p-6 shadow-sm">';
    $content .= '<div class="mb-6 flex flex-col gap-4 md:flex-row md:items-start md:justify-between">';
    $content .= '<div>';
    $content .= '<p class="mb-2 text-sm font-semibold uppercase tracking-wide text-primary">'.$plugin->get_lang('ZoomVideoConferences').'</p>';
    $content .= '<h1 class="text-2xl font-bold text-gray-90">'.htmlspecialchars($meetingTitle, ENT_QUOTES, 'UTF-8').'</h1>';
    $content .= '</div>';

    if (!empty($startJoinURL)) {
        $content .= Display::url(
            $plugin->get_lang('EnterMeeting'),
            $startJoinURL,
            [
                'class' => 'inline-flex items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white shadow-sm hover:opacity-90',
                'target' => '_blank',
                'rel' => 'noopener noreferrer',
            ]
        );
    }
    $content .= '</div>';

    if ('' !== $introduction) {
        $content .= '<div class="prose max-w-none text-gray-90">'.$introduction.'</div>';
    }

    if (empty($startJoinURL)) {
        $content .= Display::return_message($plugin->get_lang('ConferenceNotAvailable'), 'warning');
    }

    if ($plugin->userIsConferenceManager($meeting)) {
        $content .= '<div class="mt-6 border-t border-gray-25 pt-4">';
        $content .= Display::url(
            get_lang('Details'),
            api_get_path(WEB_PLUGIN_PATH).'Zoom/meeting.php?meetingId='.$meeting->getMeetingId().('' !== $urlExtra ? '&'.$urlExtra : ''),
            [
                'class' => 'inline-flex items-center justify-center rounded-lg border border-gray-50 bg-white px-4 py-2 text-sm font-semibold text-gray-90 hover:bg-gray-15',
            ]
        );
        $content .= '</div>';
    }

    $content .= '</section>';
} catch (Exception $exception) {
    Display::addFlash(
        Display::return_message($exception->getMessage(), 'warning')
    );
}

Display::display_header($plugin->get_title());
echo $plugin->getToolbar();
echo $content;
Display::display_footer();
