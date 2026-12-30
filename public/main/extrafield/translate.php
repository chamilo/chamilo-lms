<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Framework\Container;
use Gedmo\Translatable\Entity\Translation;

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

api_protect_admin_script();

$em = Database::getManager();
$request = Container::getRequest();
$extraFieldRepo = Container::getExtraFieldRepository();
$languageRepo = Container::getLanguageRepository();

$fieldId = $request->query->getInt('extra_field');

/** @var ExtraField|null $extraField */
$extraField = $extraFieldRepo->find($fieldId);

if (null === $extraField) {
    api_not_allowed(true);

    exit;
}

// User, course and session labels are managed in the Vue administration form.
$handler = match ($extraField->getItemType()) {
    ExtraField::USER_FIELD_TYPE => 'user',
    ExtraField::COURSE_FIELD_TYPE => 'course',
    ExtraField::SESSION_FIELD_TYPE => 'session',
    default => null,
};
if (null !== $handler) {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);

        exit;
    }
    header('Location: /admin/'.$handler.'-extra-field-edit/'.(int) $extraField->getId().'?translate=1');

    exit;
}

$currentUrl = api_get_self().'?extra_field='.$fieldId;
$languages = $languageRepo->getAllAvailable(true)->getQuery()->getResult();

$form = new FormValidator('translate', 'POST', $currentUrl);
$form->addHidden('id', $fieldId);

$extraField->setTranslatableLocale(Container::getParameter('locale'));
$em->refresh($extraField);

$form->addHeader($extraField->getDisplayText());

$translationsRepo = $em->getRepository(Translation::class);
$translations = $translationsRepo->findTranslations($extraField);

$defaults = [];

/** @var Language $language */
foreach ($languages as $language) {
    $iso = $language->getIsocode();
    $form->addText(
        'language['.$language->getId().']',
        $language->getOriginalName(),
        false
    );
    if (!empty($translations[$iso]['displayText'])) {
        $defaults['language['.$language->getId().']'] = $translations[$iso]['displayText'];
    }
}

$form->setDefaults($defaults);
$form->addButtonSave(get_lang('Save'));

$interbreadcrumb[] = ['url' => api_get_path(WEB_CODE_PATH).'admin', 'name' => get_lang('Administration')];

$type = \ExtraField::getExtraFieldTypeFromInt($extraField->getItemType());

$interbreadcrumb[] = [
    'url' => api_get_path(WEB_CODE_PATH).'admin/extra_fields.php?type='.$type,
    'name' => get_lang('Extra fields'),
];

$interbreadcrumb[] = [
    'url' => api_get_path(WEB_CODE_PATH).'admin/extra_fields.php?action=edit&type='.$type.'&id='.$fieldId,
    'name' => $extraField->getDisplayText(),
];

if ($form->validate()) {
    $values = $form->getSubmitValues();
    foreach ($languages as $language) {
        if (empty($values['language'][$language->getId()])) {
            continue;
        }

        $translationsRepo->translate(
            $extraField,
            'displayText',
            $language->getIsocode(),
            $values['language'][$language->getId()]
        );
    }

    $em->flush();

    Display::addFlash(Display::return_message(get_lang('Updated')));
    api_location($currentUrl);
}

$tpl = new Template(get_lang('Translation'));
$tpl->assign('form', $form->returnForm());
$template = $tpl->get_template('extrafield/translate.html.twig');
$content = $tpl->fetch($template);
$tpl->assign('content', $content);
$tpl->display_one_col_template();
