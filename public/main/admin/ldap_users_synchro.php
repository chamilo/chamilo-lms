<?php
/* For licensing terms, see /license.txt */

/**
 * Code.
 */
exit(); //not yet functional, needs to be revised

$cidReset = true;

require '../inc/global.inc.php';
$libpath = api_get_path(LIBRARY_PATH);
require "../auth/ldap/authldap.php";
$annee_base = date('Y');
// setting the section (for the tabs)
$this_section = SECTION_PLATFORM_ADMIN;
api_protect_admin_script();

// setting breadcrumbs
$interbreadcrumb[] = ['url' => 'index.php', "name" => get_lang('Administration')];
$interbreadcrumb[] = ['url' => api_get_self(), "name" => get_lang('Sessions list')];

$formSent = 0;
$errorMsg = $firstLetterUser = $firstLetterSession = '';
$UserList = $SessionList = [];
$users = $sessions = [];
$action = $_POST['action'] ?? null;

$tool_name = get_lang('LDAP synchronization: Import learners/steps into course sessions');
Display::display_header($tool_name);
//Display::page_subheader2($tool_name);

?>
		<form method="post" action="<?php echo api_get_self(); ?>" onsubmit="javascript:if(!confirm('<?php echo get_lang('Please confirm your choice'); ?>')) return false;">
			<input type="hidden" name="sec_token" value="<?php echo Security::get_token(); ?>">
			<select name="action">
			<option value="synchro"><?php echo get_lang('LDAP synchronization: Import learners/steps in all sessions'); ?></option>
			</select>
			<input type="submit" value="<?php echo get_lang('Validate'); ?>">
		</form>

<?php
if ("synchro" === $action) {
    // Importing and updating users changes data: POST only, with the token (legacy pages are not covered by
    // CsrfProtectionListener).
    if (!Security::check_token('post')) {
        api_not_allowed(true);
    }
    $included = true;
    require 'ldap_synchro.php';
    echo Display::return_message($message, 'normal', false);
}
Display::display_footer();
?>
