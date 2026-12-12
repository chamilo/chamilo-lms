<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

use Chamilo\CoreBundle\Framework\Container;

/**
 * This is a learning path creation and player tool in Chamilo - previously learnpath_handler.php.
 *
 * @author Patrick Cool
 * @author Denes Nagy
 * @author Roan Embrechts, refactoring and code cleaning
 * @author Yannick Warnier <ywarnier@beeznest.org> - cleaning and update for new SCORM tool
 * @author Julio Montoya <gugli100@gmail.com> Adding formvalidator support
 */
$this_section = SECTION_COURSES;
api_protect_course_script();

$htmlHeadXtra[] = '<script>
function activate_start_date() {
	if(document.getElementById(\'start_date_div\').style.display == \'none\') {
		document.getElementById(\'start_date_div\').style.display = \'block\';
	} else {
		document.getElementById(\'start_date_div\').style.display = \'none\';
	}
}

function activate_end_date() {
    if(document.getElementById(\'end_date_div\').style.display == \'none\') {
        document.getElementById(\'end_date_div\').style.display = \'block\';
    } else {
        document.getElementById(\'end_date_div\').style.display = \'none\';
    }
}
</script>';

/* Constants and variables */

$lpId = (int) ($_REQUEST['lp_id'] ?? 0);
$is_allowed_to_edit = api_is_allowed_to_edit(false, true, false, false);

// Only treat student view as enabled if it was explicitly passed in the URL.
// This avoids picking it up from cookies/$_REQUEST.
$rawQuery = $_SERVER['QUERY_STRING'] ?? '';
$hasStudentViewInUrl = 1 === preg_match('/(?:^|&)isStudentView=/i', $rawQuery);
$isStudentView = $hasStudentViewInUrl && filter_var($_GET['isStudentView'] ?? 'false', \FILTER_VALIDATE_BOOLEAN);

if (!$is_allowed_to_edit || $isStudentView) {
    $course = api_get_course_entity(api_get_course_int_id());
    $nodeId = method_exists($course, 'getResourceNode') && $course->getResourceNode()
        ? (int) $course->getResourceNode()->getId()
        : 0;

    $cid = (int) ($_REQUEST['cid'] ?? api_get_course_int_id());
    $sid = (int) ($_REQUEST['sid'] ?? api_get_session_id());

    $qs = ['cid' => $cid];
    if ($sid > 0) {
        $qs['sid'] = $sid;
    }
    if (isset($_REQUEST['gid'])) {
        $qs['gid'] = (int) $_REQUEST['gid'];
    }
    if (isset($_REQUEST['gradebook'])) {
        $qs['gradebook'] = (int) $_REQUEST['gradebook'];
    }

    // Preserve student view only if it was explicitly requested.
    if ($isStudentView) {
        $qs['isStudentView'] = 'true';
    }

    $listUrl = api_get_path(WEB_PATH).'resources/lp/'.$nodeId.'?'.http_build_query($qs);
    header('Location: '.$listUrl);

    exit;
}

if (api_is_in_gradebook()) {
    $interbreadcrumb[] = [
        'url' => Category::getUrl(),
        'name' => get_lang('Assessments'),
    ];
}

$interbreadcrumb[] = [
    'url' => 'lp_controller.php?action=list&'.api_get_cidreq(),
    'name' => get_lang('Learning paths'),
];

$lpRepo = Container::getLpRepository();
$form = new FormValidator(
    'lp_add',
    'post',
    api_get_path(WEB_CODE_PATH).'lp/lp_controller.php?'.api_get_cidreq()
);

// Form title
$form->addHeader(get_lang('To start, give a title to your course'));

// Title
if ('true' === api_get_setting('editor.save_titles_as_html')) {
    $form->addHtmlEditor(
        'lp_name',
        get_lang('Learning path name'),
        true,
        false,
        ['ToolbarSet' => 'TitleAsHtml']
    );
} else {
    $form->addElement(
        'text',
        'lp_name',
        api_ucfirst(get_lang('Learning path name')),
        ['autofocus' => 'autofocus']
    );
}
$form->applyFilter('lp_name', 'html_filter');
$form->addRule('lp_name', get_lang('Required field'), 'required');

$form->addElement('hidden', 'post_time', time());
$form->addElement('hidden', 'action', 'add_lp');

$form->addButtonAdvancedSettings('advanced_params');
$form->addHtml('<div id="advanced_params_options" style="display:none">');

$items = learnpath::getCategoryFromCourseIntoSelect(
    api_get_course_int_id(),
    true
);
$form->addSelect('category_id', get_lang('Category'), $items);

// accumulate_scorm_time
$form->addCheckBox(
    'accumulate_scorm_time',
    null,
    get_lang('When enabled, the session time for SCORM Learning Paths will be cumulative, otherwise, it will only be counted from the last update time.'),
    []
);

// Start date
$form->addCheckBox(
    'activate_start_date_check',
    null,
    get_lang('Enable start time'),
    ['onclick' => 'activate_start_date()']
);
$form->addElement('html', '<div id="start_date_div" style="display:block;">');
$form->addDateTimePicker('published_on', get_lang('Publication date'));
$form->addElement('html', '</div>');

// End date
$form->addCheckBox(
    'activate_end_date_check',
    null,
    get_lang('Enable end time'),
    ['onclick' => 'activate_end_date()']
);
$form->addElement('html', '<div id="end_date_div" style="display:none;">');
$form->addDateTimePicker('expired_on', get_lang('Expiration date'));
$form->addElement('html', '</div>');

$subscriptionSettings = learnpath::getSubscriptionSettings();
if ($subscriptionSettings['allow_add_users_to_lp']) {
    $form->addElement(
        'checkbox',
        'subscribe_users',
        null,
        get_lang('Subscribe users to learning path')
    );
}

$extraField = new ExtraField('lp');
$extra = $extraField->addElements($form, 0, ['lp_icon']);

SkillModel::addSkillsToForm($form, ITEM_TYPE_LEARNPATH, 0);

$form->addElement('html', '</div>');

$defaults['activate_start_date_check'] = 1;
$defaults['accumulate_scorm_time'] = 0;
if ('true' === api_get_setting('scorm_cumulative_session_time')) {
    $defaults['accumulate_scorm_time'] = 1;
}

$defaults['published_on'] = api_get_local_time();
$defaults['expired_on'] = api_get_local_time(time() + 86400);

$form->setDefaults($defaults);
$form->addButtonCreate(get_lang('Continue'));
$form->protect();

if ($form->validate()) {
    $published_on = null;
    if (isset($_REQUEST['activate_start_date_check'])
        && 1 == $_REQUEST['activate_start_date_check']
    ) {
        $published_on = $_REQUEST['published_on'];
    }

    $expired_on = null;
    if (isset($_REQUEST['activate_end_date_check'])
        && 1 == $_REQUEST['activate_end_date_check']
    ) {
        $expired_on = $_REQUEST['expired_on'];
    }

    // Only a category the form offered: those of the current course.
    $categoryId = $request->request->getInt('category_id');
    if (!isset($items[$categoryId])) {
        $categoryId = 0;
    }

    $lp = learnpath::add_lp(
        api_get_course_id(),
        $_REQUEST['lp_name'],
        '',
        'chamilo',
        'manual',
        '',
        $published_on,
        $expired_on,
        $categoryId
    );
    $lpId = $lp->getIid();
    if ($lpId) {
        // Create temp form validator to save skills
        $form = new FormValidator('lp_add');
        $form->addSelect('skills', 'skills');
        SkillModel::saveSkills($form, ITEM_TYPE_LEARNPATH, $lpId);

        $extraFieldValue = new ExtraFieldValue('lp');
        $_REQUEST['item_id'] = $lpId;
        $extraFieldValue->saveFieldValues($_REQUEST);

        // TODO: Maybe create a first directory directly to avoid bugging the user with useless queries
        /*$_SESSION['oLP'] = new learnpath(
            api_get_course_id(),
            $lp,
            api_get_user_id()
        );*/

        $lp->setSubscribeUsers(isset($_REQUEST['subscribe_users']) ? 1 : 0);
        $lp->setAccumulateScormTime(1 === (int) $_REQUEST['accumulate_scorm_time'] ? 1 : 0);
        $lpRepo->update($lp);

        $url = api_get_self().'?action=add_item&type=step&lp_id='.$lpId.'&'.api_get_cidreq();
        header("Location: $url&isStudentView=false");

        exit;
    }

    $url = api_get_self().'?action=list&'.api_get_cidreq();
    header("Location: $url&isStudentView=false");

    exit;
}

Display::display_header(get_lang('Create new learning path'), 'Path');

$actions = '<a href="lp_controller.php?'.api_get_cidreq().'">'.
    Display::getMdiIcon('arrow-left-bold-box', 'ch-tool-icon', '', 32, get_lang('Back to learning paths'))
    .'</a>';
echo Display::toolbarAction('toolbar', [$actions]);

echo Display::return_message(
    get_lang(
        '<strong>Welcome</strong> to the Chamilo Course authoring tool.<br />Create your courses step-by-step. The table of contents will appear to the left.'
    ),
    'normal',
    false
);

if ($_POST && empty($_REQUEST['lp_name'])) {
    echo Display::return_message(
        get_lang('The form contains incorrect or incomplete data. Please check your input.'),
        'error',
        false
    );
}

$form->display();

Display::display_footer();
