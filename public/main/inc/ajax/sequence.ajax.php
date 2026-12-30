<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Repository\SequenceResourceRepository;

require_once __DIR__.'/../global.inc.php';

$action = $_REQUEST['a'] ?? null;
$id = $_REQUEST['id'] ?? null;
$type = $_REQUEST['type'] ?? null;

$em = Database::getManager();
/** @var SequenceResourceRepository $sequenceResourceRepository */
$sequenceResourceRepository = $em->getRepository(SequenceResource::class);

switch ($action) {
    // The old administration editor has been replaced by the checked Symfony API.
    case 'graph':
    case 'get_icon':
    case 'delete_vertex':
    case 'load_resource':
    case 'save_resource':
    case 'get_initial_resource':
        if (!api_protect_global_admin_script()) {
            exit;
        }
        http_response_code(410);
        exit;
    case 'get_requirements':
        $sessionId = isset($_REQUEST['sid']) ? (int) $_REQUEST['sid'] : 0;
        $userId = api_get_user_id();

        $resourceName = '';
        $template = '';
        switch ($type) {
            case SequenceResource::SESSION_TYPE:
                $resourceData = api_get_session_info($id);
                $resourceName = $resourceData['title'];
                $template = 'session_requirements.tpl';
                break;
            case SequenceResource::COURSE_TYPE:
                $resourceData = api_get_course_info_by_id($id);
                $resourceName = $resourceData['title'];
                $template = 'course_requirements.tpl';
                break;
        }
        // Close the session as we don't need it any further
        session_write_close();

        if (empty($resourceData) || empty($template)) {
            exit;
        }

        $sequences = $sequenceResourceRepository->getRequirements($id, $type);

        if (empty($sequences)) {
            exit;
        }

        $sequenceList = $sequenceResourceRepository->checkRequirementsForUser($sequences, $type, $userId, $sessionId);
        $allowSubscription = $sequenceResourceRepository->checkSequenceAreCompleted($sequenceList);

        $view = new Template(null, false, false, false, false, false);
        $view->assign('sequences', $sequenceList);
        $view->assign('sequence_type', $type);
        $view->assign('allow_subscription', $allowSubscription);

        if ($allowSubscription) {
            $view->assign(
                'subscribe_button',
                CoursesAndSessionsCatalog::getRegisteredInSessionButton(
                    $id,
                    $resourceName,
                    false
                )
            );
        }

        $template = $view->get_template('sequence_resource/'.$template);

        $view->display($template);

        break;
}
