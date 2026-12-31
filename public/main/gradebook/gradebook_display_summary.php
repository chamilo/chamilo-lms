<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use ChamiloSession as Session;

require_once __DIR__.'/../inc/global.inc.php';
$current_course_tool = TOOL_GRADEBOOK;

api_protect_course_script(true);
api_set_more_memory_and_time_limits();
api_block_anonymous_users();
GradebookUtils::block_students();

// The teachers have this page in Vue.
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)
    && Container::$container->get(IsAllowedToEditHelper::class)->check(coach: true)
) {
    header('Location: /gradebook/redirect?'.http_build_query(['view' => 'students'] + $_GET));

    exit;
}

$cat_id = isset($_GET['selectcat']) ? (int) $_GET['selectcat'] : null;
$action = isset($_GET['action']) && $_GET['action'] ? $_GET['action'] : null;

switch ($action) {
    case 'export_all':
    case 'download':
        GradebookUtils::protectElementInCurrentCourse('CATE', (int) $cat_id);
        break;
    case 'add_comment':
        GradebookUtils::protectElementInCurrentCourse('CATE', $_GET['gradebook_id'] ?? 0);
        break;
}

$sessionId = api_get_session_id();
$courseInfo = api_get_course_info();
$statusToFilter = empty($sessionId) ? STUDENT : 0;

$userList = CourseManager::getUserListFromCourseId(
    api_get_course_int_id(),
    $sessionId,
    null,
    null,
    $statusToFilter
);

$loadStats = [];
if ('true' === api_get_setting('gradebook_detailed_admin_view')) {
    $loadStats = [1, 2, 3];
}

/*Session::write('use_gradebook_cache', false);
$useCache = ('true' === api_get_setting('gradebook.gradebook_use_apcu_cache'));
$cacheAvailable = api_get_configuration_value('apc') && $useCache;

if ($cacheAvailable) {
    $cacheDriver = new \Doctrine\Common\Cache\ApcuCache();
    $cacheDriver->deleteAll();
    $cacheDriver->flushAll();
}*/

switch ($action) {
    case 'export_all':
        //Session::write('use_gradebook_cache', true);
        $cats = Category::load(
            $cat_id,
            null,
            0,
            null,
            null,
            null,
            null
        );
        /** @var Category $cat */
        $cat = $cats[0];
        $allcat = $cat->get_subcategories(
            null,
            api_get_course_int_id(),
            api_get_session_id()
        );
        $alleval = $cat->get_evaluations(
            null,
            true,
            api_get_course_int_id(),
            api_get_session_id()
        );
        $alllink = $cat->get_links(
            null,
            true,
            api_get_course_int_id(),
            api_get_session_id()
        );

        $gradebooktable = new GradebookTable(
            $cat,
            $allcat,
            $alleval,
            $alllink,
            [], // params
            true, // $exportToPdf
            false, // showteacher
            null,
            $userList,
            $loadStats
        );

        $key = $gradebooktable->getPreloadDataKey();
        // preloads data
        Session::erase($key);
        $defaultData = $gradebooktable->preloadData();

        $tpl = new Template('', false, false, false);
        $params = [
            'pdf_title' => sprintf(get_lang('Grades from course: %s'), $courseInfo['name']),
            'session_info' => '',
            'course_info' => '',
            'pdf_date' => '',
            'course_code' => api_get_course_id(),
            'student_info' => null,
            'show_grade_generated_date' => true,
            'show_real_course_teachers' => false,
            'show_teacher_as_myself' => false,
            'orientation' => 'P',
        ];
        $pdf = new PDF('A4', $params['orientation'], $params, $tpl);
        $counter = 0;
        $htmlList = [];
        foreach ($userList as $index => $value) {
            $htmlList[] = GradebookUtils::generateTable(
                $courseInfo,
                $value['user_id'],
                $cats,
                false,
                true,
                $userList,
                $pdf
            );
            $counter++;
        }

        if (!empty($htmlList)) {
            $counter = 0;
            $content = '';
            foreach ($htmlList as $value) {
                $content .= $value.'<pagebreak>';
                $counter++;
            }

            $tempFile = api_get_path(SYS_ARCHIVE_PATH).uniqid('gradebook_export_all').'.html';
            file_put_contents($tempFile, $content);
            $pdf->html_to_pdf(
                $tempFile,
                null,
                null,
                false,
                true,
                true
            );
        }

        // Delete calc_score session data
        Session::erase('calc_score');
        break;
    case 'download':
        $userId = isset($_GET['user_id']) && $_GET['user_id'] ? $_GET['user_id'] : null;
        $cats = Category::load(
            $cat_id,
            null,
            0,
            null,
            null,
            null,
            null
        );
        GradebookUtils::generateTable($courseInfo, $userId, $cats, false, false, $userList);
        break;
    case 'add_comment':
        if (!api_is_allowed_to_edit()) {
            exit;
        }
        $userId = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
        $gradeBookId = isset($_GET['gradebook_id']) ? (int) $_GET['gradebook_id'] : 0;
        $comment = '';
        $commentInfo = GradebookUtils::getComment($gradeBookId, $userId);
        if ($commentInfo) {
            $comment = $commentInfo['comment'];
        }
        $ajaxPath = api_get_path(WEB_AJAX_PATH).'gradebook.ajax.php?'.api_get_cidreq().'&a=add_gradebook_comment';
        $save = Display::return_message(get_lang('Saved.'));
        echo '<script>
            $(function() {
                $("form").on("submit", function(e) {
                   e.preventDefault();
                   $.ajax({
                        url: "'.$ajaxPath.'",
                        data: {
                            gradebook_id: "'.$gradeBookId.'",
                            user_id: "'.$userId.'",
                            comment: $("#comment").val()
                        },
                        success: function(data) {
                            $(".result").html("'.addslashes($save).'");
                        }
                    });
                });
            });
        </script>';
        $student = api_get_user_info($userId);
        $form = new FormValidator('add_comment');
        $form->addLabel(get_lang('User'), htmlspecialchars($student['complete_name'], ENT_QUOTES, 'UTF-8'));
        $form->addTextarea('comment', get_lang('Comment'), ['id' => 'comment']);
        $form->addHtml('<div class="result"></div>');
        $form->addButtonSave(get_lang('Save'));
        $form->setDefaults(['comment' => $comment]);
        $form->display();
        exit;
        break;
}

$course_code = api_get_course_id();

$interbreadcrumb[] = [
    'url' => Category::getUrl(),
    'name' => get_lang('Assessments'),
];

$this_section = SECTION_COURSES;

$pageTitle = get_lang('Students list report');
Display::display_header($pageTitle);

$defaultBackUrl = Category::getUrl();
if (null !== $cat_id) {
    $defaultBackUrl .= 'selectcat='.(int) $cat_id;
}

$backUrl = $defaultBackUrl;

$referer = $_SERVER['HTTP_REFERER'] ?? '';
if (!empty($referer)) {
    $platformHost = (string) parse_url(api_get_path(WEB_PATH), PHP_URL_HOST);
    $refererHost = (string) parse_url($referer, PHP_URL_HOST);
    if (empty($refererHost)) {
        $backUrl = $referer;
    } elseif (!empty($platformHost) && $refererHost === $platformHost) {
        $backUrl = $referer;
    }
}

echo '<div class="mb-4">';
echo Display::url(
    Display::getMdiIcon(ActionIcon::BACK, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Back')),
    $backUrl,
    ['class' => 'inline-flex items-center']
);
echo '</div>';

echo '<div class="mb-4">';
echo Display::page_header($pageTitle);
echo '</div>';

$allowSkillRelItem = ('true' === api_get_setting('skill.allow_skill_rel_items'));

echo '<div class="flex justify-end mb-4">';
if (count($userList) > 0) {
    $url = api_get_self().'?action=export_all&'.api_get_cidreq().'&selectcat='.$cat_id;
    echo Display::url(get_lang('Export all to PDF'), $url, ['class' => 'btn btn--plain']);
}
echo '</div>';

if (0 == count($userList)) {
    echo Display::return_message(get_lang('No results available'), 'warning');
} else {
    $allowComments = ('true' === api_get_setting('gradebook.allow_gradebook_comments'));

    echo '<div class="mt-4 overflow-x-auto">';
    echo '<table class="table table-hover table-striped table-bordered data_table w-full">';
    echo '<thead>';
    echo '<tr>';
    echo '<th>'.get_lang('Learner').'</th>';
    echo '<th style="width: 30%;">'.get_lang('Action').'</th>';
    echo '</tr>';
    echo '</thead>';
    echo '<tbody>';

    foreach ($userList as $index => $value) {
        $userData = htmlspecialchars(api_get_person_name($value['firstname'], $value['lastname']), ENT_QUOTES, 'UTF-8').' ('.$value['username'].')';

        echo '<tr>';
        echo '<td>'.$userData.'</td>';

        echo '<td>';
        echo '<div class="flex flex-wrap gap-2">';

        if ($allowSkillRelItem) {
            $url = api_get_path(WEB_CODE_PATH).
                'gradebook/skill_rel_user.php?'.api_get_cidreq().'&user_id='.$value['user_id'].'&selectcat='.$cat_id;

            echo Display::url(
                get_lang('Skills'),
                $url,
                ['class' => 'btn btn--plain']
            );
        }

        $url = api_get_self().'?'.api_get_cidreq().'&action=download&user_id='.$value['user_id'].'&selectcat='.$cat_id;
        echo Display::url(
            get_lang('Export to PDF'),
            $url,
            ['target' => '_blank', 'class' => 'btn btn--plain']
        );

        if ($allowComments) {
            $url = api_get_self().'?'.api_get_cidreq().'&action=add_comment&user_id='.$value['user_id'].'&gradebook_id='.$cat_id;
            echo Display::url(
                get_lang('Add gradebook comment'),
                $url,
                ['target' => '_blank', 'class' => 'ajax btn btn--plain']
            );
        }

        echo '</div>';
        echo '</td>';

        echo '</tr>';
    }

    echo '</tbody>';
    echo '</table>';
    echo '</div>';
}

Display::display_footer();
