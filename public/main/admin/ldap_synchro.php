<?php
/* For licensing terms, see /license.txt */
/**
*	@package chamilo.admin
*/
/**
 * Code
 */

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;

exit(); //not yet functional, needs to be revised

$cidReset = true;

require_once __DIR__.'/../inc/global.inc.php';
$libpath = api_get_path(LIBRARY_PATH);
require_once('../auth/ldap/authldap.php');
$annee_base = date('Y');
// setting the section (for the tabs)
$this_section = SECTION_PLATFORM_ADMIN;
api_protect_admin_script(); // make sure you don't need to protect this script against external access before removing

// setting breadcrumbs
$interbreadcrumb[] = array('url' => 'index.php', "name" => get_lang('Administration'));
$interbreadcrumb[] = array('url' => api_get_self(), "name" => "Liste des sessions");

$message = "";

$Sessions = Database::getManager()->getRepository(Session::class)->findAll();

foreach ($Sessions as $sessionEntity) {
	$id_session = (int) $sessionEntity->getId();
	$name_session = $sessionEntity->getTitle();
	$UserList = array();
	$UserUpdate = array();
	$UserAdd = array();

	// Parsing of code_etape in sessions
	/*
	$sql = "SELECT  id_session, code_etape, etape_description, code_ufr, annee
		FROM session_rel_etape
		WHERE id_session='$id_session'
		ORDER BY code_ufr, code_etape";
	*/
	$ds = ldap_connect($ldap_host, $ldap_port) or die(get_lang('LDAP Connection Error'));
	ldap_set_version($ds);
	// Import of users of "etape" in the session
	if ($ds)
	{
		$r = false;
		$res = ldap_handle_bind($ds, $r);
		$UserList = array();
		{
			//while($row = Database::fetch_array($result))
			//{
				/*
				$annee = $row['annee'];
				$code_ufr = $row['code_ufr'];
				$etape = $row['code_etape'];
				*/
				// LDAP Query
				// edupersonorgunitdn=ou=12CI1,ou=2006,ou=diploma,o=Paris1,dc=univ-paris1,dc=fr
				//etapescommented
				//$sr = @ ldap_search($ds, "ou=people,$LDAPbasedn", "edupersonorgunitdn=ou=$etape,ou=$annee,ou=diploma,$LDAPbasedn");
				$sr = @ ldap_search($ds, $ldap_basedn, '(uid=*)');
				$info = ldap_get_entries($ds, $sr);
				for ($key = 0; $key < $info["count"]; $key++)
				{
					echo "<pre>";
					print_r($info[$key]);
					echo "</pre>";
					$lastname = api_utf8_decode($info[$key]["sn"][0]);
					$firstname = api_utf8_decode($info[$key]["givenname"][0]);
					$email = $info[$key]["mail"][0];
					// Get uid from dn
					$dn_array = ldap_explode_dn($info[$key]["dn"], 1);
					$username = $dn_array[0]; // uid is first key
					$outab[] = $info[$key]["edupersonprimaryaffiliation"][0]; // Ici "student"
					$val = ldap_get_values_len($ds, $sr, "userPassword");
					$password = $val[0];
					// Pour faciliter la gestion on ajoute le code "etape-annee"
					$official_code = $etape."-".$annee;
					$auth_source = ["ldap"];
					// Pas de date d'expiration d'etudiant (a recuperer par rapport au shadow expire LDAP)
					$expiration_date = '';
					$active = 1;
					// Ajout de l'utilisateur
					if (Container::getUserRepository()->isUsernameAvailable($username)) {
                        $user_id = UserManager::create_user(
                            $firstname,
                            $lastname,
                            $status,
                            $email,
                            $username,
                            $password,
                            $official_code,
                            api_get_setting('platformLanguage'),
                            $phone,
                            $picture_uri,
                            $auth_source,
                            $expiration_date,
                            $active
                        );
						$UserAdd[] = $user_id;
					} else {
						$user = api_get_user_info_from_username($username);
						$user_id = $user['user_id'];
                        UserManager::update_user(
                            $user_id,
                            $firstname,
                            $lastname,
                            $username,
                            null,
                            [],
                            $email,
                            $status,
                            $official_code,
                            $phone,
                            $picture_uri,
                            $expiration_date,
                            $active
                        );
						$UserUpdate[] = $user_id;
					}
					$UserList[] = $user_id;
				}
			//}
		}
		if (isset($included) && ($included))
		{
			$message .= "> $name_session: ".count($UserAdd)." ".get_lang('Added').' '.get_lang('and').' '.count($UserUpdate).' '.get_lang('Modified').'<br/>';
		}
		else
		{
			print "> $name_session: ".count($UserAdd).get_lang('Added').' '.get_lang('and').' '.count($UserUpdate).' '.get_lang('Modified')."\n";
		}

		// Once users have been imported, they can be added to the session
	$CourseList = array();
	foreach ($sessionEntity->getCourses() as $sessionRelCourse) {
		$CourseList[] = (int) $sessionRelCourse->getCourse()->getId();
	}

		SessionManager::insertUsersInCourses($UserList, $CourseList, $id_session);
	}
}
