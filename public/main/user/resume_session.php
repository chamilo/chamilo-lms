<?php

/* For licensing terms, see /license.txt */

/**
 *	@author Bart Mollet, Julio Montoya lot of fixes
 */

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

// setting the section (for the tabs)
$this_section = SECTION_PLATFORM_ADMIN;
$id_session = (int) $_GET['id_session'];
SessionManager::protect_teacher_session_edit($id_session);
$url = null;
$tool_name = get_lang('Session overview');

$allowTutors = api_get_setting('allow_tutors_to_assign_students_to_session');
if ('true' === $allowTutors) {
    $nameConvention = Container::$container->get(NameConventionHelper::class);

    $session = api_get_session_entity($id_session);

    $action = $_POST['action'] ?? null;

    $url_id = api_get_current_access_url_id();

    // Every action changes data: it is a POST form carrying the token of the session, because legacy pages are not
    // covered by CsrfProtectionListener. Keep the token of the session (regenerating it per request would
    // invalidate the one of the page).
    $token = Security::get_existing_token();
    if (null !== $action && !Security::check_token('post')) {
        api_not_allowed(true);
    }

    switch ($action) {
        case 'add_user_to_url':
            // Giving a user access to this URL is not a session management right (a session coach reaches this page).
            if (!api_is_platform_admin()) {
                api_not_allowed(true);
            }
            $user_id = (int) ($_POST['user_id'] ?? 0);
            if ($user_id > 0 && SessionManager::isUserSubscribedAsStudent($id_session, $user_id)) {
                $result = UrlManager::add_user_to_url($user_id, $url_id);
                $user_info = api_get_user_info($user_id);
                if ($result) {
                    Display::addFlash(
                        Display::return_message(
                            get_lang('The user has been added').' '.api_htmlentities(
                                api_get_person_name($user_info['firstname'], $user_info['lastname']),
                                ENT_QUOTES
                            ),
                            'confirm'
                        )
                    );
                }
            }
            header('Location: '.api_get_self().'?id_session='.$id_session);
            exit;

        case 'delete':
            $idChecked = $_POST['idChecked'] ?? null;
            if (is_array($idChecked)) {
                foreach ($idChecked as $courseCode) {
                    $courseInfo = api_get_course_info((string) $courseCode);
                    if (!empty($courseInfo['real_id'])) {
                        SessionManager::unsubscribe_course_from_session($id_session, (int) $courseInfo['real_id']);
                    }
                }
            }

            if (!empty($_POST['user'])) {
                SessionManager::unsubscribe_user_from_session($id_session, (int) $_POST['user']);
            }

            Display::addFlash(Display::return_message(get_lang('Update successful')));
            header('Location: '.api_get_self().'?id_session='.$id_session);
            exit;
    }
    Display::display_header($tool_name);

    echo Display::page_header(
        Display::getMdiIcon('google-classroom', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Session')
        ).' '.api_htmlentities($session->getTitle(), ENT_QUOTES)
    );
    echo Display::page_subheader(get_lang('General properties').$url); ?>
    <!-- General properties -->
    <table class="table table-hover table-striped data_table">
    <tr>
        <td><?php echo get_lang('General tutor'); ?> :</td>
        <td>
            <?php
            foreach ($session->getGeneralCoaches() as $generalCoach) {
                echo api_htmlentities($nameConvention->getPersonName($generalCoach), ENT_QUOTES).'<br>';
            }
            ?>
        </td>
    </tr>
    <?php if ($session->getCategory()) { ?>
    <tr>
        <td><?php echo get_lang('Sessions categories'); ?></td>
        <td><?php echo api_htmlentities($session->getCategory()->getTitle(), ENT_QUOTES); ?></td>
    </tr>
    <?php } ?>

    <?php if ($session->getDuration()) { ?>
        <tr>
            <td><?php echo get_lang('Duration'); ?></td>
            <td><?php echo $session->getDuration().' '.get_lang('Days'); ?></td>
        </tr>
    <?php } else { ?>
        <?php $sessionDates = SessionManager::parseSessionDates($session, true); ?>
        <tr>
            <td><?php echo get_lang('Access dates for students'); ?></td>
            <td><?php echo $sessionDates['access'] ?></td>
        </tr>
        <tr>
            <td><?php echo get_lang('Access dates for tutors'); ?></td>
            <td><?php echo $sessionDates['coach'] ?></td>
        </tr>
    <?php } ?>
    <tr>
        <td>
            <?php echo api_ucfirst(get_lang('Visibility after end date')); ?> :
        </td>
        <td>
            <?php echo SessionManager::getSessionVisibility($session); ?>
        </td>
    </tr>
    <?php

    $multiple_url_is_on = api_get_multiple_access_url();
    if ($multiple_url_is_on) {
        echo '<tr><td>';
        echo 'URL';
        echo '</td>';
        echo '<td>';
        $url_list = UrlManager::get_access_url_from_session($id_session);
        foreach ($url_list as $url_data) {
            echo api_htmlentities($url_data['url'], ENT_QUOTES).'<br />';
        }
        echo '</td></tr>';
    } ?>
    </table>
    <br />
    <?php
    echo Display::page_subheader(get_lang('Course list').$url); ?>
    <!--List of courses -->
    <table class="table table-hover table-striped data_table">
    <tr>
      <th width="35%"><?php echo get_lang('Course title'); ?></th>
      <th width="30%"><?php echo get_lang('Course tutor'); ?></th>
      <th width="20%"><?php echo get_lang('Users number'); ?></th>
    </tr>
    <?php
    if (0 == $session->getNbrCourses()) {
        echo '<tr>
            <td colspan="3">'.get_lang('No course for this session').'</td>
            </tr>';
    } else {
        // select the courses
        foreach ($session->getCourses() as $sessionRelCourse) {
            $course = $sessionRelCourse->getCourse();

            $coachSubscriptionList = $session->getSessionRelCourseRelUsersByStatus($course, Session::COURSE_COACH)
                ->map(
                    fn(SessionRelCourseRelUser $sessionCourseUser) => api_htmlentities($nameConvention->getPersonName($sessionCourseUser->getUser()), ENT_QUOTES)
                );

            $courseLink = Display::url(
                api_htmlentities($course->getTitle().' ('.$course->getVisualCode().')', ENT_QUOTES),
                api_get_course_url($course->getId(), $session->getId())
            );
            $coaches = $coachSubscriptionList ? implode('<br>', $coachSubscriptionList->getValues()) : get_lang('None');
            $nbrUsers = $sessionRelCourse->getNbrUsers();

            echo '
            <tr>
                <td>'.$courseLink.'</td>
                <td>'.$coaches.'</td>
                <td>'.$nbrUsers.'</td>
            </tr>';
        }
    } ?>
    </table>
    <br />
    <?php
    echo Display::page_subheader(get_lang('User list').$url); ?>
    <!--List of users -->
    <table class="table table-hover table-striped data_table">
        <tr>
            <th>
                <?php echo get_lang('User'); ?>
            </th>
            <th>
                <?php echo get_lang('Detail'); ?>
            </th>
        </tr>
    <?php

    if (0 == $session->getNbrUsers()) {
        echo '<tr>
                <td colspan="2">'.get_lang('No Users for this session').'</td>
            </tr>';
    } else {
        $users = SessionManager::getSessionStudentsWithAccessUrl(
            $id_session,
            $multiple_url_is_on ? $url_id : null,
            api_sort_by_first_name()
        );
        // change breadcrumb in destination page
        $orig_param = '&origin=resume_session&id_session='.$id_session;
        $confirm = addslashes(api_htmlentities(get_lang('Please confirm your choice'), ENT_QUOTES));
        $postButton = static function (string $action, string $field, int $value, string $icon, string $title, string $onSubmit = '') use ($id_session, $token): string {
            return '<form method="post" action="'.api_get_self().'?id_session='.$id_session.'" style="display: inline"'
                .('' !== $onSubmit ? ' onsubmit="'.$onSubmit.'"' : '').'>'
                .'<input type="hidden" name="action" value="'.$action.'">'
                .'<input type="hidden" name="'.$field.'" value="'.$value.'">'
                .'<input type="hidden" name="sec_token" value="'.$token.'">'
                .'<button type="submit" class="p-0 border-0 bg-transparent" title="'.api_htmlentities($title, ENT_QUOTES).'">'.$icon.'</button>'
                .'</form>';
        };
        foreach ($users as $user) {
            $user_link = '';
            if (!empty($user['user_id'])) {
                $user_link = '<a
                    href="'.api_get_path(WEB_CODE_PATH).'admin/user_information.php?user_id='.intval($user['user_id']).'">'.
                    api_htmlentities(api_get_person_name($user['firstname'], $user['lastname']), ENT_QUOTES).' ('.api_htmlentities($user['username'], ENT_QUOTES).')</a>';
            }

            $link_to_add_user_in_url = '';

            if ($multiple_url_is_on) {
                if (!$user['in_url']) {
                    $user_link .= ' '.Display::getMdiIcon('alert', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Users not added to the URL'));
                    $link_to_add_user_in_url = $postButton(
                        'add_user_to_url',
                        'user_id',
                        $user['user_id'],
                        Display::getMdiIcon(ActionIcon::ADD, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Add users to an URL')),
                        get_lang('Add users to an URL')
                    );
                }
            }

            echo '<tr>
                    <td width="90%">
                        '.$user_link.'
                    </td>
                    <td>
                        <a href="../my_space/myStudents.php?student='.$user['user_id'].''.$orig_param.'">'.
                        Display::getMdiIcon('chart-box', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Reporting')).'</a>&nbsp;
                        <a href="'.api_get_path(WEB_CODE_PATH).'session/session_course_user.php?id_user='.$user['user_id'].'&id_session='.$id_session.'">'.
                        Display::getMdiIcon('book-open-page-variant', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Block user from courses in this session')).'</a>&nbsp;
                        '.$postButton(
                            'delete',
                            'user',
                            $user['user_id'],
                            Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Delete')),
                            get_lang('Delete'),
                            "return confirm('".$confirm."');"
                        ).'
                        '.$link_to_add_user_in_url.'
                    </td>
                    </tr>';
        }
    } ?>
    </table>
<?php
} else {
        api_not_allowed();
    }
// footer
Display::display_footer();
