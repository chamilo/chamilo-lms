<?php

/* For licensing terms, see /license.txt */

/**
 * @author Julio Montoya <gugli100@gmail.com>
 */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\ObjectIcon;

$cidReset = true;
require_once __DIR__.'/../inc/global.inc.php';

api_block_anonymous_users();

if ('true' != api_get_setting('allow_social_tool')) {
    api_not_allowed(true);
}

$this_section = SECTION_SOCIAL;
$group_id = intval($_GET['id']);
$userGroup = new UserGroupModel();
$user_role = '';

//todo @this validation could be in a function in group_portal_manager
if (empty($group_id)) {
    api_not_allowed(true);
} else {
    $group_info = $userGroup->get($group_id);
    if (empty($group_info)) {
        api_not_allowed(true);
    }
    $user_role = $userGroup->get_user_group_role(
        api_get_user_id(),
        $group_id
    );
    // Role 0 means reader and also no relation at all: is_group_member() checks the relation.
    if (!$userGroup->is_group_member($group_id)) {
        api_not_allowed(true);
    }
}

$interbreadcrumb[] = ['url' => 'home.php', 'name' => get_lang('Social')];
$interbreadcrumb[] = ['url' => 'groups.php', 'name' => get_lang('Groups')];
$interbreadcrumb[] = ['url' => 'group_view.php?id='.$group_id, 'name' => $group_info['name']];
$interbreadcrumb[] = ['url' => '#', 'name' => get_lang('Members list')];

// Every action below changes another user's membership/role: it must carry a valid CSRF token (these
// were plain, state-changing GETs). Beyond that:
// - add confirms a PENDING invitation into real membership: the target's row must still be exactly
//   that, or a moderator could use it to reset an already-settled peer (even another moderator) back
//   to plain reader outside the intended invite workflow.
// - delete removes an established member at any rank, so it instead relies on
//   isGroupAdminOrOutranksTarget(): an admin may remove anyone, but a moderator may only remove a
//   strictly lower-ranked member, never a peer moderator or an admin.
// - set_moderator/delete_moderator already require the caller to be a group admin, who may act on
//   anyone (including another admin), so no further target check is needed there.
if (isset($_GET['action']) && 'add' === $_GET['action']) {
    // we add a user only if is a open group
    $user_join = intval($_GET['u']);
    //if i'm a moderator
    if ($userGroup->isGroupModerator($group_id)
        && Security::check_token('get')
        && GROUP_USER_PERMISSION_PENDING_INVITATION === $userGroup->get_user_group_role($user_join, $group_id)
    ) {
        $userGroup->update_user_role($user_join, $group_id);
        Display::addFlash(Display::return_message(get_lang('The user has been added')));
    }
}

if (isset($_GET['action']) && 'delete' === $_GET['action']) {
    // we add a user only if is a open group
    $user_join = intval($_GET['u']);
    //if i'm a moderator
    if (Security::check_token('get')
        && $userGroup->isGroupAdminOrOutranksTarget($group_id, $userGroup->get_user_group_role($user_join, $group_id))
    ) {
        $userGroup->delete_user_rel_group($user_join, $group_id);
        Display::addFlash(Display::return_message(get_lang('The user has been deleted')));
    }
}

if (isset($_GET['action']) && 'set_moderator' === $_GET['action']) {
    // we add a user only if is a open group
    $user_moderator = intval($_GET['u']);
    //if i'm the admin
    if ($userGroup->is_group_admin($group_id)
        && Security::check_token('get')
    ) {
        $userGroup->update_user_role(
            $user_moderator,
            $group_id,
            GROUP_USER_PERMISSION_MODERATOR
        );
        Display::addFlash(Display::return_message(get_lang('User updated to moderator')));
    }
}

if (isset($_GET['action']) && 'delete_moderator' === $_GET['action']) {
    // we add a user only if is a open group
    $user_moderator = intval($_GET['u']);
    //only group admins can do that
    if ($userGroup->is_group_admin($group_id)
        && Security::check_token('get')
    ) {
        $userGroup->update_user_role(
            $user_moderator,
            $group_id,
            GROUP_USER_PERMISSION_READER
        );
        Display::addFlash(Display::return_message(get_lang('User updated to reader')));
    }
}

// A fresh token for the links generated below (the one just checked above, if any, is now spent).
$token = Security::get_token();

$users = $userGroup->get_users_by_group(
    $group_id,
    false,
    [
        GROUP_USER_PERMISSION_ADMIN,
        GROUP_USER_PERMISSION_READER,
        GROUP_USER_PERMISSION_MODERATOR,
    ],
    0,
    1000
);
$new_member_list = [];

$social_avatar_block = SocialManager::show_social_avatar_block(
    'member_list',
    $group_id
);
//$social_menu_block = SocialManager::show_social_menu('member_list', $group_id);
$social_right_content = '<h2>'.$group_info['name'].'</h2>';

foreach ($users as $user) {
    switch ($user['relation_type']) {
        case GROUP_USER_PERMISSION_ADMIN:
            $user['link'] = Display::getMdiIcon(ObjectIcon::ADMIN_USER, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Admin')
            );
            break;
        case GROUP_USER_PERMISSION_READER:
            if (in_array(
                $user_role,
                [
                    GROUP_USER_PERMISSION_ADMIN,
                    GROUP_USER_PERMISSION_MODERATOR,
                ]
            )
            ) {
                $user['link'] = '<a href="group_members.php?id='.$group_id.'&u='.$user['id'].'&action=delete&sec_token='.$token.'">'.
                    Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Delete from group')
                    ).'</a>'.
                    '<a href="group_members.php?id='.$group_id.'&u='.$user['id'].'&action=set_moderator&sec_token='.$token.'">'.
                    Display::getMdiIcon(ActionIcon::ADD_USER, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Add as moderator')
                    ).'</a>';
            }
            break;
        case GROUP_USER_PERMISSION_PENDING_INVITATION:
            $user['link'] = '<a href="group_members.php?id='.$group_id.'&u='.$user['id'].'&action=add&sec_token='.$token.'">'.
                Display::getMdiIcon(ObjectIcon::PENDING_INVITATION, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Pending invitation')
                ).'</a>';
            break;
        case GROUP_USER_PERMISSION_MODERATOR:
            $user['link'] = Display::getMdiIcon(ObjectIcon::MODERATOR_USER, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Moderator')
            );
            //only group admin can manage moderators
            if (GROUP_USER_PERMISSION_ADMIN == $user_role) {
                $user['link'] .= '<a href="group_members.php?id='.$group_id.'&u='.$user['id'].'&action=delete_moderator&sec_token='.$token.'">'.
                    Display::getMdiIcon('account-voice-off', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Remove moderator')
                    ).'</a>';
            }
            break;
    }

    $userPicture = UserManager::getUserPicture($user['id']);
    $user['image'] = '<img src="'.$userPicture.'"  width="50px" height="50px" />';
    $new_member_list[] = $user;
}
if (count($new_member_list) > 0) {
    $social_right_content .= Display::return_sortable_grid(
        'list_members',
        [],
        $new_member_list,
        ['hide_navigation' => true, 'per_page' => 100],
        [],
        false,
        [true, false, true, false, false, true, true]
    );
}

$tpl = new Template(null);
$tpl->setHelp('Groups');
$tpl->assign('social_avatar_block', $social_avatar_block);
$tpl->assign('social_menu_block', '');
$tpl->assign('social_right_content', $social_right_content);

$social_layout = $tpl->get_template('social/home.tpl');
$tpl->display($social_layout);
