<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLpCategory;
use Chamilo\CourseBundle\Entity\CLpCategoryRelUser;
use Doctrine\Common\Collections\Criteria;

require_once __DIR__.'/../inc/global.inc.php';

api_protect_course_script();

$is_allowed_to_edit = api_is_allowed_to_edit(false, true, false, false);

if (!$is_allowed_to_edit) {
    api_not_allowed(true);
}

$categoryId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if (!learnpath::categoryBelongsToCurrentCourse($categoryId)) {
    api_not_allowed(true);
}

$subscriptionSettings = learnpath::getSubscriptionSettings();
if (false == $subscriptionSettings['allow_add_users_to_lp_category']) {
    api_not_allowed(true);
}

$allowUserGroups = ('true' === api_get_setting('lp.allow_lp_subscription_to_usergroups'));
$courseId = api_get_course_int_id();
$courseCode = api_get_course_id();
$sessionId = api_get_session_id();
$currentUser = api_get_user_entity(api_get_user_id());

$em = Database::getManager();

/** @var CLpCategory $category */
$repo = Container::getLpCategoryRepository();
$category = $repo->find($categoryId);

if (!$category) {
    api_not_allowed(true);
}

$interbreadcrumb[] = [
    'url' => 'lp_controller.php?action=list&'.api_get_cidreq(),
    'name' => get_lang('Learning paths'),
];
$interbreadcrumb[] = ['url' => '#', 'name' => strip_tags($category->getTitle())];

$url = api_get_self().'?'.api_get_cidreq().'&action=add_users_to_category&id='.$categoryId;

$message = Display::return_message(get_lang('Note that the inscription of users in a category will override the inscription of users in the Learning Path'));

// Building the form for Groups
$form = new FormValidator('lp_edit', 'post', $url);
$form->addElement('hidden', 'group_form', 1);
$form->addLabel('', $message);

// Group list
$groupList = \CourseManager::get_group_list_of_course(
    api_get_course_id(),
    api_get_session_id(),
    1,
    true
);
$groupChoices = array_column($groupList, 'name', 'id');
$session = api_get_session_entity($sessionId);

$courseRepo = Container::getCourseRepository();
$course = api_get_course_entity($courseId);

// Subscribed groups to a LP
$links = $category->getResourceNode()->getResourceLinks();

$selectedGroupChoices = [];
foreach ($links as $link) {
    if (null !== $link->getGroup()) {
        $selectedGroupChoices[] = $link->getGroup()->getIid();
    }
}

$groupMultiSelect = $form->addMultiSelect(
    'groups',
    get_lang('Groups'),
    $groupChoices
);

// submit button
$form->addButtonSave(get_lang('Save'));
$form->protect();

if ($allowUserGroups) {
    $formUserGroup = new FormValidator('lp_edit', 'post', $url);
    $formUserGroup->addHidden('usergroup_form', 1);

    $userGroup = new UserGroupModel();
    $conditions = [];
    $conditions['where'] = [' usergroup.course_id = ? ' => $courseId];
    $groups = $userGroup->getUserGroupInCourse($conditions);
    $allOptions = array_column($groups, 'name', 'id');
    $items = $userGroup->getGroupsByLpCategory($categoryId, $courseId, $sessionId);

    $selectedUserGroupChoices = [];
    if (!empty($items)) {
        foreach ($items as $data) {
            if (isset($allOptions[$data['usergroup_id']])) {
                $selectedUserGroupChoices[] = $data['usergroup_id'];
            }
        }
    }

    $userGroupMultiSelect = $formUserGroup->addMultiSelect(
        'usergroups',
        get_lang('Classes'),
        $allOptions
    );

    $formUserGroup->setDefaults(['usergroups' => $selectedUserGroupChoices]);
    $formUserGroup->addButtonSave(get_lang('Save'));
    $formUserGroup->protect();
    if ($formUserGroup->validate()) {
        $values = $formUserGroup->getSubmitValues();
        $courseEntity = api_get_course_entity($courseId);
        $sessionEntity = empty($sessionId) ? null : api_get_session_entity($sessionId);
        // The class subscriptions of the category in this context are the links of its resource node to a usergroup.
        $userGroupLinks = [];
        foreach ($category->getResourceNode()?->getResourceLinks() ?? [] as $link) {
            $linkedGroupId = $link->getUserGroup()?->getId();
            if (null !== $linkedGroupId
                && $link->getCourse()?->getId() === $courseId
                && $link->getSession()?->getId() === $sessionEntity?->getId()
            ) {
                $userGroupLinks[(int) $linkedGroupId] = $link;
            }
        }
        if (isset($values['usergroups'])) {
            $userGroups = array_map('intval', $values['usergroups']);
            foreach ($selectedUserGroupChoices as $userGroupId) {
                $userGroupId = (int) $userGroupId;
                if (!in_array($userGroupId, $userGroups, true)) {
                    if (isset($userGroupLinks[$userGroupId])) {
                        $em->remove($userGroupLinks[$userGroupId]);
                        // Flushed now: a later persist() of the category would cascade to the link and cancel it.
                        $em->flush();
                    }
                    $userList = $userGroup->get_users_by_usergroup($userGroupId);
                    foreach ($userList as $userId) {
                        $user = api_get_user_entity($userId);
                        $criteria = Criteria::create()->where(
                            Criteria::expr()->eq('user', $user)
                        );
                        $userCategory = $category->getUsers()->matching($criteria)->first();
                        if ($userCategory) {
                            $category->removeUsers($userCategory);
                        }
                    }
                }
            }

            foreach ($userGroups as $userGroupId) {
                // Only the classes of the course can be subscribed.
                $groupEntity = isset($allOptions[$userGroupId])
                    ? $em->getRepository(Usergroup::class)->find($userGroupId)
                    : null;
                if ($groupEntity) {
                    $category->addUserGroupLink($courseEntity, $groupEntity, $sessionEntity);
                }
            }
            $em->persist($category);
            $em->flush();

            $groups = $userGroup->getGroupsByLpCategory($categoryId, $courseId, $sessionId);
            foreach (array_column($groups, 'usergroup_id') as $groupId) {
                $userList = $userGroup->get_users_by_usergroup((int) $groupId);
                foreach ($userList as $userId) {
                    $user = api_get_user_entity($userId);
                    if ($user) {
                        $categoryUser = new CLpCategoryRelUser();
                        $categoryUser->setUser($user);
                        $category->addUser($categoryUser);
                    }
                }
            }

            $em->persist($category);
            $em->flush();
            Display::addFlash(Display::return_message(get_lang('Updated')));
        } else {
            foreach ($category->getUsers() as $userCategory) {
                $category->removeUsers($userCategory);
            }

            // Clean all
            foreach ($userGroupLinks as $link) {
                $em->remove($link);
            }
            $em->flush();
            $em->persist($category);
            $em->flush();
        }
        header("Location: $url");
        exit;
    }
}
$defaults = [];
if (!empty($selectedGroupChoices)) {
    $defaults['groups'] = $selectedGroupChoices;
}
$form->setDefaults($defaults);

// Getting subscribe users to the course.
$choices = [];
if (empty($sessionId)) {
    $subscribedUsers = $courseRepo->getSubscribedStudents($course);
    $subscribedUsers = $subscribedUsers->getQuery();
    $subscribedUsers = $subscribedUsers->execute();

    // Getting all users in a nice format.
    /** @var User $user */
    foreach ($subscribedUsers as $user) {
        $choices[$user->getId()] = $user->getFullNameWithClasses();
    }
} else {
    $users = CourseManager::get_user_list_from_course_code($course->getCode(), $sessionId);
    foreach ($users as $user) {
        $choices[$user['user_id']] = api_get_person_name($user['firstname'], $user['lastname']);
    }
}

// Getting subscribed users to a category.
$subscribedUsersInCategory = $category->getUsers();

$selectedChoices = [];
foreach ($subscribedUsersInCategory as $item) {
    $selectedChoices[] = $item->getUser()->getId();
}

// Building the form for Users
$formUsers = new FormValidator('lp_edit', 'post', $url);
$formUsers->addElement('hidden', 'user_form', 1);
$formUsers->addLabel('', $message);

$userMultiSelect = $formUsers->addMultiSelect(
    'users',
    get_lang('Users'),
    $choices
);
$formUsers->addButtonSave(get_lang('Save'));
$formUsers->protect();

$defaults = [];
if (!empty($selectedChoices)) {
    $defaults['users'] = $selectedChoices;
}

$formUsers->setDefaults($defaults);

// Building the form for Groups
$tpl = new Template();

if ($form->validate()) {
    $values = $formUsers->getSubmitValues();

    // Subscribing users
    $users = $values['users'] ?? [];
    $userForm = $values['user_form'] ?? [];

    if (!empty($userForm)) {
        $deleteUsers = [];
        if ($subscribedUsersInCategory) {
            /** @var CLpCategoryRelUser $user */
            foreach ($subscribedUsersInCategory as $user) {
                $userId = $user->getUser()->getId();

                if (!in_array($userId, $users, true)) {
                    $category->removeUsers($user);
                }
            }
        }

        foreach ($users as $userId) {
            $categoryUser = new CLpCategoryRelUser();
            $user = Container::getUserRepository()->find($userId);
            if ($user) {
                $categoryUser->setUser($user);
                $category->addUser($categoryUser);
            }
        }

        $em->persist($category);
        $em->flush();
        Display::addFlash(Display::return_message(get_lang('Update successful')));
    }

    // Subscribing groups
    $groups = $values['groups'] ?? [];
    $groupForm = $values['group_form'] ?? [];

    if (!empty($groupForm)) {
        if (!empty($selectedGroupChoices)) {
            $diff = array_diff($selectedGroupChoices, $groups);
            if (!empty($diff)) {
                foreach ($diff as $groupIdToDelete) {
                    foreach ($links as $link) {
                        if ($link->getGroup() && $link->getGroup()->getIid()) {
                            $em->remove($link);
                        }
                    }
                }
                $em->flush();
            }
        }

        foreach ($groups as $groupId) {
            $group = api_get_group_entity($groupId);
            $category->addGroupLink($course, $group);
        }

        $em->persist($category);
        $em->flush();

        Display::addFlash(Display::return_message(get_lang('Update successful')));
    }

    header("Location: $url");
    exit;
} else {
    $headers = [
        get_lang('Subscribe users to category'),
        get_lang('Subscribe groups to category'),
    ];
    $items = [$formUsers->toHtml(), $form->toHtml()];

    if ($allowUserGroups) {
        $headers[] = get_lang('Subscribe classes to category');
        $items[] = $formUserGroup->toHtml();
    }
    $tabs = Display::tabs($headers, $items);
    $tpl->assign('content', $tabs);
    $tpl->display_one_col_template();
}
