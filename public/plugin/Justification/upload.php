<?php
/* For license terms, see /license.txt */

require_once __DIR__.'/../../main/inc/global.inc.php';

api_block_anonymous_users();

$plugin = Justification::create();
$tool = 'justification';
$userId = api_get_user_id();

if ($userId <= 0 || !$plugin->isEnabled()) {
    api_not_allowed(true);
}

$documents = $plugin->getList();

if ('POST' === $_SERVER['REQUEST_METHOD']) {
    if (!Security::check_token('post')) {
        api_not_allowed(true);
    }

    Security::clear_token();

    $ownUrl = api_get_path(WEB_PLUGIN_PATH).'Justification/upload.php';
    $justificationId = (int) ($_POST['justification_id'] ?? 0);

    switch ($_POST['action'] ?? '') {
        case 'edit_date':
            $userJustification = $plugin->getUserJustification($justificationId);
            $document = $userJustification ? $plugin->getJustification($userJustification['justification_document_id']) : null;
            // Only the documents with a date given by the user.
            if (empty($document['date_manual_on']) || $userId !== $userJustification['user_id']) {
                api_not_allowed(true);
            }
            $plugin->setUserJustificationDate($justificationId, (string) ($_POST['date_validity'] ?? ''), $userId);
            Display::addFlash(Display::return_message(get_lang('Updated')));
            header('Location: '.$ownUrl);
            exit;
        case 'delete':
            if (!$plugin->deleteJustificationOfUser($justificationId, $userId)) {
                api_not_allowed(true);
            }
            Display::addFlash(Display::return_message(get_lang('Deleted')));
            header('Location: '.$ownUrl);
            exit;
        case 'notify':
            $sent = $plugin->notifyCompletedJustifications($userId);
            if ($sent) {
                Display::addFlash(Display::return_message(get_lang('Message Sent')));
            }
            header('Location: '.$ownUrl.($sent ? '?sent=1' : ''));
            exit;
    }

    $documentId = isset($_POST['justification_document_id']) ? (int) $_POST['justification_document_id'] : 0;
    $manualDate = isset($_POST['date_validity']) ? trim((string) $_POST['date_validity']) : null;
    $file = $_FILES['justification_file'] ?? [];

    if ($plugin->saveUploadedJustification($userId, $documentId, $file, $manualDate)) {
        Display::addFlash(Display::return_message($plugin->get_lang('JustificationSaved')));
    } else {
        Display::addFlash(Display::return_message($plugin->get_lang('UploadFailed'), 'warning'));
    }

    header('Location: '.api_get_path(WEB_PLUGIN_PATH).'Justification/upload.php');
    exit;
}

$existingRows = $plugin->getUserJustificationList($userId);
$existingByDocument = [];
foreach ($existingRows as $row) {
    $existingByDocument[(int) $row['justification_document_id']][] = $row;
}

$token = Security::get_token();
$content = '<section class="w-full space-y-6">';
$content .= '
    <div class="rounded-2xl border border-gray-25 bg-white p-6 shadow-sm">
        <div class="flex flex-col gap-2 md:flex-row md:items-center md:justify-between">
            <div>
                <h2 class="text-2xl font-semibold text-gray-90">'.$plugin->get_lang('MyJustifications').'</h2>
                <p class="text-sm text-gray-90">'.$plugin->get_lang('MyJustificationsHelp').'</p>
            </div>
            '.(!isset($_GET['sent']) && $plugin->hasCompletedJustifications($userId) ? '
            <form method="post" action="'.api_get_self().'">
                <input type="hidden" name="sec_token" value="'.$token.'">
                <input type="hidden" name="action" value="notify">
                <button class="inline-flex items-center gap-2 rounded-xl bg-primary px-4 py-2 text-sm font-semibold text-white hover:opacity-90" type="submit">
                    <span class="mdi mdi-email-outline"></span>
                    <span>'.$plugin->get_lang('SendNotificationToAllAdmins').'</span>
                </button>
            </form>
            ' : '').'
        </div>
    </div>';

if (empty($documents)) {
    $content .= '
    <div class="rounded-2xl border border-gray-25 bg-gray-15 p-10 text-center">
        <div class="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-full bg-white text-primary shadow-sm">
            <span class="mdi mdi-file-document-alert-outline text-2xl"></span>
        </div>
        <p class="text-base font-semibold text-gray-90">'.$plugin->get_lang('NoRequiredJustificationDocuments').'</p>
        <p class="text-sm text-gray-90">'.$plugin->get_lang('NoRequiredJustificationDocumentsHelp').'</p>
    </div>';
} else {
    $content .= '<div class="grid gap-4">';
    foreach ($documents as $document) {
        $documentId = (int) $document['id'];
        $existingFiles = $existingByDocument[$documentId] ?? [];
        $documentName = Security::remove_XSS((string) $document['title']);
        $documentCode = Security::remove_XSS((string) $document['code']);
        $documentComment = Security::remove_XSS((string) $document['comment']);
        $hasManualDate = !empty($document['date_manual_on']);
        $validityDate = $existingFiles[0]['date_validity'] ?? '';
        $filesHtml = '';

        foreach ($existingFiles as $existing) {
            $existingId = (int) $existing['id'];
            $existingDate = (string) $existing['date_validity'];
            $isExpired = '' !== $existingDate && $existingDate < api_get_local_time();
            $hiddenFields = '
                            <input type="hidden" name="sec_token" value="'.$token.'">
                            <input type="hidden" name="justification_id" value="'.$existingId.'">';
            $filesHtml .= '
                        <div class="inline-flex flex-wrap items-center gap-2 rounded-full px-3 py-1 text-sm '.($isExpired ? 'bg-warning text-gray-90' : 'bg-success text-white').'">
                            <span class="mdi '.($isExpired ? 'mdi-alert-circle-outline' : 'mdi-check-circle-outline').'"></span>
                            <span>'.$plugin->get_lang('Uploaded').'</span>
                            <span>'.Security::remove_XSS(basename((string) $existing['file_path'])).'</span>
                            '.($existingDate ? '<span>'.$plugin->get_lang('ValidUntil').' '.Security::remove_XSS($existingDate).'</span>' : '').'
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <a
                                href="'.$plugin->getUserJustificationDownloadUrl($existingId).'"
                                class="inline-flex h-9 w-9 items-center justify-center rounded-full text-primary hover:bg-support-1"
                                title="'.$plugin->get_lang('DownloadFile').'"
                                aria-label="'.$plugin->get_lang('DownloadFile').'"
                            >
                                <span class="mdi mdi-download"></span>
                            </a>
                            <form method="post" action="'.api_get_self().'" onsubmit="return confirm(this.dataset.confirm);" data-confirm="'.api_htmlentities(get_lang('Are you sure?'), ENT_QUOTES).'">'.$hiddenFields.'
                                <input type="hidden" name="action" value="delete">
                                <button
                                    class="inline-flex h-9 w-9 items-center justify-center rounded-full text-danger hover:bg-support-1"
                                    type="submit"
                                    title="'.get_lang('Delete').'"
                                    aria-label="'.get_lang('Delete').'"
                                >
                                    <span class="mdi mdi-delete"></span>
                                </button>
                            </form>
                            '.($hasManualDate ? '
                            <form class="flex items-center gap-2" method="post" action="'.api_get_self().'">'.$hiddenFields.'
                                <input type="hidden" name="action" value="edit_date">
                                <input
                                    class="rounded-xl border border-gray-25 bg-white px-3 py-2 text-sm text-gray-90"
                                    type="date"
                                    name="date_validity"
                                    value="'.Security::remove_XSS($existingDate).'"
                                    aria-label="'.$plugin->get_lang('ValidityDate').'"
                                    required
                                >
                                <button
                                    class="inline-flex h-9 w-9 items-center justify-center rounded-full text-primary hover:bg-support-1"
                                    type="submit"
                                    title="'.get_lang('Update').'"
                                    aria-label="'.get_lang('Update').'"
                                >
                                    <span class="mdi mdi-calendar-edit"></span>
                                </button>
                            </form>
                            ' : '').'
                        </div>';
        }

        $content .= '
        <div id="'.$documentCode.'" class="rounded-2xl border border-gray-25 bg-white p-6 shadow-sm">
            <div class="flex flex-col gap-6 lg:flex-row lg:items-start lg:justify-between">
                <div class="space-y-2">
                    <div class="flex items-center gap-3">
                        <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-support-1 text-primary">
                            <span class="mdi mdi-file-document-outline text-xl"></span>
                        </div>
                        <div>
                            <h3 class="text-lg font-semibold text-gray-90">'.$documentName.'</h3>
                            <p class="text-xs uppercase tracking-wide text-gray-90">'.$documentCode.'</p>
                        </div>
                    </div>
                    '.($documentComment ? '<p class="text-sm text-gray-90">'.$documentComment.'</p>' : '').'
                    '.($existingFiles ? $filesHtml : '
                        <div class="inline-flex items-center gap-2 rounded-full bg-warning px-3 py-1 text-sm text-gray-90">
                            <span class="mdi mdi-alert-circle-outline"></span>
                            <span>'.$plugin->get_lang('PendingUpload').'</span>
                        </div>
                    ').'
                </div>

                <form class="w-full space-y-3 lg:max-w-md" method="post" enctype="multipart/form-data" action="'.api_get_self().'">
                    <input type="hidden" name="sec_token" value="'.$token.'">
                    <input type="hidden" name="justification_document_id" value="'.$documentId.'">
                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-90" for="justification_file_'.$documentId.'">'.$plugin->get_lang('SelectFile').'</label>
                        <input
                            id="justification_file_'.$documentId.'"
                            class="w-full rounded-xl border border-gray-25 bg-white px-3 py-2 text-sm text-gray-90"
                            type="file"
                            name="justification_file"
                            accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"
                            required
                        >
                    </div>
                    '.($hasManualDate ? '
                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-90" for="date_validity_'.$documentId.'">'.$plugin->get_lang('ValidityDate').'</label>
                        <input
                            id="date_validity_'.$documentId.'"
                            class="w-full rounded-xl border border-gray-25 bg-white px-3 py-2 text-sm text-gray-90"
                            type="date"
                            name="date_validity"
                            value="'.Security::remove_XSS($validityDate).'"
                        >
                    </div>
                    ' : '').'
                    <button class="inline-flex items-center gap-2 rounded-xl bg-primary px-4 py-2 text-sm font-semibold text-white hover:opacity-90" type="submit">
                        <span class="mdi mdi-upload"></span>
                        <span>'.$plugin->get_lang('UploadJustification').'</span>
                    </button>
                </form>
            </div>
        </div>';
    }
    $content .= '</div>';
}

$content .= '</section>';

$tpl = new Template($tool);
$actionLinks = '';

if (api_is_platform_admin() || ($plugin->canSessionAdminsManageUsers() && api_is_session_admin())) {
    $actionLinks .= Display::toolbarButton(
        $plugin->get_lang('AdminList'),
        api_get_path(WEB_PLUGIN_PATH).'Justification/list.php',
        'arrow-left',
        'primary'
    );
}

$tpl->assign(
    'actions',
    Display::toolbarAction('toolbar', [$actionLinks])
);

$tpl->assign('content', $content);
$tpl->display_one_col_template();
