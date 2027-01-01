<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\LpAdvancedAccessHelper;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use ChamiloSession as Session;

/**
 * Controller script. Prepares the common background variables to give to the scripts corresponding to
 * the requested action.
 *
 * @todo remove repeated if $lp_found redirect
 *
 * @author Yannick Warnier <ywarnier@beeznest.org>
 */

// Flag to allow for anonymous user - needs to be set before global.inc.php.
$use_anonymous = true;

require_once __DIR__.'/../inc/global.inc.php';

api_protect_course_script(true);
$oLP = null;
$debug = false;
$current_course_tool = TOOL_LEARNPATH;
$lpItemId = (int) ($_REQUEST['id'] ?? $_REQUEST['lp_item_id'] ?? $_REQUEST['item_id'] ?? 0);
// The included pages read lp_id from the query string, the body or $_REQUEST (which can hold a cookie): all of them
// must name the same learning path.
$lpIdSources = array_filter(
    [$_GET['lp_id'] ?? null, $_POST['lp_id'] ?? null, $_REQUEST['lp_id'] ?? null],
    static fn (mixed $value): bool => null !== $value
);
if (count(array_unique(array_map('intval', $lpIdSources))) > 1) {
    api_not_allowed(true);
}
$lpId = isset($_REQUEST['lp_id']) ? (int) $_REQUEST['lp_id'] : 0;
// The course and session that api_protect_course_script() checked, never a cid or sid of the body.
$courseId = api_get_course_int_id();
$sessionId = api_get_session_id();
$lpRepo = Container::getLpRepository();
$lpItemRepo = Container::getLpItemRepository();
$courseInfo = api_get_course_info_by_id($courseId);
$course = api_get_course_entity($courseId);
$userId = api_get_user_id();

$nodeId = 0;
if (isset($course) && method_exists($course, 'getResourceNode') && $course->getResourceNode()) {
    $nodeId = (int) $course->getResourceNode()->getId();
}
$qs = [
    'cid' => (int) $courseId,
];
if (!empty($sessionId)) {
    $qs['sid'] = $sessionId;
}
if (isset($_GET['gid'])) {
    $qs['gid'] = (int) $_GET['gid'];
}
if (isset($_GET['gradebook'])) {
    $qs['gradebook'] = (int) $_GET['gradebook'];
}
if (isset($_GET['isStudentView'])) {
    $qs['isStudentView'] = Security::remove_XSS($_GET['isStudentView']);
}
$listUrl = api_get_path(WEB_PATH).'resources/lp/'.$nodeId.'?'.http_build_query($qs);
$importUrl = api_get_path(WEB_PATH).'resources/lp/'.$nodeId.'/import?'.http_build_query($qs);

$adminQs = $qs;
$adminQs['isStudentView'] = 'false';

$buildModernLpUrl = static function (string $suffix, array $extra = []) use ($nodeId, $adminQs): string {
    $params = array_merge($adminQs, $extra);
    $query = http_build_query($params);

    return api_get_path(WEB_PATH).'resources/lp/'.$nodeId.$suffix.('' !== $query ? '?'.$query : '');
};

$buildUpdateScormUrl = static function (int $targetLpId) use ($nodeId, $qs): string {
    return api_get_path(WEB_PATH).'resources/lp/'.$nodeId.'/'.$targetLpId.'/update-scorm?'.http_build_query($qs);
};
$buildScormPackageUrl = static function (int $targetLpId) use ($nodeId, $qs): string {
    $packageParams = $qs;
    $packageParams['node'] = $nodeId;

    return api_get_path(WEB_PATH).'api/learning_paths/'.$targetLpId.'/scorm/package?'.http_build_query($packageParams);
};
$buildContentPdfUrl = static function (int $targetLpId, array $itemIds = []) use ($qs): string {
    $pdfParams = $qs;
    if (!empty($itemIds)) {
        $pdfParams['items'] = implode(',', array_map(static fn (mixed $itemId): int => (int) $itemId, $itemIds));
    }

    return api_get_path(WEB_PATH).'api/learning_paths/'.$targetLpId.'/content.pdf?'.http_build_query($pdfParams);
};
$buildChamiloBackupUrl = static function (int $targetLpId) use ($qs): string {
    return api_get_path(WEB_PATH).'api/learning_paths/'.$targetLpId.'/chamilo-backup.zip?'.http_build_query($qs);
};
$glossaryExtraTools        = api_get_setting('glossary.show_glossary_in_extra_tools');
$glossaryDocumentsMode     = api_get_setting('document.show_glossary_in_documents');
$glossaryDocumentsEnabled  = in_array(
    $glossaryDocumentsMode,
    ['ismanual', 'isautomatic'],
    true
);

$showGlossary = $glossaryDocumentsEnabled && in_array(
        $glossaryExtraTools,
        ['true', 'lp', 'exercise_and_lp'],
        true
    );

if ($showGlossary) {
    $htmlHeadXtra[] = api_get_glossary_auto_snippet(
        (int) $courseId,
        $sessionId ?: null,
        null
    );
}

$ajax_url = api_get_path(WEB_AJAX_PATH).'lp.ajax.php?lp_id='.$lpId.'&'.api_get_cidreq();

$lpfound = false;
$myrefresh = 0;
$myrefresh_id = 0;
$refresh = Session::read('refresh');
if (1 == $refresh) {
    // Check if we should do a refresh of the oLP object (for example after editing the LP).
    // If refresh is set, we regenerate the oLP object from the database (kind of flush).
    Session::erase('refresh');
    $myrefresh = 1;
}

$lp_controller_touched = 1;
$lp_found = false;
$lpObject = Session::read('lpobject');
if (!empty($lpObject)) {
    $oLP = UnserializeApi::unserialize('lp', $lpObject);
    if (isset($oLP) && is_object($oLP)) {
        if (1 == $myrefresh ||
            empty($oLP->cc) ||
            $oLP->cc != $course->getCode() ||
            $oLP->lp_view_session_id != $sessionId
        ) {
            if ($debug) {
                error_log('Course has changed, discard lp object');
                error_log('$oLP->lp_view_session_id: '.$oLP->lp_view_session_id);
                error_log('api_get_session_id(): '.$sessionId);
                error_log('$oLP->cc: '.$oLP->cc);
                error_log('api_get_course_id(): '.$course->getCode());
            }

            if (1 === $myrefresh) {
                $myrefresh_id = $oLP->get_id();
            }
            $oLP = null;
            Session::erase('oLP');
            Session::erase('lpobject');
        } else {
            Session::write('oLP', $oLP);
            $lp_found = true;
        }
    }
}

$lpItem = null;
$lp = null;
if (!empty($lpItemId)) {
    $lpItemRepo = Database::getManager()->getRepository(CLpItem::class);
    $lpItem = $lpItemRepo->find($lpItemId);
}

if ($lpId) {
    // Ignore a learning path that is not linked to the current course.
    /** @var CLp|null $lp */
    $lp = learnpath::lpBelongsToCurrentCourse($lpId) ? $lpRepo->find($lpId) : null;
    // Regenerate a new lp object? Not always as some pages don't need the object (like upload?)
    if ($lp) {
        $logInfo = [
            'tool' => TOOL_LEARNPATH,
            'action' => 'lp_load',
        ];
        Event::registerLog($logInfo);
        $type = $lp->getLpType();

        switch ($type) {
            case CLp::SCORM_TYPE:
                $oLP = new scorm($lp, $courseInfo, $userId);
                if (false !== $oLP) {
                    $lp_found = true;
                }
                break;
            case CLp::LP_TYPE:
            default:
                $oLP = new learnpath($lp, $courseInfo, $userId);
                if (false !== $oLP) {
                    $lp_found = true;
                }
                break;
        }
        Session::write('oLP', $oLP);
    } else {
        // Never fall back to the learning path cached in the session for a lp_id that was refused.
        $lp_found = false;
        $oLP = null;
    }
}
// An item id of the request is only used with the learning path checked above.
if ($lpItem && (null === $lp || (int) $lpItem->getLp()->getIid() !== (int) $lp->getIid())) {
    $lpItem = null;
}

$is_allowed_to_edit = api_is_allowed_to_edit(false, true, false, false);
if (isset($oLP)) {
    // Reinitialises array used by javascript to update items in the TOC.
    $oLP->update_queue = [];
}

$action = !empty($_REQUEST['action']) ? $_REQUEST['action'] : '';
$isCStudioEditorRedirect = 'add_item' === $action
    && 'edit' === (string) ($_GET['teachdoc'] ?? '')
    && !empty($_GET['lp_id']);
if ($isCStudioEditorRedirect) {
    $htmlHeadXtra[] = <<<'HTML'
<script>
document.documentElement.classList.add('cstudio-lp-redirecting');
</script>
<style id="cstudio-lp-redirect-early-style">
html.cstudio-lp-redirecting body {
    background: #fff !important;
}
html.cstudio-lp-redirecting body > * {
    visibility: hidden !important;
}
html.cstudio-lp-redirecting body::before {
    content: "";
    position: fixed;
    inset: 0;
    z-index: 2147482998;
    visibility: visible !important;
    background: #fff;
}
html.cstudio-lp-redirecting body::after {
    content: "Opening CStudio editor...";
    position: fixed;
    left: 50%;
    top: 50%;
    z-index: 2147482999;
    visibility: visible !important;
    transform: translate(-50%, -50%);
    min-width: 250px;
    padding: 72px 32px 28px;
    border-radius: 18px;
    background: #fff url('/plugin/CStudio/img/base/oel_tools.jpg') no-repeat center 22px / 150px auto;
    box-shadow: 0 18px 45px rgba(15, 23, 42, .10);
    color: #1f2937;
    font: 600 15px/1.4 Arial, sans-serif;
    text-align: center;
}
</style>
HTML;
}
if ('GET' === ($_SERVER['REQUEST_METHOD'] ?? 'GET') && 'upload' === $action && $nodeId > 0) {
    header('Location: '.$importUrl);
    exit;
}
if ('POST' === $_SERVER['REQUEST_METHOD']
    && 'edit' === $action
    && $lpItemId > 0
    && isset($_REQUEST['type'])
    && 'dir' === $_REQUEST['type']
    && isset($_POST['submit_button'], $_POST['title'])
) {
    $action = 'edit_item';
}

if ($debug) {
    error_log('Entered lp_controller.php -+- (action: '.$action.')');
}

$goList = static function () use ($listUrl) {
    header('Location: '.$listUrl);
    exit;
};

$redirectToModernTeacherPage = static function (string $url) use ($is_allowed_to_edit): void {
    if (!$is_allowed_to_edit) {
        api_not_allowed(true);
    }

    header('Location: '.$url, true, 302);
    exit;
};

// State-changing teacher actions are plain GET links on a legacy page, which CsrfProtectionListener does not cover:
// they must carry the session token. It is only checked here, never regenerated, so the player is not affected.
$requireToken = static function () use ($goList): void {
    if (!Security::check_token('request')) {
        Display::addFlash(Display::return_message(get_lang('Invalid token'), 'error'));
        $goList();
    }
};

if ('GET' === ($_SERVER['REQUEST_METHOD'] ?? 'GET') && $nodeId > 0) {
    switch ($action) {
        case 'ai_helper':
            $redirectToModernTeacherPage($buildModernLpUrl('/ai-generator'));
            break;

        case 'add_lp':
            $redirectToModernTeacherPage($buildModernLpUrl('/create'));
            break;

        case 'add_audio':
            if (!$lp_found || $lpId <= 0) {
                $goList();
            }

            $extra = ['panel' => 'audio'];
            if ($lpItemId > 0) {
                $extra['item_id'] = $lpItemId;
            }

            $redirectToModernTeacherPage($buildModernLpUrl('/'.$lpId.'/builder', $extra));
            break;

        case 'author_view':
            if (!api_is_platform_admin()) {
                api_not_allowed(true);
            }
            if (!$lp_found || $lpId <= 0) {
                $goList();
            }

            $redirectToModernTeacherPage(
                $buildModernLpUrl('/'.$lpId.'/builder', ['panel' => 'author-price'])
            );
            break;

        case 'add_lp_category':
            $categoryId = (int) ($_GET['id'] ?? 0);
            $suffix = $categoryId > 0
                ? '/categories/'.$categoryId.'/edit'
                : '/categories/create';

            $redirectToModernTeacherPage($buildModernLpUrl($suffix));
            break;

        case 'add_users_to_category':
            $categoryId = (int) ($_GET['id'] ?? 0);
            if ($categoryId <= 0) {
                $goList();
            }

            $redirectToModernTeacherPage(
                $buildModernLpUrl('/categories/'.$categoryId.'/subscriptions')
            );
            break;

        case 'admin_view':
        case 'build':
            if (!$lp_found || $lpId <= 0) {
                $goList();
            }

            $extra = [];
            if (!empty($_GET['updateaudio'])) {
                $extra['panel'] = 'audio';
            }

            $redirectToModernTeacherPage($buildModernLpUrl('/'.$lpId.'/builder', $extra));
            break;

        case 'add_item':
            if (!$lp_found || $lpId <= 0) {
                $goList();
            }

            $extra = [];
            if (isset($_GET['parent'])) {
                $extra['parent'] = (int) $_GET['parent'];
            }

            $redirectToModernTeacherPage(
                $buildModernLpUrl('/'.$lpId.'/builder', $extra)
            );
            break;

        case 'edit':
            if (!$lp_found || $lpId <= 0) {
                $goList();
            }

            $redirectToModernTeacherPage($buildModernLpUrl('/'.$lpId.'/settings'));
            break;
    }
}

// Learning path items are edited, moved and deleted in the learning path
// builder. The former item actions only redirect there and change nothing.
$builderItemPanels = [
    'edit_item' => 'edit',
    'edit_item_prereq' => 'prerequisite',
    'move_item' => '',
    'delete_item' => '',
    'deleteitem' => '',
];
if (isset($builderItemPanels[$action])) {
    if (!$is_allowed_to_edit) {
        api_not_allowed(true);
    }
    if (!$lp_found || $lpId <= 0 || $nodeId <= 0) {
        $goList();
    }

    $extra = [];
    if ($lpItemId > 0) {
        $extra['item_id'] = $lpItemId;
        if ('' !== $builderItemPanels[$action]) {
            $extra['panel'] = $builderItemPanels[$action];
        }
    }

    $redirectToModernTeacherPage($buildModernLpUrl('/'.$lpId.'/builder', $extra));
}

$isAdvancedAccessAllowed = static function (
    CLp $lp,
    int $courseId,
    int $sessionId,
    int $userId
): bool {
    if ($courseId <= 0 || $userId <= 0) {
        return true;
    }

    $entityManager = Database::getManager();
    $courseEntity = api_get_course_entity($courseId);
    $userEntity = api_get_user_entity($userId);

    if (empty($courseEntity) || empty($userEntity)) {
        return true;
    }

    $sessionEntity = null;
    if ($sessionId > 0) {
        $sessionEntity = $entityManager->getReference(Chamilo\CoreBundle\Entity\Session::class, $sessionId);
    }

    $advancedAccessHelper = new LpAdvancedAccessHelper($entityManager);

    return $advancedAccessHelper->isAllowed($courseEntity, $lp, $sessionEntity, $userEntity);
};

if ($action === '' || $action === 'list') {
    $goList();
}
if (in_array($action, ['view','content'], true) && (empty($lpId) || !$lp_found || !is_object($oLP))) {
    $goList();
}
if (!$is_allowed_to_edit
    && in_array($action, ['view', 'content'], true)
    && $lp instanceof CLp
    && !$isAdvancedAccessAllowed($lp, $courseId, $sessionId, $userId)
) {
    Display::addFlash(
        Display::return_message(
            get_lang('This learning path is not available for your user at this time.'),
            'warning'
        )
    );
    $goList();
}
$useExplicitLegacyRuntime = 1 === (int) ($_GET['legacy'] ?? 0);
if ('GET' === ($_SERVER['REQUEST_METHOD'] ?? 'GET')
    && 'view' === $action
    && !$useExplicitLegacyRuntime
    && $nodeId > 0
    && $lpId > 0
) {
    $runtimeParams = $qs;
    $runtimeParams['origin'] = !empty($_GET['origin'])
        ? Security::remove_XSS((string) $_GET['origin'])
        : (isset($_GET['gradebook']) ? 'gradebook' : 'learnpath');
    $requestedItemId = (int) ($_GET['item_id'] ?? $_GET['lp_item_id'] ?? $_GET['id'] ?? 0);
    if ($requestedItemId > 0) {
        $runtimeParams['item_id'] = $requestedItemId;
    }

    header(
        'Location: '.api_get_path(WEB_PATH).'resources/lp/'.$nodeId.'/'.$lpId.'/runtime?'
        .http_build_query($runtimeParams),
        true,
        302
    );
    exit;
}
$eventLpId = $lpId ?: (($lp_found && is_object($oLP)) ? $oLP->get_id() : 0);
$lp_detail_id = 0;
$attemptId = 0;
if ($lp_found && is_object($oLP) && in_array($action, ['view','content'], true)) {
    $lp_detail_id = $oLP->get_current_item_id();
    $attemptId    = $oLP->getCurrentAttempt();
} else {
    $lp_detail_id = !empty($_REQUEST['id']) ? (int)$_REQUEST['id'] : 0;
}

$logInfo = [
    'tool' => TOOL_LEARNPATH,
    'tool_id' => $eventLpId,
    'tool_id_detail' => $lp_detail_id,
    'action_details' => $attemptId,
    'action' => !empty($action) ? $action : 'list',
];
Event::registerLog($logInfo);

$redirectTo = '';
switch ($action) {
    case 'recalculate':
        // Recalculation is now a protected POST operation in the Vue reporting page.
        // Keep old GET URLs as navigation-only compatibility links.
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }

        if (!isset($oLP) || !$lp_found) {
            Display::addFlash(Display::return_message(get_lang('No learning path found'), 'error'));
            $goList();
            exit;
        }

        $userId = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;

        if (0 === $userId) {
            Display::addFlash(Display::return_message(get_lang('User ID not provided'), 'error'));
            $goList();
            exit;
        }

        header('Location: '.$buildModernLpUrl('/'.$lpId.'/reporting', ['studentId' => $userId]));
        exit;
    case 'author_view':
        if (!api_is_platform_admin()) {
            api_not_allowed(true);
        }
        if (!$lp_found) {
            $goList();
        }
        $redirectToModernTeacherPage($buildModernLpUrl('/'.$lpId.'/builder', ['panel' => 'author-price']));
        break;
    case 'send_notify_teacher':
        $requireToken();
        // Send notification to the teacher
        $studentInfo = api_get_user_info();
        $courseName = $courseInfo['title'];
        $courseUrl = $courseInfo['course_public_url'];
        if (!empty($sessionId)) {
            $sessionInfo = api_get_session_info($sessionId);
            $courseName = $sessionInfo['name'];
            $courseUrl .= '?sid='.$sessionId;
        }

        $url = Display::url($courseName, $courseUrl, ['title' => get_lang('Go to the course')]);
        $coachList = CourseManager::get_coachs_from_course($sessionId, $courseId);
        foreach ($coachList as $coach_course) {
            $recipientName = $coach_course['full_name'];
            $coachInfo = api_get_user_info($coach_course['user_id']);

            if (empty($coachInfo)) {
                continue;
            }
            $email = $coachInfo['email'];

            $tplContent = new Template(null, false, false, false, false, false);
            $tplContent->assign('name_teacher', $recipientName);
            $tplContent->assign('name_student', $studentInfo['complete_name']);
            $tplContent->assign('course_name', $courseName);
            $tplContent->assign('course_url', $url);
            $layoutContent = $tplContent->get_template('mail/content_ending_learnpath.tpl');
            $emailBody = $tplContent->fetch($layoutContent);

            MessageManager::send_message_simple(
                $coachInfo['user_id'],
                sprintf(get_lang('Student %s has completed his/her learning paths.'), $studentInfo['complete_name']),
                $emailBody,
                $studentInfo['user_id']
            );
        }
        Display::addFlash(Display::return_message(get_lang('Message Sent')));
        $goList();
        exit;
        break;
    case 'add_item':
        if (!$is_allowed_to_edit || !$lp_found) {
            api_not_allowed(true);
        }
        $redirectToModernTeacherPage($buildModernLpUrl('/'.$lpId.'/builder'));
        break;
    case 'add_users_to_category':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        require 'lp_subscribe_users_to_category.php';
        break;
    case 'add_audio':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        if (!$lp_found) {
            // Check if the learnpath ID was defined, otherwise send back to list
            $goList();
        } else {
            Session::write('refresh', 1);

            if (isset($_REQUEST['id'])) {
                // The item must belong to this learning path (the id comes from the request).
                if (!learnpath::lpItemBelongsToLp((int) $_REQUEST['id'], $lpId)) {
                    api_not_allowed(true);
                }
                $requireToken();
                $lp_item_obj = new learnpathItem((int) $_REQUEST['id']);

                $url = api_get_self().
                    '?action=add_audio&lp_id='.$oLP->lp_id.'&id='.$lp_item_obj->get_id().'&'.api_get_cidreq();

                // Remove audio
                if (isset($_GET['delete_file']) && 1 == $_GET['delete_file']) {
                    $lp_item_obj->removeAudio();
                    Display::addFlash(Display::return_message(get_lang('File deleted')));
                    api_location($url);
                }

                // Upload audio.
                if (isset($_FILES['file']) && !empty($_FILES['file'])) {
                    // Updating the lp.modified_on
                    $oLP->set_modified_on();
                    $lp_item_obj->addAudio();
                    Display::addFlash(Display::return_message(get_lang('File upload succeeded!')));
                    api_location($url);
                }

                // Add audio file from documents.
                if (isset($_REQUEST['document_id']) && !empty($_REQUEST['document_id'])) {
                    $oLP->set_modified_on();
                    $lp_item_obj->add_audio_from_documents($_REQUEST['document_id']);
                    Display::addFlash(Display::return_message(get_lang('Updated')));
                    api_location($url);
                }
            }

            $extra = ['panel' => 'audio'];
            if (isset($_REQUEST['id'])) {
                $extra['item_id'] = (int) $_REQUEST['id'];
            }
            $redirectToModernTeacherPage($buildModernLpUrl('/'.$lpId.'/builder', $extra));
        }
        break;
    case 'add_lp_category':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        require 'lp_add_category.php';
        break;
    case 'ai_helper':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        require 'lp_add_ai_helper.php';
        break;
    case 'move_up_category':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if (isset($_REQUEST['id'])) {
            learnpath::moveUpCategory((int) $_REQUEST['id']);
        }
        $goList();
        break;
    case 'move_down_category':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if (isset($_REQUEST['id'])) {
            learnpath::moveDownCategory((int) $_REQUEST['id']);
        }
        $goList();
        break;
    case 'delete_lp_category':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if (isset($_REQUEST['id'])) {
            $result = learnpath::deleteCategory((int) $_REQUEST['id']);
            if ($result) {
                Display::addFlash(Display::return_message(get_lang('Deleted')));
            }
        }
        $goList();
        break;
    case 'add_lp':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        require 'lp_add.php';
        break;
    case 'admin_view':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        if (!$lp_found) {
            $goList();
        }
        $redirectToModernTeacherPage($buildModernLpUrl('/'.$lpId.'/builder'));
        break;
    case 'auto_launch':
        // Redirect to a specific LP
        if (1 == api_get_course_setting('enable_lp_auto_launch')) {
            if (!$is_allowed_to_edit) {
                api_not_allowed(true);
            }
            $requireToken();
            if (!$lp_found) {
                $goList();
            } else {
                $oLP->set_autolaunch($lpId, (int) ($_GET['status'] ?? 0));
                $goList();
                exit;
            }
        }
        break;
    case 'build':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        if (!$lp_found) {
            $goList();
        } else {
            Session::write('refresh', 1);
            $url = api_get_self()
                .'?action=add_item&type=step&lp_id='.intval($oLP->lp_id)
                .'&'.api_get_cidreq()
                .'&isStudentView=false';
            header('Location: '.$url);
            exit;
        }
        break;
    case 'view_item':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        if (!$lp_found) {
            $goList();
        } else {
            Session::write('refresh', 1);
            require 'lp_view_item.php';
        }
        break;
    case 'copy':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();

        $hideScormCopyLink = api_get_setting('lp.hide_scorm_copy_link');
        if ('true' === $hideScormCopyLink) {
            api_not_allowed(true);
        }

        if (!$lp_found) {
            $goList();
        } else {
            $oLP->copy();
        }
        $goList();
        break;
    case 'export':
        $allowExportToStudents = 'true' === api_get_setting('lp.lp_allow_export_to_students');

        if (!$is_allowed_to_edit && !$allowExportToStudents) {
            api_not_allowed(true);
        }
        $hideScormExportLink = api_get_setting('lp.hide_scorm_export_link');
        if ('true' === $hideScormExportLink) {
            api_not_allowed(true);
        }
        if (!($lp instanceof CLp)) {
            $goList();
        }
        if (CLp::SCORM_TYPE !== (int) $lp->getLpType()) {
            Display::addFlash(Display::return_message(get_lang('Not a SCORM learning path'), 'error'));
            $goList();
        }

        header('Location: '.$buildScormPackageUrl($lpId));
        exit;
    case 'export_to_pdf':
        $hideScormPdfLink = api_get_setting('lp.hide_scorm_pdf_link');
        if ('true' === $hideScormPdfLink) {
            api_not_allowed(true);
        }

        if (!$lp_found) {
            $goList();
        }

        $selectedItems = isset($_GET['items']) ? explode(',', (string) $_GET['items']) : [];
        $selectedItems = array_values(array_filter(
            array_map('intval', $selectedItems),
            static fn (int $itemId): bool => $itemId > 0,
        ));

        header('Location: '.$buildContentPdfUrl($lpId, $selectedItems));
        exit;
    case 'export_to_course_build':
        $allowExport = ('true' === api_get_setting('lp.allow_lp_chamilo_export'));
        if (!$is_allowed_to_edit || !$allowExport || !$lp_found) {
            $goList();
        }

        header('Location: '.$buildChamiloBackupUrl($lpId));
        exit;
    case 'delete':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if (!$lp_found) {
            $goList();
        } else {
            Session::write('refresh', 1);
            $oLP->delete(null, $lpId, 'remove');
            SkillModel::deleteSkillsFromItem($lpId, ITEM_TYPE_LEARNPATH);
            Display::addFlash(Display::return_message(get_lang('Deleted')));
            Session::erase('oLP');
            $goList();
        }
        break;
    case 'toggle_category_visibility':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();

        learnpath::toggleCategoryVisibility((int) ($_REQUEST['id'] ?? 0), (int) ($_REQUEST['new_status'] ?? 0));
        Display::addFlash(Display::return_message(get_lang('Update successful')));
        $goList();
        exit;

        break;
    case 'toggle_visible':
        // Change lp visibility (inside lp tool).
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();

        if ($lp_found) {
            learnpath::toggleVisibility($lpId, (int) ($_REQUEST['new_status'] ?? 0));
            Display::addFlash(Display::return_message(get_lang('Update successful')));
        }
        $goList();
        exit;

        break;
    case 'toggle_category_publish':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();

        learnpath::toggleCategoryPublish((int) ($_REQUEST['id'] ?? 0));
        Display::addFlash(Display::return_message(get_lang('Update successful')));
        $goList();
        exit;

        break;
    case 'toggle_publish':
        // Change lp published status (visibility on homepage).
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if ($lp_found) {
            learnpath::togglePublish($lpId);
            Display::addFlash(Display::return_message(get_lang('Update successful')));
        }
        $goList();
        exit;

        break;
    case 'move_lp_up':
        // Change lp published status (visibility on homepage)
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if ($lp_found) {
            learnpath::move($lpId, 'up');
            Display::addFlash(Display::return_message(get_lang('Update successful')));
        }
        $goList();
        exit;

        break;
    case 'move_lp_down':
        // Change lp published status (visibility on homepage)
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if ($lp_found) {
            learnpath::move($lpId, 'down');
            Display::addFlash(Display::return_message(get_lang('Update successful')));
        }
        $goList();
        exit;

        break;
    case 'edit':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }

        if (!$lp_found) {
            $goList();
        } else {
            Session::write('refresh', 1);
            require 'lp_edit.php';
        }
        break;
    case 'add_sub_item':
        // Add an item inside a dir/chapter.
        // @todo check if this is @deprecated
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        if (!$lp_found) {
            $goList();
        } else {
            Session::write('refresh', 1);
            if (!empty($_REQUEST['parent_item_id'])) {
                $_SESSION['from_learnpath'] = 'yes';
                $_SESSION['origintoolurl'] = 'lp_controller.php?action=admin_view&lp_id='.intval($_REQUEST['lp_id']);
            } else {
                $redirectToModernTeacherPage($buildModernLpUrl('/'.$lpId.'/builder'));
            }
        }
        break;
    case 'restart':
        if (!$lp_found) {
            $goList();
        } else {
            $oLP->restart();
            require 'lp_view.php';
        }
        break;
    case 'last':
        if (!$lp_found) {
            $goList();
        } else {
            $oLP->last();
            require 'lp_view.php';
        }
        break;
    case 'first':
        if (!$lp_found) {
            $goList();
        } else {
            $oLP->first();
            require 'lp_view.php';
        }
        break;
    case 'next':
        if (!$lp_found) {
            $goList();
        } else {
            $oLP->next();
            require 'lp_view.php';
        }
        break;
    case 'previous':
        if (!$lp_found) {
            $goList();
        } else {
            $oLP->previous();
            require 'lp_view.php';
        }
        break;
    case 'content':
        if (!$lp_found) {
            $goList();
        } else {
            $oLP->save_last();

            $requestedItemId = (int) ($_GET['item_id'] ?? $_GET['lp_item_id'] ?? $_GET['id'] ?? 0);
            if ($requestedItemId > 0) {
                $oLP->set_current_item($requestedItemId);
            }

            $oLP->start_current_item();
            require 'lp_content.php';
        }
        break;
    case 'view':
        if (!$lp_found) {
            $goList();
        } else {
            // Accept multiple parameter names for the requested LP item (backward/legacy compat)
            $requestedItemId = (int) ($_REQUEST['item_id'] ?? $_REQUEST['lp_item_id'] ?? $_REQUEST['id'] ?? 0);
            if ($requestedItemId > 0) {
                $oLP->set_current_item($requestedItemId);
            }
            require 'lp_view.php';
        }
        break;
    case 'save':
        if (!$lp_found) {
            $goList();
        } else {
            $oLP->save_item();
            require 'lp_save.php';
        }
        break;
    case 'stats':
        if (!$lp_found) {
            $goList();
        } else {
            $oLP->save_current();
            $oLP->save_last();

            Display::display_reduced_header();
            $output = require 'lp_stats.php';
            echo $output;
            Display::display_reduced_footer();
            exit;
        }
        break;
    case 'list':
        if ($lp_found) {
            Session::write('refresh', 1);
            $oLP->save_last();
        }
        $goList();
        break;
    case 'mode':
        // Switch between fullscreen and embedded mode.
        if (!$lp_found || !is_object($oLP)) {
            $goList();
        }
        $mode = $_REQUEST['mode'] ?? '';
        if ('fullscreen' === $mode) {
            $oLP->mode = 'fullscreen';
        } elseif ('embedded' === $mode) {
            $oLP->mode = 'embedded';
        } elseif ('embedframe' === $mode) {
            $oLP->mode = 'embedframe';
        } elseif ('impress' === $mode) {
            $oLP->mode = 'impress';
        }
        require 'lp_view.php';
        break;
    case 'switch_view_mode':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if (!$lp_found) {
            $goList();
        }
        Session::write('refresh', 1);
        $oLP->update_default_view_mode();

        $goList();
        exit;

        break;
    case 'switch_force_commit':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if (!$lp_found) {
            $goList();
        }
        if ($lp_found) {
            Session::write('refresh', 1);
            $oLP->update_default_scorm_commit();
            Display::addFlash(Display::return_message(get_lang('Updated')));
        }
        $goList();
        exit;

        break;
    case 'switch_attempt_mode':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if (!$lp_found) {
            $goList();
        }
        if ($lp_found) {
            Session::write('refresh', 1);
            $oLP->switch_attempt_mode();
            Display::addFlash(Display::return_message(get_lang('Updated')));
        }
        $goList();
        exit;

        break;
    case 'switch_scorm_debug':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if (!$lp_found) {
            $goList();
        }
        if ($lp_found) {
            Session::write('refresh', 1);
            $oLP->update_scorm_debug();
            Display::addFlash(Display::return_message(get_lang('Updated')));
        }
        $goList();
        exit;
    case 'update_scorm':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }

        if (empty($lpId)) {
            Display::addFlash(Display::return_message(get_lang('No learning path found'), 'error'));
            $goList();
            exit;
        }

        /** @var CLp|null $lp */
        $lp = $lpRepo->find($lpId);
        if (!$lp) {
            Display::addFlash(Display::return_message(get_lang('No learning path found'), 'error'));
            $goList();
            exit;
        }

        if ((int) $lp->getLpType() !== CLp::SCORM_TYPE) {
            Display::addFlash(Display::return_message(get_lang('Not a SCORM learning path'), 'error'));
            $goList();
            exit;
        }

        header('Location: '.$buildUpdateScormUrl($lpId));
        exit;
    case 'return_to_course_homepage':
        if (!$lp_found) {
            $goList();
        } else {
            $oLP->save_current();
            $oLP->save_last();
            $url = $courseInfo['course_public_url'].'?sid='.api_get_session_id();
            $redirectTo = isset($_GET['redirectTo']) ? $_GET['redirectTo'] : '';
            switch ($redirectTo) {
                case 'course_home':
                    $url = api_get_path(WEB_PATH).'course/'.$courseId.'/home?'.api_get_cidreq();
                    break;
                case 'lp_list':
                    $url = 'lp_controller.php?'.api_get_cidreq();
                    break;
                case 'my_courses':
                    $url = api_get_path(WEB_PATH).'courses';
                    break;
                case 'my_sessions':
                    $url = api_get_path(WEB_PATH).'sessions';
                    break;
                case 'portal_home':
                    $url = api_get_path(WEB_PATH);
                    break;
            }
            header('location: '.$url);
            exit;
        }
        break;
    case 'search':
        /* Include the search script, it's smart enough to know when we are
         * searching or not.
         */
        require 'lp_list_search.php';
        break;
    case 'impress':
        if (!$lp_found) {
            $goList();
        } else {
            if (!empty($_REQUEST['item_id'])) {
                $oLP->set_current_item($_REQUEST['item_id']);
            }
            require 'lp_impress.php';
        }
        break;
    case 'set_previous_step_as_prerequisite':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if (!$lp_found) {
            $goList();
        }
        $oLP->set_previous_step_as_prerequisite_for_all_items();
        $url = api_get_self().'?action=add_item&type=step&lp_id='.intval($oLP->lp_id)."&".api_get_cidreq();
        Display::addFlash(Display::return_message(get_lang('Item updated')));
        header('Location: '.$url);
        exit;
        break;
    case 'clear_prerequisites':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if (!$lp_found) {
            $goList();
        }
        $oLP->clearPrerequisites();
        $url = api_get_self().'?action=add_item&type=step&lp_id='.intval($oLP->lp_id)."&".api_get_cidreq();
        Display::addFlash(Display::return_message(get_lang('Item updated')));
        header('Location: '.$url);
        exit;
        break;
    case 'toggle_seriousgame':
        // activate/deactive seriousgame_mode
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();

        if (!$lp_found) {
            $goList();
        }

        Session::write('refresh', 1);
        $oLP->set_seriousgame_mode();
        $goList();
        break;
    case 'report':
        require 'lp_report.php';
        break;
    case 'dissociate_forum':
        if (!$is_allowed_to_edit) {
            api_not_allowed(true);
        }
        $requireToken();
        if (!$lp_found) {
            $goList();
        }
        if (!isset($_GET['id'])) {
            break;
        }

        $selectedItem = null;
        foreach ($oLP->items as $item) {
            if ($item->db_id != $_GET['id']) {
                continue;
            }
            $selectedItem = $item;
        }

        if (!empty($selectedItem)) {
            $lpItemRepo = Container::getLpItemRepository();
            $forumThreadRepo = Container::getForumThreadRepository();
            /** @var CLpItem $lpItem */
            $lpItem = $lpItemRepo->find($_GET['id']);
            if ($lpItem) {
                $title = $lpItem->getTitle().' '.$lpItem->getIid();
                $thread = $forumThreadRepo->getForumThread($title, $course);

                if (!empty($thread)) {
                    $thread->setItem(null);
                    $forumThreadRepo->update($thread);

                    Display::addFlash(
                        Display::return_message(get_lang('Dissociate forum'), 'success')
                    );
                }
            }
        }

        header('Location:'.api_get_self().'?'.http_build_query([
            'action' => 'add_item',
            'type' => 'step',
            'lp_id' => $oLP->lp_id,
        ]));
        exit;
        break;
    case 'add_final_item':
        if (!$is_allowed_to_edit || !$lp_found) {
            api_not_allowed(true);
        }

        $redirectToModernTeacherPage($buildModernLpUrl('/'.$lpId.'/builder'));
        break;
    default:
        $goList();
        break;
}

if (!empty($oLP)) {
    Session::write('lpobject', serialize($oLP));
    if ($debug > 0) {
        error_log('lpobject is serialized in session', 0);
    }
}

if (!empty($redirectTo)) {
    header("Location: $redirectTo");
    exit;
}
