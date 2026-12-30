<?php
/* For license terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;

require_once __DIR__.'/../inc/global.inc.php';

// Build the form
$form = new FormValidator('resend');
$form->addHeader(get_lang('Send confirmation mail again'));
$form->addText('user', get_lang('Username'), true);
$form->addButtonSend(get_lang('Send message'));

if ($form->validate()) {
    $values = $form->exportValues();
    $user = Container::getUserRepository()->findByUsername($values['user']);
    if ($user && $user->isEmailConfirmationPending()) {
        UserManager::sendUserConfirmationMail($user);
    } elseif ($user) {
        Display::addFlash(Display::return_message(get_lang('Check your e-mail and follow the instructions.')));
    } else {
        Display::addFlash(Display::return_message(get_lang('This user doesn\'t exist')));
    }

    header('Location: '.api_get_path(WEB_PATH));
    exit;
}

$tpl = new Template(null);
$tpl->assign('content', $form->toHtml());
$tpl->display_one_col_template();
