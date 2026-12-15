<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\SpecialDocumentExportHelper;

/**
 * Special exports: zip of the documents of all courses, or of the selected courses and sessions.
 *
 * @author Jhon Hinojosa
 * @author Julio Montoya Fixing pclzip folder + some clean
 */
$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script(true);
api_set_more_memory_and_time_limits();

$this_section = SECTION_PLATFORM_ADMIN;
$interbreadcrumb[] = ['url' => 'index.php', 'name' => get_lang('Administration')];
$interbreadcrumb[] = ['url' => '/admin/analytics', 'name' => get_lang('Analytics')];

$nameTools = get_lang('Special exports');
$errorMessage = '';
$showSelectForm = false;

$courses = special_export_courses();
$form = special_export_form();
$isPost = 'POST' === ($_SERVER['REQUEST_METHOD'] ?? '');

// The export is heavy and triggered by a POST that carries the session token: a forged request is ignored.
if ($isPost && isset($_POST['action']) && 'course_select_form' === $_POST['action']) {
    if (!Security::check_token('post')) {
        $errorMessage = get_lang('Not allowed');
    } else {
        $selection = special_export_parse_selection($_POST['resource'] ?? [], $courses);
        if ([] === $selection) {
            $errorMessage = get_lang('There were no courses registered or may not have made the association with the sessions');
        } elseif (!special_export_send($courses, $selection)) {
            $errorMessage = get_lang('There were no courses registered or may not have made the association with the sessions');
        }
    }
} elseif ($isPost && isset($_POST['backup_option']) && $form->validate()) {
    if ('full_backup' === $_POST['backup_option']) {
        if ([] === $courses || !special_export_send($courses, null)) {
            $errorMessage = get_lang('There were no courses registered or may not have made the association with the sessions');
        }
    } elseif ('select_items' === $_POST['backup_option']) {
        $showSelectForm = true;
    }
}

Display::display_header($nameTools);

echo Display::page_header($nameTools);

if (!$isPost) {
    echo Display::return_message(get_lang("The special exports feature is meant to help an instructional controller to export all courses documents in one unique step. Another option lets you choose the courses you want to export, and will export documents present in these courses' sessions as well. This is a very heavy operation, and we recommend you do not start it during normal usage hours of your portal. Do it in a quieter period. If you don't need all the contents at once, try to export courses documents directly from the course maintenance tool inside the course itself."));
}

echo Display::return_message(get_lang('Documents that are drafts (not published) are included in the export: their file name ends with (#) before the extension.'));

if ('' !== $errorMessage) {
    echo Display::return_message($errorMessage, 'error');
}

if ($showSelectForm) {
    if ([] === $courses) {
        echo Display::return_message(get_lang('There were no courses registered or may not have made the association with the sessions'), 'error');
        $form->display();
    } else {
        echo Display::return_message(get_lang('If you want to export courses containing sessions, which will ensure that these seansido included in the export to any of that will have to choose in the list.'), 'normal');
        special_export_select_form($courses);
    }
} else {
    $form->display();
}

Display::display_footer();

/**
 * Courses (and their sessions) the current user may export: every course for a platform admin,
 * only the courses and sessions of the sessions he administers for a session admin, always limited
 * to the access URLs the user manages.
 *
 * @return array<int, array{id: int, title: string, code: string, directory: string, sessions: array<int, string>}>
 */
function special_export_courses(): array
{
    $sessionIds = null;
    if (!api_is_platform_admin()) {
        $sessionIds = array_map(
            'intval',
            SessionManager::getSessionsFollowedByUser(api_get_user_id(), SESSIONADMIN, null, null, false, false, true)
        );
    }

    $courses = Container::getCourseRepository()->getCoursesWithSessionsForExport($sessionIds);
    $user = api_get_user_entity();
    if (null === $user || [] === $courses) {
        return [];
    }

    $managed = Container::getAccessUrlScopeHelper()->filterManagedCourseIds($user, array_keys($courses));

    $courses = array_intersect_key($courses, array_flip($managed));

    // The sessions of a course may be registered on other access URLs than the ones the user manages.
    $scope = Container::getAccessUrlScopeHelper();
    foreach ($courses as $courseId => $course) {
        $allowedSessions = $scope->filterManagedSessionIds($user, array_keys($course['sessions']));
        $courses[$courseId]['sessions'] = array_intersect_key($course['sessions'], array_flip($allowedSessions));
    }

    return $courses;
}

/**
 * Turns the posted resource[courseId][sessionId] checkboxes into courseId => session ids, keeping
 * only the courses and sessions the user may export.
 *
 * @param mixed                                                                                                      $posted
 * @param array<int, array{id: int, title: string, code: string, directory: string, sessions: array<int, string>}> $courses
 *
 * @return array<int, list<int>>
 */
function special_export_parse_selection($posted, array $courses): array
{
    $selection = [];
    if (!is_array($posted)) {
        return $selection;
    }

    foreach ($posted as $courseId => $sessions) {
        $courseId = (int) $courseId;
        if (!isset($courses[$courseId])) {
            continue;
        }
        $selection[$courseId] = [];
        if (!is_array($sessions)) {
            continue;
        }
        foreach (array_keys($sessions) as $sessionId) {
            $sessionId = (int) $sessionId;
            if (isset($courses[$courseId]['sessions'][$sessionId])) {
                $selection[$courseId][] = $sessionId;
            }
        }
    }

    return $selection;
}

function special_export_form(): FormValidator
{
    $form = new FormValidator('special_exports', 'post');
    $form->protect();
    $renderer = $form->defaultRenderer();
    $renderer->setCustomElementTemplate('<div>{element}</div> ');
    $form->addElement('radio', 'backup_option', '', get_lang('Special create full backup'), 'full_backup');
    $form->addElement('radio', 'backup_option', '', get_lang('Special let me select items'), 'select_items');
    $form->addElement('html', '<br />');
    $form->addButtonExport(get_lang('Create a backup'));
    $form->addProgress();
    $form->setDefaults(['backup_option' => 'full_backup']);

    return $form;
}

/**
 * The list of courses with a checkbox for each of their sessions; replaces the course tree of the
 * course copy tool, which no longer builds this list.
 *
 * @param array<int, array{id: int, title: string, code: string, directory: string, sessions: array<int, string>}> $courses
 */
function special_export_select_form(array $courses): void
{
    $encoding = api_get_system_encoding();
    echo '<form method="post" name="course_select_form" action="'.htmlspecialchars(api_get_self(), ENT_QUOTES, $encoding).'">';
    echo '<input type="hidden" name="action" value="course_select_form" />';
    echo Security::get_HTML_token();
    foreach ($courses as $course) {
        $courseId = (int) $course['id'];
        echo '<div class="mb-4"><strong>'.htmlspecialchars($course['title'].' ('.$course['code'].')', ENT_QUOTES, $encoding).'</strong>';
        echo '<div><label><input type="checkbox" name="resource['.$courseId.'][0]" /> '.get_lang('Documents').'</label></div>';
        foreach ($course['sessions'] as $sessionId => $sessionTitle) {
            echo '<div><label><input type="checkbox" name="resource['.$courseId.']['.(int) $sessionId.']" /> '
                .htmlspecialchars($sessionTitle, ENT_QUOTES, $encoding).'</label></div>';
        }
        echo '</div>';
    }
    echo '<button class="btn btn--success" type="submit">'.get_lang('Validate').'</button>';
    echo '</form>';
}

/**
 * Builds the zip in the archive folder and sends it. Replaces the PclZip + download.php hand-off
 * (PclZip is no longer loadable and download.php stops at its first statement). Returns false, and
 * sends nothing, when there is no file to export.
 *
 * @param array<int, array{id: int, title: string, code: string, directory: string, sessions: array<int, string>}> $courses
 * @param array<int, list<int>>|null                                                                                $selection
 */
function special_export_send(array $courses, ?array $selection): bool
{
    $helper = Container::$container->get(SpecialDocumentExportHelper::class);
    $entries = $helper->collectEntries($courses, $selection);
    if ([] === $entries) {
        return false;
    }

    $directory = api_get_path(SYS_ARCHIVE_PATH).'special_export/';
    if (!is_dir($directory)) {
        mkdir($directory, api_get_permissions_for_new_directories());
    }
    foreach (glob($directory.'*') ?: [] as $oldFile) {
        // Files left by an interrupted export are deleted after 4 hours.
        if (is_file($oldFile) && time() - filemtime($oldFile) > 4 * 3600) {
            unlink($oldFile);
        }
    }

    $temporary = tempnam($directory, 'zip');
    if (false === $temporary) {
        return false;
    }
    $stream = fopen($temporary, 'wb');
    $added = false !== $stream ? $helper->writeZip($stream, $entries) : 0;
    if (false !== $stream) {
        fclose($stream);
    }
    if (0 === $added) {
        unlink($temporary);

        return false;
    }

    $name = 'full_export_'.date('Ymd').'.zip';
    Event::event_download($name.' (folder)');

    session_write_close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="'.$name.'"');
    header('Content-Length: '.filesize($temporary));
    header('Cache-Control: private, no-store');
    readfile($temporary);
    unlink($temporary);

    exit;
}
