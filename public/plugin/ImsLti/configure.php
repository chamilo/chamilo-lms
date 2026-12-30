<?php
/* For license terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\LtiBundle\Entity\ExternalTool;
use Chamilo\PluginBundle\Form\FrmEdit;
use Chamilo\PluginBundle\ImsLti\Form\FrmAdd;

require_once __DIR__.'/../../main/inc/global.inc.php';

api_protect_course_script();
api_protect_teacher_script();

$plugin = ImsLtiPlugin::create();

if (!$plugin->isEnabled()) {
    api_not_allowed(true);
}

$em = Database::getManager();
$toolsRepo = $em->getRepository(ExternalTool::class);

/** @var ExternalTool|null $baseTool */
$baseTool = isset($_REQUEST['type']) ? $toolsRepo->find((int) $_REQUEST['type']) : null;
$action = !empty($_REQUEST['action']) ? $_REQUEST['action'] : 'add';

$course = api_get_course_entity(api_get_course_int_id());

/** @var ExternalTool[] $allTools */
$allTools = $toolsRepo->findAll();

$addedTools = array_values(array_filter(
    $allTools,
    fn (ExternalTool $tool): bool => null !== $plugin->findCourseToolByLink($course, $tool)
        || null !== $tool->getFirstResourceLinkFromCourseSession($course)
));

$addedToolIds = array_map(
    static fn (ExternalTool $tool): int => $tool->getId(),
    $addedTools
);

$globalTools = array_values(array_filter(
    $allTools,
    fn (ExternalTool $tool): bool => null === $tool->getFirstResourceLink()
        && !in_array($tool->getId(), $addedToolIds, true)
));

if ($baseTool && null !== $baseTool->getFirstResourceLink()) {
    Display::addFlash(
        Display::return_message($plugin->get_lang('ToolNotAvailable'), 'warning')
    );

    $session = Container::getSession();

    if ($session && method_exists($session, 'save')) {

        $session->save();

    }


    header('Location: '.api_get_self().'?'.api_get_cidreq());
    exit;
}

$categories = Category::load(null, null, $course->getId());

switch ($action) {
    case 'add':
        $form = new FrmAdd('ims_lti_add_tool', [], $baseTool);
        $form->build();

        if ($baseTool) {
            $form->addHidden('type', $baseTool->getId());
        }

        if ($form->validate()) {
            $formValues = $form->getSubmitValues();

            foreach (['jwks_url', 'launch_url', 'login_url', 'redirect_url'] as $urlField) {
                if (!empty($formValues[$urlField]) && !ImsLtiPlugin::isHttpUrl($formValues[$urlField])) {
                    Display::addFlash(
                        Display::return_message(get_lang('Insert a valid URL'), 'error')
                    );

                    $session = Container::getSession();

                    if ($session && method_exists($session, 'save')) {
                        $session->save();
                    }

                    header('Location: '.api_get_self().'?'.api_get_cidreq());
                    exit;
                }
            }

            $tool = new ExternalTool();

            if ($baseTool) {
                $tool = clone $baseTool;
                $tool->setParent($baseTool);
            }

            $tool
                ->setTitle($formValues['name'])
                ->setDescription(
                    empty($formValues['description']) ? null : $formValues['description']
                )
                ->setCustomParams(
                    empty($formValues['custom_params']) ? null : $formValues['custom_params']
                )
                ->setDocumenTarget($formValues['document_target'])
                ->setPrivacy(
                    !empty($formValues['share_name']),
                    !empty($formValues['share_email']),
                    !empty($formValues['share_picture'])
                );

            if (!empty($formValues['replacement_user_id'])) {
                $tool->setReplacementForUserId($formValues['replacement_user_id']);
            }

            if (!$baseTool) {
                if (ImsLti::V_1P3 === $formValues['version']) {
                    $tool
                        ->setVersion(ImsLti::V_1P3)
                        ->setLaunchUrl($formValues['launch_url'])
                        ->setClientId(
                            ImsLti::generateClientId()
                        )
                        ->setLoginUrl($formValues['login_url'])
                        ->setRedirectUrl($formValues['redirect_url'])
                        ->setAdvantageServices(
                            [
                                'ags' => $formValues['1p3_ags'] ?? LtiAssignmentGradesService::AGS_NONE,
                                'nrps' => $formValues['1p3_nrps'],
                            ]
                        )
                        ->setJwksUrl($formValues['jwks_url']);

                    $tool->publicKey = $formValues['public_key'];
                } elseif (ImsLti::V_1P1 === $formValues['version']) {
                    if (empty($formValues['consumer_key']) && empty($formValues['shared_secret'])) {
                        try {
                            $launchUrl = $plugin->getLaunchUrlFromCartridge($formValues['launch_url']);
                        } catch (Exception $e) {
                            Display::addFlash(
                                Display::return_message($e->getMessage(), 'error')
                            );

                            $session = Container::getSession();

                            if ($session && method_exists($session, 'save')) {

                                $session->save();

                            }


                            header('Location: '.api_get_self().'?'.api_get_cidreq());
                            exit;
                        }

                        $tool->setLaunchUrl($launchUrl);
                    } else {
                        $tool
                            ->setLaunchUrl($formValues['launch_url'])
                            ->setConsumerKey($formValues['consumer_key'])
                            ->setSharedSecret($formValues['shared_secret']);
                    }
                }
            }

            if (null === $baseTool || ($baseTool && !$baseTool->isActiveDeepLinking())) {
                $tool->setActiveDeepLinking(
                    !empty($formValues['deep_linking'])
                );
            }

            $em->persist($tool);
            $em->flush();

            if ($tool->getVersion() === ImsLti::V_1P3) {
                $advServices = $tool->getAdvantageServices();

                if (LtiAssignmentGradesService::AGS_NONE !== $advServices['ags']) {
                    $lineItemResource = new LtiLineItemsResource(
                        $tool->getId(),
                        $course->getId()
                    );
                    $lineItemResource->createLineItem(
                        ['label' => $tool->getTitle(), 'scoreMaximum' => 100]
                    );

                    Display::addFlash(
                        Display::return_message($plugin->get_lang('GradebookEvaluationCreated'), 'success')
                    );
                }
            }

            if (!$tool->isActiveDeepLinking()) {
                $plugin->addCourseTool($course, $tool);
            }

            Display::addFlash(
                Display::return_message($plugin->get_lang('ToolAdded'), 'success')
            );

            $session = Container::getSession();

            if ($session && method_exists($session, 'save')) {

                $session->save();

            }


            header('Location: '.api_get_self().'?'.api_get_cidreq());
            exit;
        }

        $form->setDefaultValues();
        break;
    case 'edit':
        /** @var ExternalTool|null $tool */
        $tool = null;

        if (!empty($_REQUEST['id'])) {
            $tool = $em->find(ExternalTool::class, (int) $_REQUEST['id']);
        }

        $toolBelongsToCourse = $tool
            && (
                null !== $plugin->findCourseToolByLink($course, $tool)
                || null !== $tool->getFirstResourceLinkFromCourseSession($course)
            );

        if (empty($tool) || !$toolBelongsToCourse) {
            api_not_allowed(
                true,
                Display::return_message($plugin->get_lang('ToolNotAvailable'), 'error')
            );

            break;
        }

        $form = new FrmEdit('ims_lti_edit_tool', [], $tool);
        $form->build(false);

        if ($form->validate()) {
            $formValues = $form->getSubmitValues();

            foreach (['jwks_url', 'launch_url', 'login_url', 'redirect_url'] as $urlField) {
                if (!empty($formValues[$urlField]) && !ImsLtiPlugin::isHttpUrl($formValues[$urlField])) {
                    Display::addFlash(
                        Display::return_message(get_lang('Insert a valid URL'), 'error')
                    );

                    $session = Container::getSession();

                    if ($session && method_exists($session, 'save')) {
                        $session->save();
                    }

                    header('Location: '.api_get_self().'?'.api_get_cidreq());
                    exit;
                }
            }

            $tool
                ->setTitle($formValues['name'])
                ->setDescription(
                    empty($formValues['description']) ? null : $formValues['description']
                )
                ->setActiveDeepLinking(
                    !empty($formValues['deep_linking'])
                )
                ->setCustomParams(
                    empty($formValues['custom_params']) ? null : $formValues['custom_params']
                )
                ->setDocumenTarget($formValues['document_target'])
                ->setPrivacy(
                    !empty($formValues['share_name']),
                    !empty($formValues['share_email']),
                    !empty($formValues['share_picture'])
                );

            if (!empty($formValues['replacement_user_id'])) {
                $tool->setReplacementForUserId($formValues['replacement_user_id']);
            }

            if (null === $tool->getParent()) {
                if ($tool->getVersion() === ImsLti::V_1P3) {
                    $tool
                        ->setLaunchUrl($formValues['launch_url'])
                        ->setLoginUrl($formValues['login_url'])
                        ->setRedirectUrl($formValues['redirect_url'])
                        ->setAdvantageServices(
                            [
                                'ags' => $formValues['1p3_ags'] ?? LtiAssignmentGradesService::AGS_NONE,
                                'nrps' => $formValues['1p3_nrps'],
                            ]
                        )
                        ->setJwksUrl($formValues['jwks_url']);

                    $tool->publicKey = $formValues['public_key'];
                } elseif ($tool->getVersion() === ImsLti::V_1P1) {
                    $tool
                        ->setLaunchUrl($formValues['launch_url'])
                        ->setConsumerKey($formValues['consumer_key'])
                        ->setSharedSecret($formValues['shared_secret']);
                }
            }

            $em->persist($tool);
            $em->flush();

            $courseTool = $plugin->findCourseToolByLink($course, $tool);

            if ($courseTool) {
                $plugin->updateCourseTool($courseTool, $tool);
            }

            Display::addFlash(
                Display::return_message($plugin->get_lang('ToolEdited'), 'success')
            );

            $session = Container::getSession();

            if ($session && method_exists($session, 'save')) {

                $session->save();

            }


            header('Location: '.api_get_self().'?'.api_get_cidreq());
            exit;
        }

        $form->setDefaultValues();
        break;
    default:
        api_not_allowed(true);
        break;
}

$template = new Template($plugin->get_lang('AddExternalTool'));
$template->assign('type', $baseTool ? $baseTool->getId() : null);
$template->assign('added_tools', $addedTools);
$template->assign('global_tools', $globalTools);
$template->assign('form', $form->returnForm());
$template->assign('page_title', $plugin->get_lang('AddExternalTool'));
$template->assign('page_description', $plugin->get_lang('CreateExternalToolDescription'));
$template->assign('back_url', api_get_path(WEB_PLUGIN_PATH).'ImsLti/configure.php?'.api_get_cidreq());

$content = $template->fetch('ImsLti/view/add.tpl');

$actions = Display::url(
    Display::return_icon('add.png', $plugin->get_lang('AddExternalTool'), [], ICON_SIZE_MEDIUM),
    api_get_self().'?'.api_get_cidreq()
);

$courseNodeId = (int) ($course->getResourceNode()?->getId() ?? 0);

if (!empty($categories) && $courseNodeId > 0) {
    $gradebookUrl = api_get_path(WEB_PATH).'resources/gradebook/'.$courseNodeId.'/?'.api_get_cidreq().'&'.http_build_query([
        'categoryId' => (int) $categories[0]->get_id(),
        'source' => 'lti',
    ]);

    $actions .= Display::url(
        Display::getMdiIcon('certificate', '', null, ICON_SIZE_MEDIUM, get_lang('MakeQualifiable')),
        $gradebookUrl,
        ['title' => get_lang('MakeQualifiable')]
    );
}

$template->assign('actions', Display::toolbarAction('lti_toolbar', [$actions]));
$template->assign('content', $content);
$template->display_one_col_template();
