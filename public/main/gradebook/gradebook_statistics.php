<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;

require_once __DIR__.'/../inc/global.inc.php';

api_protect_course_script(true);
api_block_anonymous_users();

$categoryId = (int) ($_GET['selecteval'] ?? 0);
GradebookUtils::protectElementInCurrentCourse('EVAL', $categoryId);

// The teachers have this page in Vue. The learners, who only see it from the old list of assessments, still need this one.
if (Container::$container->get(IsAllowedToEditHelper::class)->check(coach: true)) {
    header('Location: /gradebook/redirect?'.http_build_query(['view' => 'evaluation-statistics'] + $_GET));

    exit;
}
$eval = Evaluation::load($categoryId);
if (!isset($eval[0])) {
    api_not_allowed(true);
}
/** @var Evaluation $eval */
$eval = $eval[0];

if ($eval->get_category_id() < 0) {
    // if category id is negative, then the evaluation's origin is a link
    $link = LinkFactory::get_evaluation_link($eval->get_id());
    $currentcat = Category::load($link->get_category_id());
} else {
    $currentcat = Category::load($eval->get_category_id());
}

$interbreadcrumb[] = [
    'url' => Category::getUrl().'selectcat='.$currentcat[0]->get_id(),
    'name' => get_lang('Assessments'),
];

if (api_is_allowed_to_edit()) {
    $interbreadcrumb[] = [
        'url' => 'gradebook_view_result.php?selecteval='.$categoryId.'&'.api_get_cidreq(),
        'name' => get_lang('Assessment details'),
    ];
}
$displayScore = ScoreDisplay::instance();

Display::display_header(get_lang('Evaluation statistics'));
DisplayGradebook::display_header_result(
    $eval,
    $currentcat[0]->get_id(),
    0,
    'statistics'
);

// Bad, Regular, Good  - User definitions
$displays = $displayScore->get_custom_score_display_settings();

if (!$displayScore->is_custom() || empty($displays)) {
    if (api_is_platform_admin() || api_is_course_admin()) {
        echo '<div class="tw-gradebook-edit-container mx-auto w-full mt-4 px-4 sm:px-4 lg:px-4">';
        echo Display::return_message(get_lang('Please enable Skills ranking'), 'error', false);
        echo '</div>';
    }
} else {
    $allresults = Result::load(null, null, $eval->get_id());
    $nr_items = [];
    foreach ($displays as $itemsdisplay) {
        $nr_items[$itemsdisplay['display']] = 0;
    }

    $resultcount = 0;
    foreach ($allresults as $result) {
        $score = $result->get_score();
        if (isset($score)) {
            $display = $displayScore->display_score(
                [$score, $eval->get_max()],
                SCORE_CUSTOM,
                SCORE_ONLY_CUSTOM,
                true
            );
            $nr_items[$display]++;
            $resultcount++;
        }
    }

    $keys = array_keys($nr_items);
    // find the region with the most scores, this is 100% of the bar
    $highest_ratio = 0;
    foreach ($keys as $key) {
        if ($nr_items[$key] > $highest_ratio) {
            $highest_ratio = $nr_items[$key];
        }
    }

    // Generate table
    $html = '<table class="table table-hover table-striped data_table" cellspacing="0" cellpadding="3">';
    $html .= '<tr><th>'.get_lang('Skills ranking').'</th>';
    $html .= '<th>'.get_lang('Percentage').'</th>';
    $html .= '<th>'.get_lang('Number of users').'</th></tr>';
    $counter = 0;

    $model = ExerciseLib::getCourseScoreModel();
    foreach ($keys as $key) {
        $bar = ($highest_ratio > 0 ? ($nr_items[$key] / $highest_ratio) * 100 : 0);
        $html .= '<tr class="row_'.(0 == $counter % 2 ? 'odd' : 'even').'">';
        $html .= '<td width="150">'.$key.'</td>';
        if (empty($model)) {
            $html .= '<td width="550">'.Display::bar_progress($bar).'</td>';
        } else {
            $html .= '<td width="550">'.ExerciseLib::convertScoreToModel($bar).'</td>';
        }

        $html .= '<td style="text-align:end;">'.$nr_items[$key].'</td>';
        $html .= '</tr>';
        $counter++;
    }
    $html .= '</table>';
    echo '<div class="tw-gradebook-edit-container mx-auto w-full mt-4 px-4 sm:px-4 lg:px-4">';
    echo $html;
    echo '</div>';
}
Display :: display_footer();
