<?php

declare(strict_types=1);
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;

$cidReset = true;

// including the global Chamilo file
require_once __DIR__.'/../inc/global.inc.php';

api_block_anonymous_users();

$sessionId = filter_var($_GET['session_id'] ?? null, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$userId = filter_var($_GET['user_id'] ?? null, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (false === $sessionId || false === $userId || !SessionManager::canManageSessionId($sessionId)) {
    api_not_allowed(true);
}

$actor = api_get_current_user();
$target = api_get_user_entity($userId);
$accessUrls = Container::getAccessUrlUtil();
$portal = $accessUrls->getCurrent();
$request = Container::getRequest();
$urls = Container::getAccessUrlRepository();
if (!$actor || !$actor->isActive() || !$target || !$portal
    || !$urls->isUrlActiveForUser($portal, $actor) || !$urls->isUrlActiveForUser($portal, $target)
    || ($accessUrls->isMultiple() && (!$request || $portal->getUrl() !== $request->getSchemeAndHttpHost().'/'))
) {
    api_not_allowed(true);
}

// A manageable session does not grant access to unrelated user records.
$userSubscription = SessionManager::getUserSession($userId, $sessionId);
$sessionInfo = api_get_session_info($sessionId);
if (empty($userSubscription) || empty($sessionInfo['duration'])) {
    api_not_allowed(true);
}

// The administrators have this page in Vue. The links of the legacy pages still arrive here.
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && SessionManager::isManagedInVue(api_get_session_entity($sessionId))) {
    header('Location: /admin/session-overview?id_session='.$sessionId);

    exit;
}

$interbreadcrumb[] = ['url' => '/admin/session-list', 'name' => get_lang('Session list')];
$interbreadcrumb[] = [
    'url' => 'resume_session.php?id_session='.$sessionId,
    'name' => get_lang('Session overview'),
];

$form = new FormValidator('edit', 'post', api_get_self().'?session_id='.$sessionId.'&user_id='.$userId);
$form->addHeader(get_lang('User\'s session duration edition'));
$form->protect();
$userInfo = api_get_user_info($userId);

// Show current end date for the session for this user, if any
$userAccess = CourseManager::getFirstCourseAccessPerSessionAndUser(
    $sessionId,
    $userId
);

if (0 == count($userAccess)) {
    // User never accessed the session. End date is still open
    $msg = sprintf(get_lang('This user never accessed this session before. The duration is currently set to %s days (from the first access date)'), $sessionInfo['duration']);
} else {
    // The user already accessed the session. Show a clear detail of the days count.
    $days = SessionManager::getDayLeftInSession($sessionInfo, $userId);
    $firstAccess = api_strtotime($userAccess['login_course_date'], 'UTC');
    $firstAccessString = api_convert_and_format_date($userAccess['login_course_date'], DATE_FORMAT_SHORT, 'UTC');
    $duration = (int) $sessionInfo['duration'] + (int) ($userSubscription['duration'] ?? 0);
    if ($days > 0) {
        $msg = sprintf(get_lang('This user\'s first access to the session was on %s. With a session duration of %s days, the end date is scheduled in %s days'), $firstAccessString, $duration, $days);
    } else {
        $endDateInSeconds = $firstAccess + $duration * 24 * 60 * 60;
        $last = api_convert_and_format_date($endDateInSeconds, DATE_FORMAT_SHORT);
        $msg = sprintf(get_lang('This user\'s first access to the session was on %s. With a session duration of %s days, the access to this session already expired on %s'), $firstAccessString, $duration, $last);
    }
}
$form->addElement('html', sprintf(get_lang('User: %s - Session: %s'), htmlspecialchars((string) $userInfo['complete_name'], \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'), htmlspecialchars((string) $sessionInfo['name'], \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8')));
$form->addElement('html', '<br>');
$form->addElement('html', $msg);

$form->addElement('text', 'duration', [get_lang('Additional access days for this user'), null, get_lang('days')]);
$form->addButtonSave(get_lang('Save'));

$form->setDefaults(['duration' => 0]);
$message = null;
if ('POST' === ($_SERVER['REQUEST_METHOD'] ?? 'GET') && $form->validate()) {
    $duration = filter_var($form->getSubmitValue('duration'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => -2147483648, 'max_range' => 2147483647]]);
    // Only update if the duration is different from the default duration
    if (false === $duration) {
        $message = Display::return_message(get_lang('Invalid format'), 'warning');
    } elseif (0 !== $duration) {
        SessionManager::editUserSessionDuration($duration, $userId, $sessionId);
        $message = Display::return_message(get_lang('Item updated'), 'confirmation');
    } else {
        $message = Display::return_message(get_lang('The given session duration is the same as the default for the session. Ignoring.'), 'warning');
    }
}

// display the header
Display::display_header(get_lang('Edit'));

echo $message;
$form->display();

Display::display_footer();
