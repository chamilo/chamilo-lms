<?php
/* For licensing terms, see /license.txt */

/**
 * Skill edit form.
 *
 * @author Angel Fernando Quiroz Campos <angel.quiroz@beeznest.com>
 */

use Chamilo\CoreBundle\Entity\Skill;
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

$targetId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$target = false !== $targetId ? Container::getSkillRepository()->find($targetId) : null;
if (!$target) {
    api_not_allowed(true);
    exit;
}
$path = '/admin/skill-definitions/'.$targetId.'/edit';
$params = [];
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
$skillId = $targetId;
$returnToSkillWheel = 'skill-wheel' === ($_REQUEST['origin'] ?? '');
$skillWheelUrl = Container::getRouter()->generate('skill_wheel');
if ($skillId > 0) {
    $skillWheelUrl .= '?'.http_build_query(['skillId' => $skillId]);
}

$interbreadcrumb[] = ['url' => 'index.php', 'name' => get_lang('Administration')];
$interbreadcrumb[] = $returnToSkillWheel
    ? ['url' => $skillWheelUrl, 'name' => get_lang('Skills wheel')]
    : ['url' => 'skill_list.php', 'name' => get_lang('Manage skills')];

$objSkill = new SkillModel();
$objGradebook = new Gradebook();
$skillInfo = $objSkill->getSkillInfo($skillId);

$em = Database::getManager();
$skill = $em->find(Skill::class, $skillId);
$skill->setTranslatableLocale(Container::getParameter('locale'));
$em->refresh($skill);

if (empty($skillInfo)) {
    api_not_allowed(true);
}

$allGradebooks = $objGradebook->find('all');

$skillDefaultInfo = [
    'id' => $skillInfo['id'],
    'title' => $skill->getTitle(),
    'short_code' => $skill->getShortCode(),
    'description' => $skillInfo['description'],
    'acquirable' => $skill->isAcquirable() ? 1 : 0,
    'parent_id' => $skillInfo['extra']['parent_id'],
    'criteria' => $skillInfo['criteria'],
    'gradebook_id' => [],
];

foreach ($skillInfo['gradebooks'] as $gradebook) {
    $skillDefaultInfo['gradebook_id'][] = $gradebook['id'];
}

$gradebookList = [];
foreach ($allGradebooks as $gradebook) {
    $gradebookList[$gradebook['id']] = $gradebook['title'];
}

/* Form */
$editForm = new FormValidator('skill_edit', 'post', api_get_self().'?'.http_build_query(['id' => $skillId, 'origin' => $returnToSkillWheel ? 'skill-wheel' : '', 'return_skill' => $skillId]));
$editForm->addHeader(get_lang('Edit skill'));
$returnParams = $objSkill->setForm($editForm, $skillInfo);
if ($returnToSkillWheel) {
    $editForm->addHidden('origin', 'skill-wheel');
    $editForm->addHidden('return_skill', $skillId);
}

$jquery_ready_content = $returnParams['jquery_ready_content'];

// the $jquery_ready_content variable collects all functions that will be load
// in the $(document).ready javascript function
if (!empty($jquery_ready_content)) {
    $htmlHeadXtra[] = '<script>
    $(function () {
        '.$jquery_ready_content.'
    });
    </script>';
}

$editForm->setDefaults($skillDefaultInfo);
if ($editForm->validate()) {
    try {
        $skillValues = $guard->prepare(api_get_current_user(), $skillId, $editForm->getSubmitValues());
    } catch (InvalidArgumentException $exception) {
        Display::addFlash(Display::return_message(get_lang($exception->getMessage()), 'error'));
        header('Location: '.api_get_path(WEB_CODE_PATH).'skills/skill_edit.php?'.http_build_query(['id' => $skillId, 'origin' => $returnToSkillWheel ? 'skill-wheel' : '']));
        exit;
    }
    $updated = $objSkill->edit($skillValues);

    $extraFieldValue = new ExtraFieldValue('skill');
    $extraFieldValue->saveFieldValues($skillValues);

    if ($updated) {
        Display::addFlash(
            Display::return_message(
                get_lang('The skill has been updated'),
                'success'
            )
        );
    } else {
        Display::addFlash(
            Display::return_message(
                get_lang('Cannot update skill'),
                'error'
            )
        );
    }

    $redirectUrl = $returnToSkillWheel
        ? $skillWheelUrl
        : api_get_path(WEB_CODE_PATH).'skills/skill_list.php';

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
    $toolbar = $objSkill->getToolBar();
}

/* view */
$tpl = new Template(get_lang('Edit skill'));
$tpl->assign('content', $toolbar.$editForm->returnForm());
$tpl->display_one_col_template();
