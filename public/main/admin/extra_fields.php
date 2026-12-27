<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';

$extraFieldType = isset($_REQUEST['type']) ? $_REQUEST['type'] : null;

$this_section = SECTION_PLATFORM_ADMIN;

api_protect_admin_script();

if (in_array($extraFieldType, ['session', 'user', 'course'], true)) {
    $request = Container::getRequest();
    $action = $request->query->getString('action');
    if (!in_array($request->getMethod(), ['GET', 'HEAD'], true) || !in_array($action, ['', 'add', 'edit'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        exit;
    }
    $destination = match ($action) {
        'add' => '/admin/'.$extraFieldType.'-extra-field-add',
        'edit' => '/admin/'.$extraFieldType.'-extra-field-edit/'.$request->query->getInt('id'),
        default => '/admin/'.$extraFieldType.'-extra-fields',
    };
    header('Location: '.$destination);
    exit;
}

// setting breadcrumbs
$interbreadcrumb[] = ['url' => 'index.php', 'name' => get_lang('Administration')];

$tool_name = null;

$action = $_GET['action'] ?? null;
if (!in_array($extraFieldType, ExtraField::getValidExtraFieldTypes(), true)) {
    api_not_allowed(true);
}
if (in_array($action, ['edit', 'delete'], true)) {
    $fieldId = (int) ($_GET['id'] ?? 0);
    $field = Container::getExtraFieldRepository()->find($fieldId);
    if (!$field || $field->getItemType() !== (int) ExtraField::getExtraFieldTypeFromString($extraFieldType)
        || (isset($_POST['id']) && (int) $_POST['id'] !== $fieldId)
        || (isset($_POST['type']) && $_POST['type'] !== $extraFieldType)
    ) {
        api_not_allowed(true);
    }
}

// Preserve the section that owns this extra-field type.
$extraFieldSection = match ($extraFieldType) {
    'user' => ['users', 'User management'],
    'course' => ['courses', 'Course management'],
    'session' => ['sessions', 'Sessions management'],
    default => null,
};
if (null !== $extraFieldSection) {
    $interbreadcrumb[] = [
        'url' => '/admin/'.$extraFieldSection[0],
        'name' => get_lang($extraFieldSection[1]),
    ];
}

$check = Security::check_token('request');
$token = Security::get_token();

$obj = new ExtraField($extraFieldType);

$obj->setupBreadcrumb($interbreadcrumb, $action);

//jqgrid will use this URL to do the selects
$url = api_get_path(WEB_AJAX_PATH).'model.ajax.php?a=get_extra_fields&type='.$extraFieldType;

//The order is important you need to check the $column variable in the model.ajax.php file
$columns = $obj->getJqgridColumnNames();

//Column config
$column_model = $obj->getJqgridColumnModel();
$extra_params['autowidth'] = 'true';
$extra_params['height'] = 'auto';
$extra_params['sortname'] = 'field_order';

$action_links = $obj->getJqgridActionLinks($token);

$htmlHeadXtra[] = '<script>
$(function() {
    // grid definition see the $obj->display() function
    '.Display::grid_js(
        $obj->type.'_fields',
        $url,
        $columns,
        $column_model,
        $extra_params,
        [],
        $action_links,
        true
    ).'

    $("#field_type").on("change", function() {
        id = $(this).val();
        switch(id) {
            case "1":
                $("#example").html("'.addslashes(Display::return_icon('userfield_text.png')).'");
                break;
            case "2":
                $("#example").html("'.addslashes(Display::return_icon('userfield_text_area.png')).'");
                break;
            case "3":
                $("#example").html("'.addslashes(Display::return_icon('add_user_field_howto.png')).'");
                break;
            case "4":
                $("#example").html("'.addslashes(Display::return_icon('userfield_drop_down.png')).'");
                break;
            case "5":
                $("#example").html("'.addslashes(Display::return_icon('userfield_multidropdown.png')).'");
                break;
            case "6":
                $("#example").html("'.addslashes(Display::return_icon('userfield_data.png')).'");
                break;
            case "7":
                $("#example").html("'.addslashes(Display::return_icon('userfield_date_time.png')).'");
                break;
            case "8":
                $("#example").html("'.addslashes(Display::return_icon('userfield_doubleselect.png')).'");
                break;
            case "9":
                $("#example").html("'.addslashes(Display::return_icon('userfield_divider.png')).'");
                break;
            case "10":
                $("#example").html("'.addslashes(Display::return_icon('userfield_user_tag.png')).'");
                break;
            case "11":
                $("#example").html("'.addslashes(Display::return_icon('userfield_data.png')).'");
                break;
        }
    });

    function adjustGridWidth() {
        var gridParentWidth = $("#gbox_' . $obj->type . '_fields").parent().width();
        $("#' . $obj->type . '_fields").jqGrid("setGridWidth", gridParentWidth, true);
    }
    $(window).resize(adjustGridWidth);
    setTimeout(adjustGridWidth, 500);
});
</script>';

Display::display_header($tool_name);

switch ($action) {
    case 'add':
        if (0 != api_get_session_id() &&
            !api_is_allowed_to_session_edit(false, true)
        ) {
            api_not_allowed();
        }
        $url = api_get_self().'?type='.$obj->type.'&action='.Security::remove_XSS($_GET['action']);
        $form = $obj->return_form($url, 'add');

        // The validation or display
        if ($form->validate()) {
            $values = $form->exportValues();
            unset($values['id']);
            $values['auto_remove'] = isset($_POST['auto_remove']) ? 1 : 0;
            $res = $obj->save($values);
            if ($res) {
                // Container::addFlash writes straight to the Symfony flash bag
                // (Display::addFlash parses HTML alert markup instead). Must
                // session->save() before header+exit: legacy scripts leave the
                // kernel without a Response event, so the flash would otherwise
                // never reach the next request's data-flashes / toast.
                Container::addFlash(get_lang('Item added'), 'success');
                $session = Container::getSession();
                if ($session && method_exists($session, 'save')) {
                    $session->save();
                }
                header('Location: '.api_get_self().'?type='.$obj->type);
                exit;
            }
            $obj->display();
        } else {
            $actions = '<a href="'.api_get_self().'?type='.$obj->type.'">'.
            Display::getMdiIcon(ActionIcon::BACK, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Back')).'</a>';
            echo Display::toolbarAction('toolbar', [$actions]);
            $form->addElement('hidden', 'sec_token');
            $form->setConstants(['sec_token' => $token]);
            $form->display();
        }
        break;
    case 'edit':
        // Action handling: Editing
        $url = api_get_self().'?type='.$obj->type.'&action='.Security::remove_XSS($_GET['action']).'&id='.intval($_GET['id']);
        $form = $obj->return_form($url, 'edit');

        // The validation or display
        if ($form->validate()) {
            $values = $form->exportValues();
            $values['auto_remove'] = isset($_POST['auto_remove']) ? 1 : 0;
            $res = $obj->update($values);
            if ($res) {
                Container::addFlash(
                    sprintf(get_lang('Item updated'), $values['variable']),
                    'success'
                );
                $session = Container::getSession();
                if ($session && method_exists($session, 'save')) {
                    $session->save();
                }
                header('Location: '.api_get_self().'?type='.$obj->type);
                exit;
            }
            $obj->display();
        } else {
            $actions = '<a href="'.api_get_self().'?type='.$obj->type.'">'.
            Display::getMdiIcon(ActionIcon::BACK, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Back')).'</a>';
            echo Display::toolbarAction('toolbar', [$actions]);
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
