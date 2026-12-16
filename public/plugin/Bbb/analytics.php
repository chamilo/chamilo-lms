<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\ConferenceBbbAnalytics;
use Chamilo\CoreBundle\Entity\ConferenceMeeting;
use Chamilo\CoreBundle\Service\Conference\BbbAnalyticsReport;
use Doctrine\DBAL\LockMode;

$course_plugin = 'bbb';
$adminView = '1' === ($_GET['admin'] ?? null);
if ($adminView) {
    $cidReset = true;
}

require_once __DIR__.'/config.php';

api_block_anonymous_users();
$plugin = BbbPlugin::create();
if ('true' !== $plugin->get('tool_enable')) {
    api_not_allowed(true);

    exit;
}
$isAdmin = api_is_platform_admin();
$meetingId = filter_var($_GET['meeting_id'] ?? null, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$meetingId || ($adminView && !$isAdmin)) {
    api_not_allowed(true);

    exit;
}

$em = Database::getManager();
$meeting = $em->getRepository(ConferenceMeeting::class)->findOneBy([
    'id' => $meetingId,
    'accessUrl' => (int) api_get_current_access_url_id(),
    'serviceProvider' => 'bbb',
]);
if (!$meeting instanceof ConferenceMeeting || !$meeting->isClosed()) {
    api_not_allowed(true);

    exit;
}

// Course views require the exact context, including session and group. Starting a group meeting
// does not grant access to personal learning analytics. In sessions, require a coach of that course.
if (!$adminView) {
    api_protect_course_script(true);
    $course = $meeting->getCourse();
    $session = $meeting->getSession();
    $user = api_get_user_entity(api_get_user_id());
    if (!$course || !$user
        || (int) api_get_course_int_id() !== $course->getId()
        || (int) api_get_session_id() !== ($session?->getId() ?? 0)
        || (int) api_get_group_id() !== ($meeting->getGroup()?->getIid() ?? 0)
        || !$em->getRepository(AccessUrlRelCourse::class)->findOneBy(['course' => $course, 'url' => $meeting->getAccessUrl()])
        || ($session && !$em->getRepository(AccessUrlRelSession::class)->findOneBy(['session' => $session, 'url' => $meeting->getAccessUrl()]))
        || !api_is_allowed_to_edit()
        || (!$isAdmin && ($session
            ? !$session->hasCourse($course) || (!$session->hasUserAsGeneralCoach($user) && !$session->hasCourseCoachInCourse($user, $course))
            : !$course->hasUserAsTeacher($user)))) {
        api_not_allowed(true);

        exit;
    }
}

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$base = api_get_path(WEB_PLUGIN_PATH).'Bbb/';
$params = $adminView ? ['admin' => 1] : ['cid' => (int) api_get_course_int_id(), 'sid' => (int) api_get_session_id(), 'gid' => (int) api_get_group_id()];
$back = $adminView ? $base.'admin.php' : $base.'listing.php?'.http_build_query($params);
$url = $base.'analytics.php?'.http_build_query($params + ['meeting_id' => $meetingId]);
$canManage = $adminView && $isAdmin;
$remoteId = (string) $meeting->getRemoteId();
$internalId = (string) $meeting->getInternalMeetingId();
$hasIds = '' !== $remoteId && '' !== $internalId;
$repo = $em->getRepository(ConferenceBbbAnalytics::class);
$error = '';
$token = '';
if ($canManage) {
    // Reuse the BBB action token: direct legacy plugin scripts are not Symfony routes.
    $token = (new Bbb('', ''))->getActionCsrfToken();
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ('POST' === $method) {
    $submitted = $_POST['bbb_token'] ?? null;
    if (!$canManage || !is_string($submitted) || !hash_equals($token, $submitted)) {
        api_not_allowed(true);

        exit;
    }
    $action = $_POST['analytics_action'] ?? null;

    try {
        $normalized = null;
        if ('import' === $action) {
            $file = $_FILES['analytics_file'] ?? [];
            if (!$hasIds || \UPLOAD_ERR_OK !== ($file['error'] ?? null)
                || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
                || !is_int($file['size'] ?? null) || $file['size'] > BbbAnalyticsReport::MAX_BYTES) {
                throw new InvalidArgumentException('Invalid analytics upload.');
            }
            $json = file_get_contents($file['tmp_name'], false, null, 0, BbbAnalyticsReport::MAX_BYTES + 1);
            if (false === $json) {
                throw new InvalidArgumentException('Unreadable analytics upload.');
            }
            $normalized = BbbAnalyticsReport::parse($json, $remoteId, $internalId);
        } elseif ('remove' !== $action || '1' !== ($_POST['confirm_remove'] ?? null)) {
            throw new InvalidArgumentException('Invalid analytics action.');
        }
        // Serialize writes for the same meeting. Re-read the meeting after locking before persisting.
        $em->wrapInTransaction(function () use ($em, $meeting, $repo, $normalized, $remoteId, $internalId): void {
            $em->refresh($meeting, LockMode::PESSIMISTIC_WRITE);
            if (!$meeting->isClosed() || 'bbb' !== $meeting->getServiceProvider()
                || $meeting->getAccessUrl()?->getId() !== (int) api_get_current_access_url_id()
                || $remoteId !== (string) $meeting->getRemoteId() || $internalId !== (string) $meeting->getInternalMeetingId()) {
                throw new InvalidArgumentException('Meeting is no longer available.');
            }
            $stored = $repo->findOneBy(['meeting' => $meeting]);
            if (null === $normalized) {
                if ($stored) {
                    $em->remove($stored);
                }

                return;
            }
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            if ($stored) {
                $stored->replaceReport($normalized, $now);
            } else {
                $em->persist(new ConferenceBbbAnalytics($meeting, $normalized, $now));
            }
        });
        Display::addFlash(Display::return_message($plugin->get_lang('import' === $action ? 'AnalyticsImported' : 'AnalyticsRemoved'), 'success'));
        header('Location: '.$url, true, 303);

        exit;
    } catch (InvalidArgumentException $exception) {
        // Never reflect file content or exception details in the response.
        $error = $plugin->get_lang('AnalyticsInvalid');
        http_response_code(400);
        if (!$em->isOpen()) {
            echo htmlspecialchars($error, \ENT_QUOTES, 'UTF-8');

            exit;
        }
    }
} elseif ('GET' !== $method) {
    http_response_code(405);

    exit;
}

$stored = $repo->findOneBy(['meeting' => $meeting]);
$report = $stored?->getReport();
if ('1' === ($_GET['download'] ?? null)) {
    if ('GET' !== $method || !$report) {
        http_response_code(404);

        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="bbb-analytics-'.$meetingId.'.json"');
    echo json_encode(['source' => 'manual_bbb_post_events', 'report' => $report], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE);

    exit;
}

$tpl = new Template($plugin->get_lang('LearningAnalytics'));
$tpl->assign('meeting_title', $meeting->getTitle());
$tpl->assign('remote_id', $meeting->getRemoteId());
$tpl->assign('internal_id', $meeting->getInternalMeetingId());
$tpl->assign('back_url', $back);
$tpl->assign('analytics_url', $url);
$tpl->assign('download_url', $url.'&download=1');
$tpl->assign('can_manage', $canManage);
$tpl->assign('has_ids', $hasIds);
$tpl->assign('token', $token);
$tpl->assign('report', $report);
$tpl->assign('imported_at', $stored?->getImportedAt()->format('Y-m-d H:i:s'));
$tpl->assign('error', $error);
$tpl->assign('content', $tpl->fetch('Bbb/view/analytics.tpl'));
$tpl->display_one_col_template();
