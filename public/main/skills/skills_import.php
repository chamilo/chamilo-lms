<?php

/* For licensing terms, see /license.txt */

/**
 * This tool allows platform admins to add skills by uploading a CSV or XML file.
 *
 * @documentation Some interesting basic skills can be found in the "Skills"
 * section here: http://en.wikipedia.org/wiki/Personal_knowledge_management
 */
$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

/**
 * Validate the imported data.
 *
 * @param $skills
 *
 * @return array
 */
function validate_data($skills)
{
    $errors = [];
    // 1. Check if mandatory fields are set.
    $mandatory_fields = ['id', 'parent_id', 'title'];
    foreach ($skills as $index => $skill) {
        foreach ($mandatory_fields as $field) {
            if (empty($skill[$field])) {
                $skill['error'] = get_lang(ucfirst($field).' mandatory');
                $errors[] = $skill;
            }
        }
        // 2. Check skill ID is not empty
        if (!isset($skill['id']) || empty($skill['id'])) {
            $skill['error'] = get_lang('The skill ID was not set');
            $errors[] = $skill;
        }
        // 3. Check skill Parent
        if (!isset($skill['parent_id'])) {
            $skill['error'] = get_lang('The parent skill was not set');
            $errors[] = $skill;
        }
        // 4. Check skill Name
        if (!isset($skill['title'])) {
            $skill['error'] = get_lang('The skill had no title set');
            $errors[] = $skill;
        }
    }

    return $errors;
}

/**
 * Save the imported data.
 *
 * @param   array   List of users
 *
 * @uses \global variable $inserted_in_course,
 * which returns the list of courses the user was inserted in
 */
function save_data($skills)
{
    if (is_array($skills)) {
        $parents = [];
        $urlId = api_get_current_access_url_id();
        foreach ($skills as $index => $skill) {
            if (isset($parents[$skill['parent_id']])) {
                $skill['parent_id'] = $parents[$skill['parent_id']];
            } else {
                $skill['parent_id'] = 1;
            }
            if (empty($skill['access_url_id'])) {
                $skill['access_url_id'] = $urlId;
            }
            $skill['a'] = 'add';
            $saved_id = $skill['id'];
            // No id at all: the database generates it. An explicit NULL only works on MySQL/MariaDB.
            unset($skill['id']);
            $skill['short_code'] = '';
            $skill['icon'] = '';
            $skill['updated_at'] = api_get_utc_datetime();
            $oskill = new SkillModel();
            $skill_id = $oskill->add($skill);
            $parents[$saved_id] = $skill_id;
        }
    }
}

/**
 * Read the CSV-file.
 *
 * @param string $file Path to the CSV-file
 *
 * @return array All userinformation read from the file
 */
function parse_csv_data($file)
{
    $skills = Import::csvToArray($file);
    foreach ($skills as $index => $skill) {
        if (isset($skill['name'])) {
            $skill['title'] = $skill['name'];
        }

        $skills[$index] = $skill;
    }

    return $skills;
}

/**
 * The upload form. It carries the session token: the import is a state-changing POST, so a request that does not
 * come from this form is refused before anything is read from the file.
 */
function skills_import_form(string $toolName): FormValidator
{
    $form = new FormValidator('user_import', 'post', 'skills_import.php');
    $form->protect();
    $form->addElement('header', '', $toolName);
    $form->addElement('hidden', 'formSent');
    $form->addElement('file', 'import_file', get_lang('CSV import'));
    $group = [];
    $group[] = $form->createElement(
        'radio',
        'file_type',
        '',
        'CSV (<a href="skill_example.csv" target="_blank" download>'.get_lang('Example CSV file').'</a>)',
        'csv'
    );
    $form->addGroup($group, null, get_lang('File type'));
    $form->addButtonImport(get_lang('Import'));
    $defaults['formSent'] = 1;
    $defaults['sendMail'] = 0;
    $defaults['file_type'] = 'csv';
    $form->setDefaults($defaults);

    return $form;
}

$this_section = SECTION_PLATFORM_ADMIN;
api_protect_admin_script(true, 'true' === api_get_setting('allow_hr_skills_management'));

$tool_name = get_lang('Import skills from a CSV file');
$interbreadcrumb[] = ["url" => api_get_path(WEB_CODE_PATH).'admin/index.php', "name" => get_lang('Administration')];
if (api_is_platform_admin()) {
    $interbreadcrumb[] = ['url' => '/admin/skills', 'name' => get_lang('Skills')];
}

set_time_limit(0);
$extra_fields = UserManager::get_extra_fields();
$user_id_error = [];
$error_message = '';
$csvCustomError = '';
$topStaticErrorHtml = '';
$delimiterError = false;
$errors = [];

$form = skills_import_form($tool_name);
$importSent = !empty($_POST['formSent']) && $form->isSubmitted();
// The token of the session is checked, not consumed: the form is displayed again after the import with the same
// token, so a second file can be imported right away. A request without it imports nothing.
if ($importSent && !Security::check_token('form', $form)) {
    $error_message = get_lang('Not validated');
    $importSent = false;
}

if ($importSent && 0 !== $_FILES['import_file']['size']) {
    $file_type = $_POST['file_type'];
    $allowed_file_mimetype = ['csv'];
    $error_kind_file = false;
    $error_message = '';

    $ext_import_file = substr($_FILES['import_file']['name'], (strrpos($_FILES['import_file']['name'], '.') + 1));

    if (in_array($ext_import_file, $allowed_file_mimetype)) {
        if (0 === strcmp($file_type, 'csv') && $ext_import_file == $allowed_file_mimetype[0]) {
            $check = Import::assertCommaSeparated($_FILES['import_file']['tmp_name'], true);
            if (true !== $check) {
                $csvCustomError = $check;
                $topStaticErrorHtml = Display::return_message($csvCustomError, 'error', false);
                $delimiterError = true;
                $error_kind_file = true;
                $skills = [];
                $errors = [];
                $error_message = '';
            } else {
                $skills = parse_csv_data($_FILES['import_file']['tmp_name']);
                $errors = validate_data($skills);
                $error_kind_file = false;
            }
        } else {
            $error_kind_file = true;
        }
    } else {
        $error_kind_file = true;
    }

    if (!$delimiterError) {
        // List skill id with error.
        $skills_to_insert = $skill_id_error = [];
        if (is_array($errors)) {
            foreach ($errors as $my_errors) {
                $skill_id_error[] = $my_errors['SkillName'];
            }
        }
        if (is_array($skills)) {
            foreach ($skills as $my_skill) {
                if (isset($my_skill['title']) && !in_array($my_skill['title'], $skill_id_error)) {
                    $skills_to_insert[] = $my_skill;
                }
            }
        }

        if (0 === strcmp($file_type, 'csv') && !$error_kind_file) {
            save_data($skills_to_insert);
        } elseif (!$error_kind_file) {
            $error_message = get_lang('You must import a file corresponding to the selected format');
        }

        if (count($errors) > 0) {
            $see_message_import = get_lang('Only skills that were not registered were imported');
        } else {
            $see_message_import = get_lang('File imported');
        }

        if (0 != count($errors)) {
            $warning_message = '<ul>';
            foreach ($errors as $index => $error_skill) {
                $warning_message .= '<li><b>'.$error_skill['error'].'</b>: ';
                $warning_message .= '<strong>'.$error_skill['SkillName'].'</strong>&nbsp;('.$error_skill['SkillName'].')</li>';
            }
            $warning_message .= '</ul>';
        }

        if ($error_kind_file) {
            $error_message = get_lang('You must import a file corresponding to the selected format');
        }
    } else {
        $see_message_import = '';
    }
}

$interbreadcrumb[] = ["url" => 'skill_list.php', "name" => get_lang('Manage skills')];

Display :: display_header($tool_name);
if (!empty($topStaticErrorHtml)) {
    echo $topStaticErrorHtml;
} else {
    if (!empty($error_message)) {
        echo Display::return_message($error_message, 'error');
    }
    if (!empty($see_message_import)) {
        echo Display::return_message($see_message_import);
    }
}

$objSkill = new SkillModel();
echo $objSkill->getToolBar();

$form->display();

$contents = '
<p>'.get_lang('The CSV file must look like this').' ('.get_lang('Fields in <strong>bold</strong> are mandatory.').') :</p>
<pre>
<b>id</b>,<b>parent_id</b>,<b>title</b>,<b>description</b>
<b>2</b>,<b>1</b>,<b>Chamilo Expert</b>,Chamilo is an open source LMS
</pre>
';
echo Display::prose($contents);

Display::display_footer();
