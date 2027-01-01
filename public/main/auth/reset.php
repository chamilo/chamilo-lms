<?php
/* For license terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;

require_once __DIR__.'/../inc/global.inc.php';

$token = $_GET['token'] ?? '';

// Tokens are hexadecimal strings: anything else (arrays, empty values, symbols) is discarded.
if (!is_string($token) || !ctype_alnum($token)) {
    $token = '';
}

// Build the form
$form = new FormValidator('reset', 'POST', api_get_self().'?token='.$token);
$form->addElement('header', get_lang('Reset password'));
$form->addHidden('token', $token);
$form->addElement(
    'password',
    'pass1',
    get_lang('Password'),
    [
        'show_hide' => true,
    ]
);
$form->addElement(
    'password',
    'pass2',
    get_lang('Confirm password'),
    ['id' => 'pass2', 'size' => 20, 'autocomplete' => 'off']
);
$form->addRule('pass1', get_lang('Required field'), 'required');
$form->addRule('pass2', get_lang('Required field'), 'required');
$form->addRule(['pass1', 'pass2'], get_lang('You have typed two different passwords'), 'compare');
$form->addPasswordRule('pass1');
$form->addButtonSave(get_lang('Update'));

$ttl = api_get_setting('user_reset_password_token_limit');
if (empty($ttl)) {
    $ttl = 3600;
}

if ($form->validate()) {
    $values = $form->exportValues();
    $password = $values['pass1'];
    $token = $values['token'] ?? '';
    if (!is_string($token) || !ctype_alnum($token)) {
        // Never look up an empty or malformed token: it could match users without a pending request.
        api_not_allowed(true);
    }

    /** @var \Chamilo\CoreBundle\Entity\User $user */
    $user = Container::getUserRepository()->findOneBy(['confirmationToken' => $token]);
    if ($user) {
        if (!$user->isPasswordRequestNonExpired($ttl)) {
            Display::addFlash(Display::return_message(get_lang('Link expired, please try again.')), 'warning');
            header('Location: '.api_get_path(WEB_CODE_PATH).'auth/lostPassword.php');
            exit;
        }

        if ($user->mustChangePassword() && UserManager::isPasswordValid($user, $password)) {
            Display::addFlash(Display::return_message(get_lang('Choose a password different from your temporary password.'), 'warning'));
            header('Location: '.api_get_self().'?token='.urlencode($token));
            exit;
        }

        $user->setPlainPassword($password);
        $user->setPasswordUpdatedAt(new DateTime());
        $user->clearTemporaryPassword();
        Container::getUserRepository()->updateUser($user, true);

        $user->setConfirmationToken(null);
        $user->setPasswordRequestedAt(null);

        Database::getManager()->persist($user);
        Database::getManager()->flush();

        $extraFieldValue = new ExtraFieldValue('user');
        $value = $extraFieldValue->get_values_by_handler_and_field_variable($user->getId(), 'ask_new_password');
        if (!empty($value) && isset($value['value']) && 1 === (int) $value['value']) {
            $extraFieldValue->delete($value['id']);
        }

        Display::addFlash(Display::return_message(get_lang('Update successful')));
        header('Location: '.api_get_path(WEB_PATH));
        exit;
    } else {
        Display::addFlash(
            Display::return_message(get_lang('Link expired, please try again.'))
        );
    }
}

$tpl = new Template(null);
$tpl->assign('content', $form->toHtml());
$tpl->display_one_col_template();
