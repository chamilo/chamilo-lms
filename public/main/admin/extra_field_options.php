<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

$this_section = SECTION_PLATFORM_ADMIN;
$type = isset($_REQUEST['type']) ? $_REQUEST['type'] : null;

api_protect_admin_script();

if (in_array($type, ['session', 'user', 'course'], true)) {
    $request = Container::getRequest();
    $action = $request->query->getString('action');
    if (!in_array($request->getMethod(), ['GET', 'HEAD'], true) || !in_array($action, ['', 'add', 'edit'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        exit;
    }
    $fieldId = $request->query->getInt('field_id');
    $destination = '/admin/'.$type.'-extra-field-options/'.$fieldId;
    if ('add' === $action) {
        $destination .= '?add=1';
    } elseif ('edit' === $action) {
        $destination .= '?option_id='.$request->query->getInt('id');
    }
    header('Location: '.$destination);
    exit;
}

// setting breadcrumbs
$interbreadcrumb[] = ['url' => 'index.php', 'name' => get_lang('Administration')];

$tool_name = null;

$action = isset($_GET['action']) ? $_GET['action'] : null;
$field_id = isset($_GET['field_id']) ? $_GET['field_id'] : null;

if (empty($field_id)) {
    api_not_allowed();
}
if (!in_array($type, ExtraField::getValidExtraFieldTypes(), true)) {
    api_not_allowed();
}
$field = Container::getExtraFieldRepository()->find((int) $field_id);
if (!$field || $field->getItemType() !== (int) ExtraField::getExtraFieldTypeFromString($type)
    || (isset($_POST['field_id']) && (int) $_POST['field_id'] !== (int) $field_id)
    || (isset($_POST['type']) && $_POST['type'] !== $type)
) {
    api_not_allowed(true);
}
if (in_array($action, ['edit', 'delete'], true)) {
    $optionId = (int) ($_GET['id'] ?? 0);
    $option = Container::getExtraFieldOptionsRepository()->find($optionId);
    if (!$option || $option->getField()->getId() !== $field->getId()
        || (isset($_POST['id']) && (int) $_POST['id'] !== $optionId)
    ) {
        api_not_allowed(true);
    }
}

$extra_field = new ExtraField($type);
$extra_field_info = $extra_field->get($field_id);

$check = Security::check_token('request');
$token = Security::get_token();

if ('add' === $action) {
    $interbreadcrumb[] = ['url' => 'extra_fields.php?type='.$extra_field->type, 'name' => $extra_field->pageName];
    $interbreadcrumb[] = [
        'url' => 'extra_fields.php?type='.$extra_field->type.'&action=edit&id='.$extra_field_info['id'],
        'name' => $extra_field_info['display_text'],
    ];
    $interbreadcrumb[] = [
        'url' => 'extra_field_options.php?type='.$extra_field->type.'&field_id='.$extra_field_info['id'],
        'name' => get_lang('Edit extra field options'),
    ];
    $interbreadcrumb[] = ['url' => '#', 'name' => get_lang('Add')];
} elseif ('edit' === $action) {
    $interbreadcrumb[] = ['url' => 'extra_fields.php?type='.$extra_field->type, 'name' => $extra_field->pageName];
    $interbreadcrumb[] = [
        'url' => 'extra_fields.php?type='.$extra_field->type.'&action=edit&id='.$extra_field_info['id'],
        'name' => $extra_field_info['display_text'],
    ];
    $interbreadcrumb[] = [
        'url' => 'extra_field_options.php?type='.$extra_field->type.'&field_id='.$extra_field_info['id'],
        'name' => get_lang('Edit extra field options'),
    ];
    $interbreadcrumb[] = ['url' => '#', 'name' => get_lang('Edit')];
} else {
    $interbreadcrumb[] = ['url' => 'extra_fields.php?type='.$extra_field->type, 'name' => $extra_field->pageName];
    $interbreadcrumb[] = [
        'url' => 'extra_fields.php?type='.$extra_field->type.'&action=edit&id='.$extra_field_info['id'],
        'name' => $extra_field_info['display_text'],
    ];
    $interbreadcrumb[] = ['url' => '#', 'name' => get_lang('Edit extra field options')];
}

//jqgrid will use this URL to do the selects
$params = 'field_id='.$field_id.'&type='.$extra_field->type;
$url = api_get_path(WEB_AJAX_PATH).'model.ajax.php?a=get_extra_field_options&'.$params;

//The order is important you need to check the the $column variable in the model.ajax.php file
$columns = [
    get_lang('Name'),
    get_lang('Value'),
    get_lang('Order'),
    get_lang('Detail'),
];

//Column config
$column_model = [
    [
        'name' => 'display_text',
        'index' => 'display_text',
        'width' => '180',
        'align' => 'left',
    ],
    [
        'name' => 'option_value',
        'index' => 'option_value',
        'width' => '',
        'align' => 'left',
        'sortable' => 'false',
    ],
    [
        'name' => 'option_order',
        'index' => 'option_order',
        'width' => '',
        'align' => 'left',
        'sortable' => 'false',
    ],
    [
        'name' => 'actions',
        'index' => 'actions',
        'width' => '100',
        'align' => 'left',
        'formatter' => 'action_formatter',
        'sortable' => 'false',
    ],
];

//Autowidth
$extra_params['autowidth'] = 'true';
//height auto
$extra_params['height'] = 'auto';

//With this function we can add actions to the jgrid (edit, delete, etc)
$action_links = 'function action_formatter(cellvalue, options, rowObject) {
    return \'<a href="?action=edit&'.$params.'&id=\'+options.rowId+\'">'.Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Edit')).'</a>'.
    '&nbsp;<a onclick="javascript:if(!confirm('."\'".addslashes(get_lang("Please confirm your choice"))."\'".')) return false;"  href="?sec_token='.$token.'&action=delete&'.$params.'&id=\'+options.rowId+\'">'.Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Delete')).'</a>'.
    '\';
 }';

$htmlHeadXtra[] = '<script>
$(function() {
    // grid definition see the $obj->display() function
    '.Display::grid_js(
        'extra_field_options',
        $url,
        $columns,
        $column_model,
        $extra_params,
        [],
        $action_links,
        true
    ).'
});
</script>';

Display::display_header($tool_name);
echo Display::page_header($extra_field_info['display_text'], $extra_field_info['variable'], 'h1');

$obj = new ExtraFieldOption($extra_field->type);
$obj->fieldId = $field_id;

// Action handling: Add
switch ($action) {
    case 'add':
        if (0 != api_get_session_id() && !api_is_allowed_to_session_edit(false, true)) {
            api_not_allowed();
        }
        $url = api_get_self().'?action='.Security::remove_XSS($_GET['action']).'&'.$params;
        $form = $obj->return_form($url, 'add');

        // The validation or display
        if ($form->validate()) {
            if ($check) {
                $values = $form->exportValues();
                $res = $obj->save_one_item($values);
                if ($res) {
                    echo Display::return_message(get_lang('Item added'), 'confirmation');
                }
            }
            $obj->display();
        } else {
            $form->addElement('hidden', 'sec_token');
            $form->setConstants(['sec_token' => $token]);
            $form->display();
        }
        break;
    case 'edit':
        // Action handling: Editing
        $url = api_get_self().'?action='.Security::remove_XSS($_GET['action']).'&id='.intval($_GET['id']).'&'.$params;
        $form = $obj->return_form($url, 'edit');

        // The validation or display
        if ($form->validate()) {
            if ($check) {
                $values = $form->exportValues();
                $res = $obj->update($values);
                echo Display::return_message(
                    sprintf(get_lang('Item updated'), $values['display_text']),
                    'confirmation',
                    false
                );
            }
            $obj->display();
        } else {
            $form->addElement('hidden', 'sec_token');
            $form->setConstants(['sec_token' => $token]);
            $form->display();
        }
        break;
    case 'delete':
        // Action handling: delete
        if ($check) {
            $res = $obj->delete($_GET['id']);
            if ($res) {
                echo Display::return_message(get_lang('Item deleted'), 'confirmation');
            }
        }
        $obj->display();
        break;
    default:
        $obj->display();
        break;
}
Display::display_footer();
