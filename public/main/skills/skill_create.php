<?php
/* For licensing terms, see /license.txt */

/**
 * Create skill form.
 *
 * @author Angel Fernando Quiroz Campos <angel.quiroz@beeznest.com>
 */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillAdministrationVoter;
use Chamilo\CoreBundle\Service\Admin\SkillAdministrationFields;
use Chamilo\CoreBundle\Service\Admin\SkillAdministrationLegacyGuard;
use Chamilo\CoreBundle\Service\Admin\SkillAdministrationScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

$this_section = SECTION_PLATFORM_ADMIN;

api_protect_admin_script(false, 'true' === api_get_setting('allow_hr_skills_management'));
SkillModel::isAllowed();

$target = null;
$parent = filter_var($_GET['parent'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
$parent = false === $parent ? 0 : $parent;
if ($parent > 1) {
    $parentSkill = Container::getSkillRepository()->find($parent);
    if (!$parentSkill || !Container::getAuthorizationChecker()->isGranted(SkillAdministrationVoter::WRITE, $parentSkill)) {
        api_not_allowed(true);
        exit;
    }
}
$path = '/admin/skill-definitions/create';
$params = $parent > 0 ? ['parent' => $parent] : [];
if (!Container::getAuthorizationChecker()->isGranted(SkillAdministrationVoter::WRITE, $target)) {
    api_not_allowed(true);
    exit;
}

$fields = new SkillAdministrationFields(Database::getManager());
if ($fields->supportsVue()) {
    if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    if ('skill-wheel' === ($_GET['origin'] ?? '')) {
        $params['origin'] = 'skill-wheel';
        $returnId = filter_var($_GET['return_skill'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false !== $returnId) {
            $params['return_skill'] = $returnId;
        }
    }
    header('Location: '.$path.([] !== $params ? '?'.http_build_query($params) : ''));
    exit;
}

// Unported custom fields retain the original FormValidator form and CSRF protection.
$requestStack = new RequestStack();
$requestStack->push(Container::getRequest() ?? Request::createFromGlobals());
$scope = new SkillAdministrationScope(Container::getAccessUrlRepository(), Container::getAccessUrlScopeHelper(), $requestStack);
$guard = new SkillAdministrationLegacyGuard(Database::getManager(), $scope);


/* Process data */
$skillParentId = $parent;
$returnToSkillWheel = 'skill-wheel' === ($_REQUEST['origin'] ?? '');
$returnSkillId = isset($_REQUEST['return_skill']) ? (int) $_REQUEST['return_skill'] : $skillParentId;
$skillWheelUrl = Container::getRouter()->generate('skill_wheel');
if ($returnSkillId > 0) {
    $skillWheelUrl .= '?'.http_build_query(['skillId' => $returnSkillId]);
}

$interbreadcrumb[] = ['url' => 'index.php', 'name' => get_lang('Administration')];
$interbreadcrumb[] = $returnToSkillWheel
    ? ['url' => $skillWheelUrl, 'name' => get_lang('Skills wheel')]
    : ['url' => 'skill_list.php', 'name' => get_lang('Manage skills')];

$formDefaultValues = ['acquirable' => 1];

$objSkill = new SkillModel();
if ($skillParentId > 0) {
    $skillParentInfo = $objSkill->getSkillInfo($skillParentId);

    $formDefaultValues = [
        'parent_id' => $skillParentInfo['id'],
        'gradebook_id' => [],
        'acquirable' => 1,
    ];

    foreach ($skillParentInfo['gradebooks'] as $gradebook) {
        $formDefaultValues['gradebook_id'][] = (int) $gradebook['id'];
    }
}

/* Form */
$createForm = new FormValidator('skill_create', 'post', api_get_self().'?'.http_build_query(['parent' => $skillParentId, 'origin' => $returnToSkillWheel ? 'skill-wheel' : '', 'return_skill' => $returnSkillId]));
$createForm->addHeader(get_lang('Create skill'));
$returnParams = $objSkill->setForm($createForm, []);
if ($returnToSkillWheel) {
    $createForm->addHidden('origin', 'skill-wheel');
    $createForm->addHidden('return_skill', $returnSkillId);
}

$jquery_ready_content = $returnParams['jquery_ready_content'];

// the $jquery_ready_content variable collects all functions that will be load in the $(document).ready javascript function
if (!empty($jquery_ready_content)) {
    $htmlHeadXtra[] = '<script>
    $(function () {
        '.$jquery_ready_content.'
    });
    </script>';
}

$createForm->setDefaults($formDefaultValues);

if ($createForm->validate()) {
    try {
        $skillValues = $guard->prepare(api_get_current_user(), 0, $createForm->getSubmitValues());
    } catch (InvalidArgumentException $exception) {
        Display::addFlash(Display::return_message(get_lang($exception->getMessage()), 'error'));
        header('Location: '.api_get_path(WEB_CODE_PATH).'skills/skill_create.php?'.http_build_query(['parent' => $skillParentId, 'origin' => $returnToSkillWheel ? 'skill-wheel' : '', 'return_skill' => $returnSkillId]));
        exit;
    }
    $created = $objSkill->add($skillValues);

    if ($created) {
        $skillValues['item_id'] = $created;
        $extraFieldValue = new ExtraFieldValue('skill');
        $extraFieldValue->saveFieldValues($skillValues);
        $url = api_get_path(WEB_CODE_PATH).'skills/skill_edit.php?id='.$created;
        $link = Display::url(htmlspecialchars($skillValues['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $url);
        Display::addFlash(
            Display::return_message(get_lang('The skill has been created').': '.$link, 'success', false)
        );
    } else {
        Display::addFlash(
            Display::return_message(get_lang('Cannot create skill'), 'error')
        );
    }

    if ($returnToSkillWheel) {
        $destinationSkillId = $created ? (int) $created : $returnSkillId;
        $redirectUrl = api_get_path(WEB_PATH).'skill/wheel';
        if ($destinationSkillId > 0) {
            $redirectUrl .= '?'.http_build_query(['skillId' => $destinationSkillId]);
        }
    } else {
        $redirectUrl = api_get_path(WEB_CODE_PATH).'skills/skill_list.php';
    }

    header('Location: '.$redirectUrl);
    exit;
}

if ($returnToSkillWheel) {
    $toolbar = Display::toolbarAction('toolbar', [
        Display::url(
            Display::getMdiIcon(
                ActionIcon::BACK,
                'ch-tool-icon',
                null,
                ICON_SIZE_MEDIUM,
                get_lang('Skills wheel')
            ),
            $skillWheelUrl,
            ['title' => get_lang('Skills wheel')]
        ),
    ]);
} else {
    $toolbar = $objSkill->getToolbar();
}

$tpl = new Template(get_lang('Create skill'));
$tpl->assign('content', $toolbar.$createForm->returnForm());
$tpl->display_one_col_template();
