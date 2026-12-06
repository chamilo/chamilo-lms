<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\ToolIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CGroupCategory;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Criteria;
use Chamilo\CourseBundle\Entity\CGroupRelUsergroup;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\Session;

/**
 * This library contains some functions for group-management.
 *
 * @author Bart Mollet
 *
 * @todo Add $course_code parameter to all functions. So this GroupManager can
 * be used outside a session.
 */
class GroupManager
{
    /* DEFAULT_GROUP_CATEGORY:
    When group categories aren't available (platform-setting),
    all groups are created in this 'dummy'-category*/
    public const DEFAULT_GROUP_CATEGORY = 2;

    /**
     * infinite.
     */
    public const INFINITE = 99999;
    /**
     * No limit on the number of users in a group.
     */
    public const MEMBER_PER_GROUP_NO_LIMIT = 0;
    /**
     * No limit on the number of groups per user.
     */
    public const GROUP_PER_MEMBER_NO_LIMIT = 0;
    /**
     * The tools of a group can have 3 states
     * - not available
     * - public
     * - private.
     */
    public const TOOL_NOT_AVAILABLE = 0;
    public const TOOL_PUBLIC = 1;
    public const TOOL_PRIVATE = 2;
    public const TOOL_PRIVATE_BETWEEN_USERS = 3;

    /**
     * Constants for the available group tools.
     */
    public const GROUP_TOOL_FORUM = 0;
    public const GROUP_TOOL_DOCUMENTS = 1;
    public const GROUP_TOOL_CALENDAR = 2;
    public const GROUP_TOOL_ANNOUNCEMENT = 3;
    public const GROUP_TOOL_WORK = 4;
    public const GROUP_TOOL_WIKI = 5;
    public const GROUP_TOOL_CHAT = 6;

    public const DOCUMENT_MODE_SHARE = 0; // By default
    public const DOCUMENT_MODE_READ_ONLY = 1;
    public const DOCUMENT_MODE_COLLABORATION = 2;

    public function __construct()
    {
    }

    /**
     * @param int $courseId
     *
     * @return CGroup[]
     */
    public static function get_groups($courseId = 0)
    {
        $repo = Container::getGroupRepository();
        $course = api_get_course_entity($courseId);
        if (null !== $course) {
            return [];
        }

        $qb = $repo->getResourcesByCourse($course);

        return $qb->getQuery()->getResult();
    }

    /**
     * Get list of groups for current course.
     *
     * @param int    $categoryId       The id of the category from which the groups are
     *                                 requested
     * @param Course $course           Default is current course
     * @param int    $status           group status
     * @param int    $sessionId
     * @param bool   $getCount
     * @param bool   $notInGroup       Get groups not in a category
     * @param bool   $returnEntityList
     *
     * @return array|CGroup[] an array with all information about the groups
     */
    public static function get_group_list(
        $categoryId = null,
        Course $course = null,
        $status = null,
        $sessionId = 0,
        $getCount = false,
        $filterByKeyword = null,
        $returnEntityList = false
    ) {
        $course = $course ?? api_get_course_entity();

        if (null === $course) {
            return [];
        }

        $sessionId = empty($sessionId) ? api_get_session_id() : (int) $sessionId;

        if (is_string($filterByKeyword)) {
            $filterByKeyword = trim($filterByKeyword);
            if ('' === $filterByKeyword) {
                $filterByKeyword = null;
            }
        }

        $repo = Container::getGroupRepository();
        $session = api_get_session_entity($sessionId);

        // Do not rely on repository keyword filtering here.
        $qb = $repo->findAllByCourse($course, $session, null, $status, $categoryId);

        if ($returnEntityList) {
            $groups = $qb->getQuery()->getResult();

            if (null !== $filterByKeyword) {
                $keyword = api_strtolower($filterByKeyword);
                $groups = array_values(array_filter($groups, static function (CGroup $group) use ($keyword) {
                    $title = api_strtolower((string) $group->getTitle());
                    $description = api_strtolower((string) $group->getDescription());

                    return false !== api_strpos($title, $keyword) || false !== api_strpos($description, $keyword);
                }));
            }

            if ($getCount) {
                return count($groups);
            }

            return $groups;
        }

        $groups = $qb->getQuery()->getArrayResult();

        if (null !== $filterByKeyword) {
            $keyword = api_strtolower($filterByKeyword);
            $groups = array_values(array_filter($groups, static function (array $group) use ($keyword) {
                $title = api_strtolower((string) ($group['title'] ?? ''));
                $description = api_strtolower((string) ($group['description'] ?? ''));

                return false !== api_strpos($title, $keyword) || false !== api_strpos($description, $keyword);
            }));
        }

        if ($getCount) {
            return count($groups);
        }

        return $groups;
    }

    /**
     * Create a group.
     *
     * @param string $name        The name for this group
     * @param int    $category_id
     * @param int    $tutor       The user-id of the group's tutor
     * @param int    $places      How many people can subscribe to the new group
     *
     * @return int
     */
    public static function create_group($name, $category_id, $tutor, $places)
    {
        $_course = api_get_course_info();
        $session_id = api_get_session_id();
        $course_id = $_course['real_id'];
        $category = self::get_category($category_id);
        $places = (int) $places;

        // Default values
        $docState = CGroup::TOOL_PRIVATE;
        $calendarState = CGroup::TOOL_PRIVATE;
        $workState = CGroup::TOOL_PRIVATE;
        $anonuncementState = CGroup::TOOL_PRIVATE;
        $forumState = CGroup::TOOL_PRIVATE;
        $wikiState = CGroup::TOOL_PRIVATE;
        $chatState = CGroup::TOOL_PRIVATE;
        $selfRegAllowed = 0;
        $selfUnregAllwoed = 0;
        $documentAccess = 0;

        if ($category) {
            if (0 == $places) {
                //if the amount of users per group is not filled in, use the setting from the category
                $places = $category['max_student'];
            } else {
                if ($places > $category['max_student'] && 0 != $category['max_student']) {
                    $places = $category['max_student'];
                }
            }
            $docState = $category['doc_state'];
            $calendarState = $category['calendar_state'];
            $workState = $category['work_state'];
            $anonuncementState = $category['announcements_state'];
            $forumState = $category['forum_state'];
            $wikiState = $category['wiki_state'];
            $chatState = $category['chat_state'];
            $selfRegAllowed = $category['self_reg_allowed'];
            $selfUnregAllwoed = $category['self_unreg_allowed'];
            $documentAccess = isset($category['document_access']) ? $category['document_access'] : 0;
        }

        $course = api_get_course_entity($course_id);
        $session = api_get_session_entity($session_id);

        $category = null;
        if (!empty($category_id)) {
            $category = Container::getGroupCategoryRepository()->find($category_id);
        }

        /** @var CGroup $group */
        $group = (new CGroup())
            ->setTitle($name)
            ->setCategory($category)
            ->setMaxStudent($places)
            ->setDocState($docState)
            ->setCalendarState($calendarState)
            ->setWorkState($workState)
            ->setForumState($forumState)
            ->setWikiState($wikiState)
            ->setAnnouncementsState($anonuncementState)
            ->setChatState($chatState)
            ->setSelfRegistrationAllowed(1 === (int) $selfRegAllowed)
            ->setSelfUnregistrationAllowed(1 === (int) $selfUnregAllwoed)
            ->setDocumentAccess((int) $documentAccess)
            ->setParent($course)
            ->addCourseLink($course, $session)
        ;

        $repo = Container::getGroupRepository();
        $repo->create($group);
        $lastId = $group->getIid();

        if ($lastId) {
            // create a forum if needed
            if ($forumState >= 0) {
                $forumName = get_lang('Group forums');
                $repo = Container::getForumCategoryRepository();
                $category = $repo->findCourseResourceByTitle($forumName, $course->getResourceNode(), $course);
                /*$criteria = ['cId' => $course_id, 'catTitle' => $forumName];
                $category = $repo->findOneBy($criteria);*/

                if (empty($category)) {
                    $categoryId = saveForumCategory(['forum_category_title' => $forumName]);
                } else {
                    $categoryId = $category->getIid();
                }

                $values = [];
                $values['forum_title'] = $name;
                $values['group_id'] = $lastId;
                $values['forum_category'] = $categoryId;
                $values['allow_anonymous_group']['allow_anonymous'] = 0;
                $values['students_can_edit_group']['students_can_edit'] = 0;
                $values['approval_direct_group']['approval_direct'] = 0;
                $values['allow_attachments_group']['allow_attachments'] = 1;
                $values['allow_new_threads_group']['allow_new_threads'] = 1;
                $values['default_view_type_group']['default_view_type'] = api_get_setting('default_forum_view');
                $values['group_forum'] = $lastId;
                if ('1' == $forumState) {
                    $values['public_private_group_forum_group']['public_private_group_forum'] = 'public';
                } elseif ('2' == $forumState) {
                    $values['public_private_group_forum_group']['public_private_group_forum'] = 'private';
                } elseif ('0' == $forumState) {
                    $values['public_private_group_forum_group']['public_private_group_forum'] = 'unavailable';
                }
                store_forum($values);
            }
        }

        return $lastId;
    }

    /**
     * Every column of an entity's table, aliased to the column names the legacy callers read (SELECT alias.*).
     * Scalar fields are selected by property, owning to-one associations through IDENTITY().
     */
    private static function entityRowsQueryBuilder(string $class, string $alias): QueryBuilder
    {
        $metadata = Container::getEntityManager()->getClassMetadata($class);
        $select = [];
        foreach ($metadata->getFieldNames() as $field) {
            $select[] = $alias.'.'.$field.' AS '.$metadata->getColumnName($field);
        }
        foreach ($metadata->getAssociationMappings() as $name => $association) {
            if ($metadata->isAssociationInverseSide($name) || !$metadata->isSingleValuedAssociation($name)) {
                continue;
            }
            $select[] = 'IDENTITY('.$alias.'.'.$name.') AS '.$association->joinColumns[0]->name;
        }

        return Container::getEntityManager()->createQueryBuilder()
            ->select(...$select)
            ->from($class, $alias)
        ;
    }

    /**
     * The raw table row used to come back with the database representation of every value (integers as
     * integers, booleans as 0/1): bring the hydrated values back to that shape.
     */
    private static function toLegacyEntityRow(string $class, array $row): array
    {
        $em = Container::getEntityManager();
        $metadata = $em->getClassMetadata($class);
        $platform = $em->getConnection()->getDatabasePlatform();
        foreach ($metadata->getFieldNames() as $field) {
            $column = $metadata->getColumnName($field);
            if (isset($row[$column])) {
                $row[$column] = Type::getType($metadata->getTypeOfField($field))
                    ->convertToDatabaseValue($row[$column], $platform);
            }
        }
        foreach ($metadata->getAssociationMappings() as $name => $association) {
            if ($metadata->isAssociationInverseSide($name) || !$metadata->isSingleValuedAssociation($name)) {
                continue;
            }
            $column = $association->joinColumns[0]->name;
            if (isset($row[$column])) {
                $row[$column] = (int) $row[$column];
            }
        }

        return $row;
    }

    /**
     * Rows as Database::fetch_array() used to return them: every value under its column name and under its
     * position.
     */
    private static function withNumericKeys(array $row): array
    {
        foreach ($row as $value) {
            $row[] = $value;
        }

        return $row;
    }

    /**
     * Insert one row (DBAL query builder, bound parameters).
     *
     * @param array<string, mixed> $values column => value
     */
    private static function insertRow(string $table, array $values): void
    {
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()->insert($table);
        foreach ($values as $column => $value) {
            $qb->setValue($column, ':'.$column)->setParameter($column, $value);
        }
        $qb->executeStatement();
    }

    /**
     * Create subgroups.
     * This function creates new groups based on an existing group. It will
     * create the specified number of groups and fill those groups with users
     * from the base group.
     *
     * @param int $group_id         the group from which subgroups have to be created
     * @param int $number_of_groups The number of groups that have to be created
     */
    public static function create_subgroups($group_id, $number_of_groups)
    {
        // The users are distributed modulo the number of groups: nothing to create (and no division) below one.
        $number_of_groups = (int) $number_of_groups;
        if ($number_of_groups < 1) {
            return;
        }

        $category_id = self::create_category(
            get_lang('Subgroups'),
            '',
            self::TOOL_PRIVATE,
            self::TOOL_PRIVATE,
            0,
            0,
            1,
            1
        );
        $users = self::get_users($group_id);
        $group_ids = [];

        for ($group_nr = 1; $group_nr <= $number_of_groups; $group_nr++) {
            $group_ids[] = self::create_group(
                get_lang('Subgroup').' '.$group_nr,
                $category_id,
                0,
                0
            );
        }

        $members = [];
        foreach ($users as $index => $user_id) {
            $groupId = $group_ids[$index % $number_of_groups];
            self::subscribeUsers(
                $user_id,
                api_get_group_entity($groupId)
            );
            $members[$groupId] = ($members[$groupId] ?? 0) + 1;
        }

        $em = Container::getEntityManager();
        foreach ($members as $subgroupId => $places) {
            $em->createQueryBuilder()
                ->update(CGroup::class, 'g')
                ->set('g.maxStudent', ':places')
                ->where('g.iid = :groupId')
                ->setParameter('places', (int) $places)
                ->setParameter('groupId', (int) $subgroupId)
                ->getQuery()
                ->execute()
            ;
        }
    }

    /**
     * Create a group for every class subscribed to the current course.
     *
     * @param int $categoryId The category in which the groups should be created
     *
     * @return array
     */
    public static function create_class_groups(int $categoryId, array $classIds = []): array
    {
        $options['where'] = [' usergroup.course_id = ? ' => api_get_course_int_id()];
        $obj = new UserGroupModel();
        $classes = $obj->getUserGroupInCourse($options);
        $group_ids = [];

        foreach ($classes as $class) {
            if (in_array((int)$class['id'], $classIds)) {
                $userList = $obj->get_users_by_usergroup($class['id']);
                $groupId = self::create_group(
                    $class['title'],
                    $categoryId,
                    0,
                    null
                );

                if ($groupId) {
                    self::subscribeUsers($userList, api_get_group_entity($groupId));
                    $group_ids[] = $groupId;
                }
            }
        }

        return $group_ids;
    }

    /**
     * Create a group for every class subscribed to the current course
     *
     * @todo: move part of doctrine query in repository for future
     *
     * @author Esteban Ristich <esteban.ristich@protonmail.com>
     *
     * @param int $category_id The category in which the groups should be created
     * @param array $classIds The ids of the classes to be created
     *
     * @return array
     * @throws \Doctrine\DBAL\DBALException
     */
    public static function create_usergroup_consistent_groups($category_id = 0, $classIds = [])
    {
        // check if group is not duplicated in same category
        /** @var \Chamilo\CourseBundle\Repository\CGroupRelUsergroupRepository $relRepository */
        $relRepository = Database::getManager()->getRepository(CGroupRelUsergroup::class);
        $filteredClassIds = $classIds;

        foreach ($classIds as $k => $classId) {
            // get count of duplicated groups in the same category
            $qb = $relRepository->createQueryBuilder('gru');
            $qb = $qb->select('count(gru.id)');
            $qb = $qb->innerJoin('gru.group', 'g', \Doctrine\ORM\Query\Expr\Join::WITH, 'g.category = :categoryId');
            $qb->setParameter('categoryId', $category_id);
            $qb->where($qb->expr()->eq('gru.usergroup', ':usergroupId'));
            $qb->setParameter('usergroupId', $classId);
            // $rawSQL = $qb->getQuery()->getSql();
            $groupNb = $qb->getQuery()->getSingleScalarResult();
            $isDuplicate = $groupNb !== 0;
            if ($isDuplicate) {
                unset($filteredClassIds[$k]);
            }
        }

        $categorieGroupe = self::get_category($category_id);
        if ((api_get_setting('allow_group_categories') === 'true') && 0 === count($categorieGroupe)) {
            $category_id = self::create_category(get_lang('DefaultGroupCategory'));
        }

        /*
        if (0 === $category_id) {
            return [];
        }
        */

        $courseId = api_get_course_int_id();
        $sessionId = api_get_session_id();
        $em = Database::getManager();
        $session = api_get_session_entity($sessionId);
        $course = api_get_course_entity($courseId);
        $group_ids = [];

        foreach ($filteredClassIds as $classId) {
            $usergroup = $em->getRepository(Usergroup::class)->find($classId);
            if (null === $usergroup) {
                continue;
            }

            $groupId = self::create_group(
                $usergroup->getTitle(),
                $category_id,
                0,
                null
            );

            if (!$groupId) {
                continue;
            }

            $group = $em->getRepository(CGroup::class)->find($groupId);

            $obj = new UserGroupModel();
            $userList = $obj->get_users_by_usergroup($classId);
            self::subscribeUsers($userList, api_get_group_entity($groupId));

            $groupRelUsergroup = (new CGroupRelUsergroup())
                ->setGroup($group)
                ->setUsergroup($usergroup)
                ->setSession($session)
                ->setCourse($course)
                ->setReadyAutogroup(false)
            ;

            $em->persist($groupRelUsergroup);
            $em->flush();

            $group_ids[] = $groupRelUsergroup->getId();
        }

        return $group_ids;
    }

    /**
     * Get the usergroup linked to the group if it exists.
     *
     * @author Esteban Ristich <esteban.ristich@protonmail.com>
     *
     * @param CGroup $groupId
     * @return Usergroup|null
     */
    public static function get_usergroup_link(CGroup $group): ?Usergroup
    {
        $rel = Database::getManager()
            ->getRepository(CGroupRelUsergroup::class)
            ->findOneBy(['group' => $group]);

        return $rel instanceof CGroupRelUsergroup ? $rel->getUsergroup() : null;
    }

    public static function isGroupLinkedToUsergroup(CGroup $group): bool
    {
        return null !== Database::getManager()
            ->getRepository(CGroupRelUsergroup::class)
            ->findOneBy(['group' => $group]);
    }


    /**
     * @param int $usergroupId
     * @return array
     * @throws \Doctrine\ORM\Exception\NotSupported
     */
    public static function getGroupsLinkedToUsergroup(int $usergroupId): array
    {
        $rels = Database::getManager()
            ->getRepository(CGroupRelUsergroup::class)
            ->findBy(['usergroup' => $usergroupId]);

        $results = [];
        foreach ($rels as $rel) {
            $results[] = [
                'course' => $rel->getCourse(),
                'group' => $rel->getGroup(),
            ];
        }

        return $results;
    }

    public static function remove_group_consistent_link(CGroup $group): bool
    {
        $em = Database::getManager();
        $rel = $em->getRepository(CGroupRelUsergroup::class)
            ->findOneBy(['group' => $group]);

        if (!$rel instanceof CGroupRelUsergroup) {
            return false;
        }

        $em->remove($rel);
        $em->flush();

        return true;
    }

    /**
     * Remove the course groups linked to a class when the class is unsubscribed from a course.
     *
     * The class members are removed from the linked groups. If a linked group becomes empty, the
     * group is deleted. If users not coming from the class remain in the group, the group is kept
     * and only the class link is removed.
     */
    public static function cleanupGroupsLinkedToUsergroupForCourse(
        int $usergroupId,
        int $courseId,
        int $sessionId = 0
    ): void {
        if ($usergroupId <= 0 || $courseId <= 0) {
            return;
        }

        $obj = new UserGroupModel();
        $classUserIds = $obj->get_users_by_usergroup($usergroupId);
        $classUserIds = array_values(array_unique(array_filter(array_map('intval', $classUserIds))));

        $em = Database::getManager();
        $relRepository = $em->getRepository(CGroupRelUsergroup::class);

        $qb = $relRepository->createQueryBuilder('rel')
            ->where('IDENTITY(rel.usergroup) = :usergroupId')
            ->andWhere('IDENTITY(rel.course) = :courseId')
            ->setParameter('usergroupId', $usergroupId)
            ->setParameter('courseId', $courseId)
        ;

        if ($sessionId > 0) {
            $qb->andWhere('IDENTITY(rel.session) = :sessionId')
                ->setParameter('sessionId', $sessionId)
            ;
        } else {
            $qb->andWhere('rel.session IS NULL');
        }

        /** @var CGroupRelUsergroup[] $relations */
        $relations = $qb->getQuery()->getResult();
        if (empty($relations)) {
            return;
        }

        $courseInfo = api_get_course_info_by_id($courseId);

        foreach ($relations as $relation) {
            $group = $relation->getGroup();

            if (!empty($classUserIds)) {
                self::unsubscribeUsers($classUserIds, $group, $courseId);
            }

            $remainingUserIds = self::getGroupUserIds($group, $courseId);

            if (empty($remainingUserIds) && !empty($courseInfo)) {
                self::deleteGroup($group, $courseInfo['code']);
            } else {
                $em->remove($relation);
                $em->flush();
            }
        }
    }


    /**
     * Synchronize every course group linked to a class with the current class members.
     */
    public static function synchronizeGroupsLinkedToUsergroup(int $usergroupId, ?array $targetUserIds = null): void
    {
        $obj = new UserGroupModel();
        $targetUserIds = null === $targetUserIds ? $obj->get_users_by_usergroup($usergroupId) : $targetUserIds;
        $targetUserIds = array_values(array_unique(array_filter(array_map('intval', $targetUserIds))));

        foreach ($obj->getGroupsByUsergroup($usergroupId) as $groupData) {
            $groupId = (int) ($groupData['groupId'] ?? 0);
            $courseId = (int) ($groupData['cId'] ?? 0);

            if (empty($groupId) || empty($courseId)) {
                continue;
            }

            $group = api_get_group_entity($groupId);
            if (!$group instanceof CGroup) {
                continue;
            }

            self::synchronizeGroupUsers($group, $courseId, $targetUserIds);
        }
    }

    /**
     * Make a group membership exactly match the given user list in the given course context.
     */
    public static function synchronizeGroupUsers(CGroup $group, int $courseId, array $targetUserIds): void
    {
        $courseId = (int) $courseId;
        if (empty($courseId)) {
            return;
        }

        $targetUserIds = array_values(array_unique(array_filter(array_map('intval', $targetUserIds))));
        $currentUserIds = self::getGroupUserIds($group, $courseId);

        $usersToAdd = array_values(array_diff($targetUserIds, $currentUserIds));
        $usersToRemove = array_values(array_diff($currentUserIds, $targetUserIds));

        self::insertGroupUsers($usersToAdd, $group, $courseId);
        self::unsubscribeUsers($usersToRemove, $group, $courseId);
    }

    private static function getGroupUserIds(CGroup $group, int $courseId): array
    {
        $groupId = (int) $group->getIid();
        $courseId = (int) $courseId;

        $userIds = Container::getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(gu.user) AS user_id')
            ->from(CGroupRelUser::class, 'gu')
            ->where('gu.cId = :courseId')
            ->andWhere('gu.group = :groupId')
            ->setParameter('courseId', $courseId)
            ->setParameter('groupId', $groupId)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        return array_values(array_unique(array_map('intval', $userIds)));
    }

    private static function insertGroupUsers(array $userList, CGroup $group, int $courseId): void
    {
        $userList = array_values(array_unique(array_filter(array_map('intval', $userList))));
        if (empty($userList)) {
            return;
        }

        $groupId = (int) $group->getIid();
        $courseId = (int) $courseId;

        foreach ($userList as $userId) {
            if (self::is_subscribed($userId, $group, $courseId)) {
                continue;
            }

            self::insertRow(
                Database::get_course_table(TABLE_GROUP_USER),
                ['c_id' => $courseId, 'user_id' => $userId, 'group_id' => $groupId, 'status' => 0, 'role' => '']
            );
        }
    }


    /**
     * Deletes groups and their data.
     *
     * @author Christophe Gesche <christophe.gesche@claroline.net>
     * @author Hugues Peeters <hugues.peeters@claroline.net>
     * @author Bart Mollet
     *
     * @param string $course_code Default is current course
     *
     * @return int - number of groups deleted
     */
    public static function deleteGroup(CGroup $group, $course_code = null)
    {
        if (empty($group)) {
            return false;
        }
        $course_info = api_get_course_info($course_code);
        if (empty($course_info)) {
            return false;
        }

        $em = Database::getManager();
        $groupIid = $group->getIid();

        // Unsubscribe all users
        self::unsubscribeAllUsers($groupIid);
        self::unsubscribe_all_tutors($groupIid);

        $em
            ->createQuery(
                'DELETE FROM Chamilo\CourseBundle\Entity\CForum f WHERE f.forumOfGroup = :group'
            )
            ->execute(['group' => $groupIid]);

        // delete the groups
        $repo = Container::getGroupRepository();
        $em->remove($group);
        $em->flush();

        return true;
    }

    /**
     * Get group properties.
     *
     * @param int $group_id the group from which properties are requested
     *
     * @return array All properties. Array-keys are:
     *               name, tutor_id, description, maximum_number_of_students,
     *               directory and visibility of tools
     */
    public static function get_group_properties($group_id)
    {
        $group_id = (int) $group_id;

        if (empty($group_id)) {
            return null;
        }

        $db_object = self::entityRowsQueryBuilder(CGroup::class, 'g')
            ->where('g.iid = :groupId')
            ->setParameter('groupId', $group_id)
            ->getQuery()
            ->getArrayResult()[0] ?? null;
        $db_object = null === $db_object ? null : (object) self::toLegacyEntityRow(CGroup::class, $db_object);

        $result = [];
        if ($db_object) {
            $result['id'] = $db_object->iid;
            $result['iid'] = $db_object->iid;
            $result['name'] = $db_object->title; // for temporary compatibility with title - should be removed in the long run
            $result['title'] = $db_object->title;
            $result['status'] = $db_object->status;
            $result['description'] = $db_object->description;
            $result['maximum_number_of_students'] = $db_object->max_student;
            $result['max_student'] = $db_object->max_student;
            $result['doc_state'] = $db_object->doc_state;
            $result['work_state'] = $db_object->work_state;
            $result['calendar_state'] = $db_object->calendar_state;
            $result['announcements_state'] = $db_object->announcements_state;
            $result['forum_state'] = $db_object->forum_state;
            $result['wiki_state'] = $db_object->wiki_state;
            $result['chat_state'] = $db_object->chat_state;
            $result['self_registration_allowed'] = $db_object->self_registration_allowed;
            $result['self_unregistration_allowed'] = $db_object->self_unregistration_allowed;
            $result['count_users'] = 0;
            /*$result['count_users'] = count(
                self::get_subscribed_users($result)
            );*/
            /*$result['count_tutor'] = count(
                self::get_subscribed_tutors($result)
            );*/
            //$result['count_all'] = $result['count_users'] + $result['count_tutor'];
            $result['count_all'] = null;
            $result['document_access'] = isset($db_object->document_access) ? $db_object->document_access : self::DOCUMENT_MODE_SHARE;
        }

        return $result;
    }

    /**
     * @param string $name
     * @param string $courseCode
     * @param int    $sessionId
     *
     * @return array
     */
    public static function getGroupByName($name, $courseCode = null, $sessionId = 0)
    {
        $name = trim($name);

        if (empty($name)) {
            return [];
        }

        $course_info = api_get_course_info($courseCode);
        if (empty($course_info['real_id'])) {
            return [];
        }
        $course_id = (int) $course_info['real_id'];
        $sessionId = empty($sessionId) ? api_get_session_id() : (int) $sessionId;
        $sessionCondition = empty($sessionId) ? 'rl.session_id IS NULL' : 'rl.session_id = :session';
        $params = ['course' => $course_id, 'title' => $name];
        if (!empty($sessionId)) {
            $params['session'] = $sessionId;
        }

        $table = Database::get_course_table(TABLE_GROUP);
        // c_group_info has no c_id nor name: the course/session come from the resource link, the name is "title".
        $sql = "SELECT g.* FROM $table g
                INNER JOIN resource_link rl ON rl.resource_node_id = g.resource_node_id
                WHERE
                  rl.c_id = :course AND
                  rl.deleted_at IS NULL AND
                  $sessionCondition AND
                  g.title = :title
                LIMIT 1";
        $group = Database::getManager()->getConnection()->fetchAssociative($sql, $params);

        return false === $group ? [] : $group;
    }

    /**
     * Set group properties
     * Changes the group's properties.
     *
     * @param int       Group Id
     * @param string    Group name
     * @param string    Group description
     * @param int       Max number of students in group
     * @param int       Document tool's visibility (0=none,1=private,2=public)
     * @param int       Work tool's visibility (0=none,1=private,2=public)
     * @param int       Calendar tool's visibility (0=none,1=private,2=public)
     * @param int       Announcement tool's visibility (0=none,1=private,2=public)
     * @param int       Forum tool's visibility (0=none,1=private,2=public)
     * @param int       Wiki tool's visibility (0=none,1=private,2=public)
     * @param int       Chat tool's visibility (0=none,1=private,2=public)
     * @param bool Whether self registration is allowed or not
     * @param bool Whether self unregistration is allowed or not
     * @param int $categoryId
     * @param int $documentAccess
     *
     * @return bool TRUE if properties are successfully changed, false otherwise
     */
    public static function set_group_properties(
        $group_id,
        $name,
        $description,
        $maxStudent,
        $docState,
        $workState,
        $calendarState,
        $anonuncementState,
        $forumState,
        $wikiState,
        $chatState,
        $selfRegistrationAllowed,
        $selfUnRegistrationAllowed,
        $categoryId = null,
        $documentAccess = 0
    ) {
        $group_id = (int) $group_id;
        if (empty($group_id)) {
            return false;
        }

        $maxStudent = (int) $maxStudent;
        $docState = (int) $docState;
        $workState = (int) $workState;
        $calendarState = (int) $calendarState;
        $anonuncementState = (int) $anonuncementState;
        $forumState = (int) $forumState;
        $wikiState = (int) $wikiState;
        $chatState = (int) $chatState;
        $selfRegistrationAllowed = (int) $selfRegistrationAllowed;
        $selfUnRegistrationAllowed = (int) $selfUnRegistrationAllowed;
        $documentAccess = (int) $documentAccess;

        $resolvedCategoryId = null;

        if ('true' === api_get_setting('allow_group_categories')) {
            if (!empty($categoryId)) {
                $categoryInfo = self::get_category((int) $categoryId);
                if (!empty($categoryInfo) && !empty($categoryInfo['iid'])) {
                    $resolvedCategoryId = (int) $categoryInfo['iid'];
                }
            }

            if (null === $resolvedCategoryId) {
                $currentCategory = self::get_category_from_group($group_id);
                if (!empty($currentCategory) && !empty($currentCategory['iid'])) {
                    $resolvedCategoryId = (int) $currentCategory['iid'];
                }
            }
        }

        $em = Container::getEntityManager();
        $qb = $em->createQueryBuilder()
            ->update(CGroup::class, 'g')
            ->set('g.title', ':title')
            ->set('g.description', ':description')
            ->set('g.category', null === $resolvedCategoryId ? 'NULL' : ':categoryId')
            ->set('g.maxStudent', ':maxStudent')
            ->set('g.docState', ':docState')
            ->set('g.workState', ':workState')
            ->set('g.calendarState', ':calendarState')
            ->set('g.announcementsState', ':announcementsState')
            ->set('g.forumState', ':forumState')
            ->set('g.wikiState', ':wikiState')
            ->set('g.chatState', ':chatState')
            ->set('g.selfRegistrationAllowed', ':selfRegistrationAllowed')
            ->set('g.selfUnregistrationAllowed', ':selfUnregistrationAllowed')
            ->set('g.documentAccess', ':documentAccess')
            ->where('g.iid = :groupId')
            ->setParameter('title', (string) $name)
            ->setParameter('description', (string) $description)
            ->setParameter('maxStudent', $maxStudent)
            ->setParameter('docState', $docState)
            ->setParameter('workState', $workState)
            ->setParameter('calendarState', $calendarState)
            ->setParameter('announcementsState', $anonuncementState)
            ->setParameter('forumState', $forumState)
            ->setParameter('wikiState', $wikiState)
            ->setParameter('chatState', $chatState)
            ->setParameter('selfRegistrationAllowed', $selfRegistrationAllowed)
            ->setParameter('selfUnregistrationAllowed', $selfUnRegistrationAllowed)
            ->setParameter('documentAccess', $documentAccess)
            ->setParameter('groupId', $group_id)
        ;
        if (null !== $resolvedCategoryId) {
            $qb->setParameter('categoryId', $resolvedCategoryId);
        }
        $qb->getQuery()->execute();

        $forumVisibility = [1 => 'public', 2 => 'private', 0 => 'unavailable'][$forumState] ?? null;
        if (null !== $forumVisibility) {
            $em->createQueryBuilder()
                ->update(CForum::class, 'f')
                ->set('f.forumGroupPublicPrivate', ':visibility')
                ->where('f.forumOfGroup = :groupId')
                ->setParameter('visibility', $forumVisibility)
                ->setParameter('groupId', $group_id)
                ->getQuery()
                ->execute()
            ;
        }

        return true;
    }

    /**
     * Get the total number of groups for the current course.
     *
     * @return int the number of groups for the current course
     */
    public static function get_number_of_groups()
    {
        $repo = Container::getGroupRepository();

        $course = api_get_course_entity(api_get_course_int_id());
        if (null === $course) {
            return 0;
        }

        $session = api_get_session_entity(api_get_session_id());
        $group = api_get_group_entity(api_get_group_id());
        $qb = $repo->getResourcesByCourse($course, $session, $group);
        $qb->select('count(resource)');

        return $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Get all categories.
     */
    public static function get_categories(Course $course = null): array
    {
        $repo = Container::getGroupCategoryRepository();

        if (null === $course) {
            $course = api_get_course_entity(api_get_course_int_id());
        }

        $session = api_get_session_entity(api_get_session_id());
        $group = null;

        $qb = $repo->getResourcesByCourse($course, $session, $group, null, true, true);

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * Get a group category.
     *
     * @param int    $id          The category id
     * @param string $course_code The course (default = current course)
     *
     * @return array
     */
    public static function get_category($id, $course_code = null)
    {
        if (empty($id)) {
            return [];
        }

        $courseInfo = api_get_course_info($course_code);
        $courseId = $courseInfo['real_id'];
        $id = (int) $id;
        $row = self::entityRowsQueryBuilder(CGroupCategory::class, 'gc')
            ->where('gc.iid = :id')
            ->setParameter('id', $id)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()[0] ?? null;

        return null === $row ? [] : self::withNumericKeys(self::toLegacyEntityRow(CGroupCategory::class, $row));
    }

    /**
     * Get a group category.
     *
     * @param string $title
     * @param string $course_code The course (default = current course)
     *
     * @return array
     */
    public static function getCategoryByTitle($title, $course_code = null)
    {
        $title = trim($title);

        if (empty($title)) {
            return [];
        }

        $course_info = api_get_course_info($course_code);
        if (empty($course_info['real_id'])) {
            return [];
        }
        $courseId = (int) $course_info['real_id'];
        $table = Database::get_course_table(TABLE_GROUP_CATEGORY);
        // c_group_category has no c_id: the course is given by the category's resource link.
        $sql = "SELECT c.* FROM $table c
                INNER JOIN resource_link rl ON rl.resource_node_id = c.resource_node_id
                WHERE rl.c_id = :course AND rl.deleted_at IS NULL AND c.title = :title
                LIMIT 1";
        $category = Database::getManager()->getConnection()->fetchAssociative(
            $sql,
            ['course' => $courseId, 'title' => $title]
        );

        return false === $category ? [] : $category;
    }

    /**
     * Get the unique category of a given group.
     *
     * @param int    $group_id    The iid of the group
     * @param string $course_code The course in which the group is (default =
     *                            current course)
     *
     * @return array The category
     */
    public static function get_category_from_group($group_id, $course_code = '')
    {
        $group_id = (int) $group_id;

        if (empty($group_id)) {
            return [];
        }

        $course_info = api_get_course_info($course_code);

        if (empty($course_info)) {
            return false;
        }

        $row = self::entityRowsQueryBuilder(CGroupCategory::class, 'gc')
            ->innerJoin(CGroup::class, 'g', 'WITH', 'gc.iid = IDENTITY(g.category)')
            ->where('g.iid = :groupId')
            ->setParameter('groupId', $group_id)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()[0] ?? null;
        $cat = [];
        if (null !== $row) {
            $cat = self::withNumericKeys(self::toLegacyEntityRow(CGroupCategory::class, $row));
        }

        return $cat;
    }

    /**
     * Delete a group category.
     *
     * @param int    $cat_id      The id of the category to delete
     * @param string $course_code The code in which the category should be
     *                            deleted (default = current course)
     *
     * @return bool
     */
    public static function delete_category($cat_id, $course_code = '')
    {
        $course_info = api_get_course_info($course_code);
        if (empty($course_info)) {
            return false;
        }

        $cat_id = (int) $cat_id;
        // Delete all groups in category is disabled: set the category to NULL to avoid losing groups in sessions.
        Container::getEntityManager()->createQueryBuilder()
            ->update(CGroup::class, 'g')
            ->set('g.category', 'NULL')
            ->where('g.category = :categoryId')
            ->setParameter('categoryId', $cat_id)
            ->getQuery()
            ->execute()
        ;

        $category = Database::getManager()->getRepository(CGroupCategory::class)->find($cat_id);
        if ($category) {
            Database::getManager()->remove($category);
            Database::getManager()->flush();
        }


        return true;
    }

    /**
     * Create group category.
     *
     * @param string $title                     The title of the new category
     * @param string $description               The description of the new category
     * @param bool   $selfRegistrationAllowed   allow users to self register
     * @param bool   $selfUnRegistrationAllowed allow user to self unregister
     * @param int    $documentAccess            document access
     *
     * @return mixed
     */
    public static function create_category(
        $title,
        $description = '',
        $docState = 1,
        $workState = 1,
        $calendarState = 1,
        $anonuncementState = 1,
        $forumState = 1,
        $wikiState = 1,
        $chatState = 1,
        $selfRegistrationAllowed = 0,
        $selfUnRegistrationAllowed = 0,
        $maxStudent = 8,
        $groupsPerUser = 1,
        $documentAccess = 0
    ) {
        if (empty($title)) {
            return false;
        }

        $course = api_get_course_entity(api_get_course_int_id());
        $session = api_get_session_entity(api_get_session_id());

        $category = new CGroupCategory();
        $category
            ->setTitle($title)
            ->setDescription($description)
            ->setMaxStudent($maxStudent)
            ->setDocState($docState)
            ->setCalendarState($calendarState)
            ->setWorkState($workState)
            ->setForumState($forumState)
            ->setWikiState($wikiState)
            ->setAnnouncementsState($anonuncementState)
            ->setChatState($chatState)
            ->setSelfRegAllowed($selfRegistrationAllowed)
            ->setSelfUnregAllowed($selfUnRegistrationAllowed)
            ->setDocumentAccess($documentAccess)
            ->setGroupsPerUser($groupsPerUser)
            ->setParent($course)
            ->addCourseLink($course, $session)
        ;

        $repo = Container::getGroupCategoryRepository();
        $repo->create($category);

        return $category->getIid();
    }

    /**
     * Update group category.
     *
     * @param int    $id
     * @param string $title
     * @param string $description
     * @param $doc_state
     * @param $work_state
     * @param $calendar_state
     * @param $announcements_state
     * @param $forum_state
     * @param $wiki_state
     * @param $chat_state
     * @param $selfRegistrationAllowed
     * @param $selfUnRegistrationAllowed
     * @param $maximum_number_of_students
     * @param $groups_per_user
     * @param $documentAccess
     */
    public static function update_category(
        $id,
        $title,
        $description,
        $doc_state,
        $work_state,
        $calendar_state,
        $announcements_state,
        $forum_state,
        $wiki_state,
        $chat_state,
        $selfRegistrationAllowed,
        $selfUnRegistrationAllowed,
        $maximum_number_of_students,
        $groups_per_user,
        $documentAccess
    ) {
        $id = (int) $id;

        $allowDocumentAccess = ('true' === api_get_setting('document.group_category_document_access'));

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->update(CGroupCategory::class, 'gc')
            ->set('gc.title', ':title')
            ->set('gc.description', ':description')
            ->set('gc.docState', ':docState')
            ->set('gc.workState', ':workState')
            ->set('gc.calendarState', ':calendarState')
            ->set('gc.announcementsState', ':announcementsState')
            ->set('gc.forumState', ':forumState')
            ->set('gc.wikiState', ':wikiState')
            ->set('gc.chatState', ':chatState')
            ->set('gc.groupsPerUser', ':groupsPerUser')
            ->set('gc.selfRegAllowed', ':selfRegAllowed')
            ->set('gc.selfUnregAllowed', ':selfUnregAllowed')
            ->set('gc.maxStudent', ':maxStudent')
            ->where('gc.iid = :id')
            ->setParameter('title', (string) $title)
            ->setParameter('description', (string) $description)
            ->setParameter('docState', (string) $doc_state)
            ->setParameter('workState', (string) $work_state)
            ->setParameter('calendarState', (string) $calendar_state)
            ->setParameter('announcementsState', (string) $announcements_state)
            ->setParameter('forumState', (string) $forum_state)
            ->setParameter('wikiState', (string) $wiki_state)
            ->setParameter('chatState', (string) $chat_state)
            ->setParameter('groupsPerUser', (string) $groups_per_user)
            ->setParameter('selfRegAllowed', (string) $selfRegistrationAllowed)
            ->setParameter('selfUnregAllowed', (string) $selfUnRegistrationAllowed)
            ->setParameter('maxStudent', intval($maximum_number_of_students))
            ->setParameter('id', $id)
        ;
        if ($allowDocumentAccess) {
            $qb->set('gc.documentAccess', ':documentAccess')->setParameter('documentAccess', (int) $documentAccess);
        }
        $qb->getQuery()->execute();

        // Updating all groups inside this category
        $groups = self::get_group_list($id);

        if (!empty($groups)) {
            foreach ($groups as $group) {
                self::set_group_properties(
                    $group['iid'],
                    $group['title'],
                    $group['description'],
                    $maximum_number_of_students,
                    $doc_state,
                    $work_state,
                    $calendar_state,
                    $announcements_state,
                    $forum_state,
                    $wiki_state,
                    $chat_state,
                    $selfRegistrationAllowed,
                    $selfUnRegistrationAllowed,
                    $id,
                    $documentAccess
                );
            }
        }
    }

    /**
     * Returns the number of groups of the user with the greatest number of
     * subscriptions in the given category.
     */
    public static function get_current_max_groups_per_user($category_id = null, $course_code = null)
    {
        $course_info = api_get_course_info($course_code);
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(gu.group) AS current_max')
            ->from(CGroupRelUser::class, 'gu')
            ->innerJoin('gu.group', 'g')
            ->groupBy('gu.user')
            ->orderBy('COUNT(gu.group)', 'DESC')
            ->setMaxResults(1)
        ;
        if (null != $category_id) {
            $qb->andWhere('g.category = :categoryId')->setParameter('categoryId', intval($category_id));
        }

        $rows = $qb->getQuery()->getArrayResult();
        if (!empty($rows)) {
            return (int) $rows[0]['current_max'];
        }

        return 0;
    }

    /**
     * Swaps the display-order of two categories.
     *
     * @param int $id1 The id of the first category
     * @param int $id2 The id of the second category
     */
    public static function swap_category_order($id1, $id2)
    {
        $em = Database::getManager();

        $course = api_get_course_entity();
        $session = api_get_session_entity();

        $groupCategoryRepo = $em->getRepository(CGroupCategory::class);
        $cat1 = $groupCategoryRepo->find($id1);
        $cat2 = $groupCategoryRepo->find($id2);

        if ($cat1 && $cat2) {
            $node1 = $cat1->getResourceNode();
            $node2 = $cat2->getResourceNode();

            if ($node1 && $node2) {
                $link1 = $node1->getResourceLinkByContext($course, $session);
                $link2 = $node2->getResourceLinkByContext($course, $session);

                if ($link1 && $link2) {
                    $order1 = $link1->getDisplayOrder();
                    $order2 = $link2->getDisplayOrder();

                    $link1->setDisplayOrder($order2);
                    $link2->setDisplayOrder($order1);
                }

                $em->flush();
            }
        }
    }

    /**
     * Get all users from a given group.
     *
     * @param int  $group_id        The group
     * @param bool $load_extra_info
     * @param int  $start
     * @param int  $limit
     * @param bool $getCount
     * @param int  $courseId
     * @param $column
     * @param $direction
     *
     * @return array list of user id
     */
    public static function get_users(
        $group_id,
        $load_extra_info = false,
        $start = null,
        $limit = null,
        $getCount = false,
        $courseId = null,
        $column = null,
        $direction = null
    ) {
        $group_id = (int) $group_id;

        if (empty($courseId)) {
            $courseId = api_get_course_int_id();
        } else {
            $courseId = (int) $courseId;
        }

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->from(CGroupRelUser::class, 'gu')
            ->innerJoin('gu.group', 'g')
            ->innerJoin('gu.user', 'u')
            ->where('u.active <> :softDeleted')
            ->andWhere('g.iid = :groupId')
            ->setParameter('softDeleted', USER_SOFT_DELETED)
            ->setParameter('groupId', $group_id)
        ;
        if ($getCount) {
            $qb->select('COUNT(u.id) AS count');
        } else {
            $qb->select('u.id AS id', 'u.firstname AS firstname', 'u.lastname AS lastname');
        }

        if (!empty($column) && !empty($direction)) {
            // Only user columns can be sorted on; anything else is ignored.
            $userMetadata = Container::getEntityManager()->getClassMetadata(User::class);
            foreach ($userMetadata->getFieldNames() as $field) {
                if ($userMetadata->getColumnName($field) === (string) $column) {
                    $qb->orderBy('u.'.$field, 'ASC' === $direction ? 'ASC' : 'DESC');
                    break;
                }
            }
        }

        if (is_numeric($start) && !empty($limit)) {
            $qb->setFirstResult((int) $start)->setMaxResults((int) $limit);
        }
        $users = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            if ($getCount) {
                return $row['count'];
            }
            if ($load_extra_info) {
                $users[] = api_get_user_info($row['id']);
            } else {
                $users[] = $row['id'];
            }
        }

        return $users;
    }

    /**
     * @param int $group_id id
     *
     * @return array
     */
    public static function getStudentsAndTutors($group_id)
    {
        $group_id = (int) $group_id;

        $users = [];
        foreach (self::groupUserIds(CGroupRelUser::class, $group_id) as $userId) {
            $users[] = api_get_user_info($userId);
        }
        foreach (self::groupUserIds(CGroupRelTutor::class, $group_id) as $userId) {
            $users[] = api_get_user_info($userId);
        }

        return $users;
    }

    /**
     * User ids linked to a group by a membership (CGroupRelUser) or tutorship (CGroupRelTutor) entity.
     */
    private static function groupUserIds(string $relationClass, int $groupId): array
    {
        return Container::getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(gu.user) AS user_id')
            ->from($relationClass, 'gu')
            ->innerJoin('gu.group', 'g')
            ->where('g.iid = :groupId')
            ->setParameter('groupId', $groupId)
            ->getQuery()
            ->getSingleColumnResult()
        ;
    }

    /**
     * Get only tutors from a group.
     *
     * @param array $groupInfo
     *
     * @return array
     */
    public static function getTutors($groupInfo)
    {
        $group_id = (int) $groupInfo['iid'];

        $users = [];
        foreach (self::groupUserIds(CGroupRelTutor::class, $group_id) as $userId) {
            $users[] = api_get_user_info($userId);
        }

        return $users;
    }

    /**
     * Get only students from a group (not tutors).
     *
     * @param bool $filterOnlyActive
     *
     * @return array
     */
    public static function getStudents($groupId, $filterOnlyActive = false)
    {
        $groupId = (int) $groupId;
        $activeCondition = $filterOnlyActive ? 'AND u.active = 1' : '';

        $em = Database::getManager();
        $subscriptions = $em
            ->createQuery("
                SELECT u.id FROM Chamilo\CoreBundle\Entity\User u
                INNER JOIN Chamilo\CourseBundle\Entity\CGroupRelUser gu
                ON u.id = gu.user
                INNER JOIN Chamilo\CourseBundle\Entity\CGroup g
                ON gu.group = g.iid
                WHERE g.iid = :group
                    $activeCondition
            ")
            ->setParameters([
                'group' => $groupId,
            ])
            ->getResult();

        $users = [];
        if (!empty($subscriptions)) {
            foreach ($subscriptions as $subscription) {
                $users[] = api_get_user_info($subscription['id']);
            }
        }

        return $users;
    }

    public static function getStudentsCount($groupId, $filterOnlyActive = false)
    {
        $groupId = (int) $groupId;
        $activeCondition = $filterOnlyActive ? 'AND u.active = 1' : '';

        $em = Database::getManager();

        return $em
            ->createQuery("
                SELECT COUNT(u.id) FROM Chamilo\CoreBundle\Entity\User u
                INNER JOIN Chamilo\CourseBundle\Entity\CGroupRelUser gu
                ON u.id = gu.user
                INNER JOIN Chamilo\CourseBundle\Entity\CGroup g
                ON gu.group = g.iid
                WHERE g.iid = :group
                    $activeCondition
            ")
            ->setParameters([
                'group' => $groupId,
            ])
            ->getSingleScalarResult();
    }

    /**
     * Returns users belonging to any of the group.
     *
     * @param array $groups list of group ids
     *
     * @return array list of user ids
     */
    public static function get_groups_users($groups = [])
    {
        $result = [];
        $groups = array_map('intval', $groups);
        if (empty($groups)) {
            return $result;
        }
        $userIds = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT IDENTITY(gu.user) AS user_id')
            ->from(CGroupRelUser::class, 'gu')
            ->where('gu.group IN (:groups)')
            ->setParameter('groups', $groups)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        foreach ($userIds as $userId) {
            $result[] = (int) $userId;
        }

        return $result;
    }

    /**
     * Fill the groups with students.
     * The algorithm takes care to first fill the groups with the least # of users.
     * Analysis
     * There was a problem with the "ALL" setting.
     * When max # of groups is set to all, the value is sometimes NULL and sometimes ALL
     * and in both cased the query does not work as expected.
     * Stupid solution (currently implemented: set ALL to a big number (INFINITE) and things are solved :)
     * Better solution: that's up to you.
     *
     * Note
     * Throughout Dokeos there is some confusion about "course id" and "course code"
     * The code is e.g. TEST101, but sometimes a variable that is called courseID also contains a course code string.
     * However, there is also a integer course_id that uniquely identifies the course.
     * ywarnier:> Now the course_id has been removed (25/1/2005)
     * The databases are als very inconsistent in this.
     *
     * @author Chrisptophe Gesche <christophe.geshe@claroline.net>,
     *         Hugues Peeters     <hugues.peeters@claroline.net> - original version
     * @author Roan Embrechts - virtual course support, code cleaning
     * @author Bart Mollet - code cleaning, use other GroupManager-functions
     *
     * @return bool
     */
    public static function fillGroupWithUsers(CGroup $group)
    {
        $_course = api_get_course_info();
        if (empty($_course) || empty($group)) {
            return false;
        }
        $session_id = api_get_session_id();
        $complete_user_list = CourseManager::get_user_list_from_course_code(
            $_course['code'],
            $session_id
        );
        $groupIid = $group->getIid();
        $category = self::get_category_from_group($groupIid);

        // Getting max numbers of user from group
        $maxNumberStudents = empty($group->getMaxStudent()) ? self::INFINITE : $group->getMaxStudent();
        $groupsPerUser = 1;
        $categoryId = 0;
        if ($category) {
            $groupsPerUser = (int) $category['groups_per_user'];
            if (self::GROUP_PER_MEMBER_NO_LIMIT === $groupsPerUser) {
                $groupsPerUser = self::INFINITE;
            }

            $maxNumberStudentsCategory = empty($category['max_student']) ? self::INFINITE : $category['max_student'];
            $categoryId = (int) $category['iid'];
            if ($maxNumberStudentsCategory < $maxNumberStudents) {
                $maxNumberStudents = $maxNumberStudentsCategory;
            }
        }

        $usersToAdd = [];
        foreach ($complete_user_list as $userInfo) {
            $isSubscribed = self::is_subscribed($userInfo['user_id'], $group);
            if ($isSubscribed) {
                continue;
            }
            $numberOfGroups = self::user_in_number_of_groups(
                $userInfo['user_id'],
                $categoryId
            );
            if ($groupsPerUser > $numberOfGroups) {
                $usersToAdd[] = $userInfo['user_id'];
            }
            if (count($usersToAdd) == $maxNumberStudents) {
                break;
            }
        }

        foreach ($usersToAdd as $userId) {
            self::subscribeUsers($userId, $group);
        }
    }

    /**
     * Get the number of students in a group.
     *
     * @param int $group_id id
     *
     * @return int number of students in the given group
     */
    public static function number_of_students($group_id, $course_id = null)
    {
        $group_id = (int) $group_id;
        $course_id = (int) $course_id;

        if (empty($course_id)) {
            $course_id = api_get_course_int_id();
        }

        return (int) Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(gu.iid)')
            ->from(CGroupRelUser::class, 'gu')
            ->where('gu.cId = :courseId')
            ->andWhere('gu.group = :groupId')
            ->setParameter('courseId', $course_id)
            ->setParameter('groupId', $group_id)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Maximum number of students in a group.
     *
     * @param int $group_id iid
     *
     * @return int maximum number of students in the given group
     */
    public static function maximum_number_of_students($group_id)
    {
        $group_id = (int) $group_id;
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('g.maxStudent AS max_student')
            ->from(CGroup::class, 'g')
            ->where('g.iid = :groupId')
            ->setParameter('groupId', $group_id)
            ->getQuery()
            ->getArrayResult()
        ;
        if (empty($rows)) {
            // Unknown group: no capacity (callers compare "members < maximum", so nobody can join it).
            return 0;
        }
        if (0 == $rows[0]['max_student']) {
            return self::INFINITE;
        }

        return $rows[0]['max_student'];
    }

    /**
     * Number of groups of a user.
     *
     * @param int $user_id
     * @param int $cat_id
     *
     * @return int the number of groups the user is subscribed in
     */
    public static function user_in_number_of_groups($user_id, $cat_id = 0)
    {
        $user_id = (int) $user_id;
        $cat_id = (int) $cat_id;

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(gu.iid)')
            ->from(CGroupRelUser::class, 'gu')
            ->innerJoin('gu.group', 'g')
            ->where('gu.user = :userId')
            ->setParameter('userId', $user_id)
        ;
        if (!empty($cat_id)) {
            $qb->andWhere('g.category = :categoryId')->setParameter('categoryId', $cat_id);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Is sef-registration allowed?
     *
     * @param int $user_id
     *
     * @return bool TRUE if self-registration is allowed in the given group
     */
    public static function is_self_registration_allowed($user_id, CGroup $group)
    {
        if (empty($user_id)) {
            return false;
        }

        if ($group) {
            if (0 == $group->getStatus() || 1 != $group->getSelfRegistrationAllowed()) {
                return false;
            }

            return self::canUserSubscribe($user_id, $group);
        }

        return false;
    }

    /**
     * Is sef-unregistration allowed?
     *
     * @param int $user_id
     *
     * @return bool TRUE if self-unregistration is allowed in the given group
     */
    public static function is_self_unregistration_allowed($user_id, CGroup $group)
    {
        if (empty($user_id) || empty($group)) {
            return false;
        }
        if (0 == $group->getStatus() || 1 != $group->getSelfUnregistrationAllowed()) {
            return false;
        }

        return self::is_subscribed($user_id, $group);
    }

    /**
     * Is user subscribed in group?
     *
     * @param int $user_id
     *
     * @return bool TRUE if given user is subscribed in given group
     */
    public static function is_subscribed($user_id, CGroup $group, ?int $courseId = null)
    {
        $courseId = empty($courseId) ? api_get_course_int_id() : (int) $courseId;
        if (empty($user_id) || empty($group) || empty($courseId)) {
            return false;
        }

        $group_id = (int) $group->getIid();
        $user_id = (int) $user_id;

        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(gu.iid)')
            ->from(CGroupRelUser::class, 'gu')
            ->where('gu.cId = :courseId')
            ->andWhere('gu.group = :groupId')
            ->andWhere('gu.user = :userId')
            ->setParameter('courseId', $courseId)
            ->setParameter('groupId', $group_id)
            ->setParameter('userId', $user_id)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) $count > 0;
    }

    /**
     * Can a user subscribe to a specified group in a course.
     *
     * @param int  $user_id
     * @param bool $checkMaxNumberStudents
     *
     * @return bool true if success
     */
    public static function canUserSubscribe(
        $user_id,
        CGroup $group,
        $checkMaxNumberStudents = true,
        $cId = 0
    ) {
        if ($cId == 0) {
            $cId = api_get_course_int_id();
        }

        $courseInfo = api_get_course_info_by_id($cId);

        $groupIid = $group->getIid();
        if ($checkMaxNumberStudents) {
            $category = self::get_category_from_group($group->getIid(), $courseInfo['code']);
            if ($category) {
                if (self::GROUP_PER_MEMBER_NO_LIMIT == $category['groups_per_user']) {
                    $category['groups_per_user'] = self::INFINITE;
                }
                $result = self::user_in_number_of_groups($user_id, $category['iid']) < $category['groups_per_user'];

                $nb = self::user_in_number_of_groups($user_id, $category['iid']);

                if (false == $result) {
                    return false;
                }
            }

            $result = self::number_of_students($groupIid) < self::maximum_number_of_students($groupIid);

            if (false == $result) {
                return false;
            }
        }

        $result = self::isTutorOfGroup($user_id, $group);

        if ($result) {
            return false;
        }

        $result = self::is_subscribed($user_id, $group, $cId);

        if ($result) {
            return false;
        }

        return true;
    }

    /**
     * Get all subscribed users (members) from a group.
     *
     * @return array An array with information of all users from the given group.
     *               (user_id, firstname, lastname, email)
     */
    public static function get_subscribed_users(CGroup $group)
    {
        //$order = api_sort_by_first_name() ? ' ORDER BY u.firstname, u.lastname' : ' ORDER BY u.lastname, u.firstname';
        $order = ['lastname' => Criteria::DESC, 'firstname' => Criteria::ASC];
        if (api_sort_by_first_name()) {
            $order = ['firstname' => Criteria::ASC, 'lastname' => Criteria::ASC];
        }
        $orderListByOfficialCode = api_get_setting('display.order_user_list_by_official_code');
        if ('true' === $orderListByOfficialCode) {
            //$order = ' ORDER BY u.official_code, u.firstname, u.lastname';
            $order = ['officialCode' => Criteria::ASC, 'firstname' => Criteria::ASC, 'lastname' => Criteria::ASC];
        }

        $users = $group->getMembers();
        $userList = [];
        foreach ($users as $groupRelUser) {
            $userList[] = $groupRelUser->getUser();
        }

        $criteria = Criteria::create();
        $criteria->orderBy($order);
        $users = new ArrayCollection($userList);
        $users = $users->matching($criteria);

        $list = [];
        foreach ($users as $user) {
            $list[$user->getId()] = [
                'user_id' => $user->getId(),
                'firstname' => $user->getFirstname(),
                'lastname' => $user->getLastname(),
                'email' => $user->getEmail(),
                'username' => $user->getUsername(),
            ];
        }

        return $list;
    }

    /**
     * Subscribe user(s) to a specified group in current course (as a student).
     *
     * @param mixed  $userList  Can be an array with user-id's or a single user-id
     * @param CGroup $group
     * @param int    $course_id
     *
     * @return bool
     */
    public static function subscribeUsers($userList, CGroup $group = null, $course_id = null)
    {
        if (empty($group)) {
            return false;
        }

        $userList = is_array($userList) ? $userList : [$userList];
        $userList = array_values(array_unique(array_filter(array_map('intval', $userList))));
        $course_id = empty($course_id) ? api_get_course_int_id() : (int) $course_id;
        if (empty($course_id)) {
            return false;
        }

        $group_id = (int) $group->getIid();

        if (!empty($userList)) {
            foreach ($userList as $user_id) {
                if (self::canUserSubscribe($user_id, $group, true, $course_id)) {
                    self::insertRow(
                        Database::get_course_table(TABLE_GROUP_USER),
                        ['c_id' => $course_id, 'user_id' => $user_id, 'group_id' => $group_id, 'status' => 0, 'role' => '']
                    );
                }
            }
        }

        return true;
    }

    /**
     * Subscribe tutor(s) to a specified group in current course.
     *
     * @param mixed $userList  Can be an array with user-id's or a single user-id
     * @param CGroup $group
     * @param int   $course_id
     *
     * @return bool
     */
    public static function subscribeTutors($userList, CGroup $group = null, $course_id = 0)
    {
        if (empty($group)) {
            return false;
        }
        $userList = is_array($userList) ? $userList : [$userList];
        $course_id = !empty($course_id) ? intval($course_id) : api_get_course_int_id();
        $groupId = (int) $group->getIid();

        foreach ($userList as $user_id) {
            $user_id = intval($user_id);
            if (self::canUserSubscribe($user_id, $group, false)) {
                self::insertRow(
                    Database::get_course_table(TABLE_GROUP_TUTOR),
                    ['c_id' => $course_id, 'user_id' => $user_id, 'group_id' => $groupId]
                );
            }
        }

        return true;
    }

    /**
     * Unsubscribe user(s) from a specified group in current course.
     *
     * @param mixed $userList Can be an array with user-id's or a single user-id
     *
     * @return bool
     */
    public static function unsubscribeUsers($userList, CGroup $group = null, ?int $courseId = null)
    {
        if (empty($group)) {
            return false;
        }

        $userList = is_array($userList) ? $userList : [$userList];
        $userList = array_values(array_unique(array_filter(array_map('intval', $userList))));
        if (empty($userList)) {
            return true;
        }

        $courseId = empty($courseId) ? api_get_course_int_id() : (int) $courseId;
        if (empty($courseId)) {
            return false;
        }

        $group_id = (int) $group->getIid();
        Container::getEntityManager()->createQueryBuilder()
            ->delete(CGroupRelUser::class, 'gu')
            ->where('gu.cId = :courseId')
            ->andWhere('gu.group = :groupId')
            ->andWhere('gu.user IN (:userIds)')
            ->setParameter('courseId', $courseId)
            ->setParameter('groupId', $group_id)
            ->setParameter('userIds', $userList)
            ->getQuery()
            ->execute()
        ;

        return true;
    }

    /**
     * Unsubscribe all users from one or more groups.
     *
     * @param int $groupId
     *
     * @return bool
     */
    public static function unsubscribeAllUsers($groupId)
    {
        $groupId = (int) $groupId;
        if (empty($groupId)) {
            return false;
        }

        Container::getEntityManager()->createQueryBuilder()
            ->delete(CGroupRelUser::class, 'gu')
            ->where('gu.group = :groupId')
            ->setParameter('groupId', $groupId)
            ->getQuery()
            ->execute()
        ;

        // The raw query used to hand back its result object, always truthy.
        return true;
    }

    /**
     * Unsubscribe all tutors from one or more groups.
     *
     * @param int $groupId iid
     *
     * @see unsubscribe_all_users. This function is almost an exact copy of that function.
     *
     * @return bool TRUE if successful
     *
     * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
     */
    public static function unsubscribe_all_tutors($groupId)
    {
        $courseId = api_get_course_int_id();
        $groupId = (int) $groupId;

        if (empty($courseId) || empty($groupId)) {
            return false;
        }

        if (!empty($groupId)) {
            Container::getEntityManager()->createQueryBuilder()
                ->delete(CGroupRelTutor::class, 'gt')
                ->where('gt.group = :groupId')
                ->setParameter('groupId', $groupId)
                ->getQuery()
                ->execute()
            ;
        }

        return true;
    }

    /**
     * Is the user a tutor of this group?
     *
     * @todo replace this function with $group->isUserTutor
     */
    public static function isTutorOfGroup($userId, CGroup $group = null)
    {
        if (empty($group)) {
            return false;
        }

        $userId = (int) $userId;
        $group_id = (int) $group->getIid();

        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(gt.iid)')
            ->from(CGroupRelTutor::class, 'gt')
            ->where('gt.user = :userId')
            ->andWhere('gt.group = :groupId')
            ->setParameter('userId', $userId)
            ->setParameter('groupId', $group_id)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) $count > 0;
    }

    /**
     * Is the user part of this group? This can be a tutor or a normal member
     * you should use this function if the access to a tool or functionality is
     * restricted to the people who are actually in the group
     * before you had to check if the user was
     * 1. a member of the group OR
     * 2. a tutor of the group. This function combines both.
     */
    public static function isUserInGroup($user_id, CGroup $group)
    {
        $member = self::is_subscribed($user_id, $group);
        if ($member) {
            return true;
        }

        $tutor = self::isTutorOfGroup($user_id, $group);
        if ($tutor) {
            return true;
        }

        return false;
    }

    /**
     * Get all group's from a given course in which a given user is unsubscribed.
     *
     * @author  Patrick Cool
     *
     * @param int $course_id retrieve the groups for
     * @param int $user_id   the ID of the user you want to know all its group memberships
     *
     * @return array
     */
    public static function get_group_ids($course_id, $user_id)
    {
        $groups = [];
        $user_id = intval($user_id);
        $course_id = intval($course_id);

        foreach ([CGroupRelUser::class, CGroupRelTutor::class] as $relationClass) {
            $groupIds = Container::getEntityManager()->createQueryBuilder()
                ->select('IDENTITY(gu.group) AS group_id')
                ->from($relationClass, 'gu')
                ->where('gu.user = :userId')
                ->setParameter('userId', $user_id)
                ->getQuery()
                ->getSingleColumnResult()
            ;
            foreach ($groupIds as $groupId) {
                $groups[] = (int) $groupId;
            }
        }
        if (!empty($groups)) {
            array_filter($groups);
        }

        return $groups;
    }

    /**
     * Check if a user has access to a certain group tool.
     *
     * @param int    $user_id The user id
     * @param CGroup $group
     * @param string $tool    The tool to check the access rights. This should be
     *                        one of constants: GROUP_TOOL_DOCUMENTS
     *
     * @return bool true if the given user has access to the given tool in the
     *              given course
     */
    public static function userHasAccess($user_id, CGroup $group = null, $tool)
    {
        if (null === $group) {
            return false;
        }

        // Admin have access everywhere
        if (api_is_platform_admin()) {
            return true;
        }

        // Course admin also have access to everything
        if (api_is_allowed_to_edit(false, true, true)) {
            return true;
        }

        if (0 == $group->getStatus()) {
            return false;
        }

        switch ($tool) {
            case self::GROUP_TOOL_FORUM:
                $toolStatus = $group->getForumState();
                break;
            case self::GROUP_TOOL_DOCUMENTS:
                $toolStatus = $group->getDocState();
                break;
            case self::GROUP_TOOL_CALENDAR:
                $toolStatus = $group->getCalendarState();
                break;
            case self::GROUP_TOOL_ANNOUNCEMENT:
                $toolStatus = $group->getAnnouncementsState();
                break;
            case self::GROUP_TOOL_WORK:
                $toolStatus = $group->getWorkState();
                break;
            case self::GROUP_TOOL_WIKI:
                $toolStatus = $group->getWikiState();
                break;
            case self::GROUP_TOOL_CHAT:
                $toolStatus = $group->getChatState();
                break;
            default:
                return false;
        }

        switch ($toolStatus) {
            case self::TOOL_NOT_AVAILABLE:
                return false;
                break;
            case self::TOOL_PUBLIC:
                return true;
                break;
            case self::TOOL_PRIVATE:
                $userIsInGroup = self::isUserInGroup($user_id, $group);
                if ($userIsInGroup) {
                    return true;
                }
                break;
            case self::TOOL_PRIVATE_BETWEEN_USERS:
                // Only works for announcements for now
                $userIsInGroup = self::isUserInGroup($user_id, $group);
                if ($userIsInGroup && self::GROUP_TOOL_ANNOUNCEMENT == $tool) {
                    return true;
                }
                break;
        }

        return false;
    }

    /**
     * @param int $userId
     * @param int $sessionId
     *
     * @return bool
     */
    public static function userHasAccessToBrowse($userId, CGroup $group = null, $sessionId = 0)
    {
        if (null === $group) {
            return false;
        }

        if (api_is_platform_admin()) {
            return true;
        }

        if (api_is_allowed_to_edit(false, true, true)) {
            return true;
        }

        if (!empty($sessionId)) {
            if (api_is_coach($sessionId, api_get_course_int_id())) {
                return true;
            }

            if (api_is_hrm()) {
                if (SessionManager::isUserSubscribedAsHRM($sessionId, $userId)) {
                    return true;
                }
            }
        }

        if (self::isTutorOfGroup($userId, $group)) {
            return true;
        }

        if (0 == $group->getStatus()) {
            return false;
        }

        if (self::userHasAccess($userId, $group, self::GROUP_TOOL_FORUM) ||
            self::userHasAccess($userId, $group, self::GROUP_TOOL_DOCUMENTS) ||
            self::userHasAccess($userId, $group, self::GROUP_TOOL_CALENDAR) ||
            self::userHasAccess($userId, $group, self::GROUP_TOOL_ANNOUNCEMENT) ||
            self::userHasAccess($userId, $group, self::GROUP_TOOL_WORK) ||
            self::userHasAccess($userId, $group, self::GROUP_TOOL_WIKI) ||
            self::userHasAccess($userId, $group, self::GROUP_TOOL_CHAT)
        ) {
            return true;
        }
        //@todo check group session id
        $groupSessionId = null;

        if (api_is_session_general_coach() && $groupSessionId == $sessionId) {
            return true;
        }

        return false;
    }

    /**
     * Get all groups where a specific user is subscribed.
     *
     * @param int $user_id
     *
     * @return array
     */
    public static function get_user_group_name($user_id)
    {
        $user_id = intval($user_id);
        $titles = Container::getEntityManager()->createQueryBuilder()
            ->select('g.title AS title')
            ->from(CGroup::class, 'g')
            ->innerJoin(CGroupRelUser::class, 'gu', 'WITH', 'gu.group = g')
            ->where('gu.user = :userId')
            ->setParameter('userId', $user_id)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        $groups = [];
        foreach ($titles as $title) {
            $groups[] .= $title;
        }

        return $groups;
    }

    /**
     * Get all groups where a specific user is subscribed.
     *
     * @param int      $user_id
     * @param int      $courseId
     * @param int|null $sessionId
     *
     * @return array
     */
    public static function getAllGroupPerUserSubscription($user_id, $courseId = 0, $sessionId = null)
    {
        $user_id = (int) $user_id;
        $courseId = empty($courseId) ? api_get_course_int_id() : (int) $courseId;

        $rows = self::entityRowsQueryBuilder(CGroup::class, 'g')
            ->leftJoin(CGroupRelUser::class, 'gu', 'WITH', 'gu.group = g')
            ->leftJoin(CGroupRelTutor::class, 'tu', 'WITH', 'tu.group = g')
            ->where('(IDENTITY(gu.user) = :userId OR IDENTITY(tu.user) = :userId)')
            ->setParameter('userId', $user_id)
            ->distinct()
            ->getQuery()
            ->getArrayResult()
        ;
        $groups = [];
        foreach ($rows as $group) {
            $groups[] = self::toLegacyEntityRow(CGroup::class, $group);
        }

        return $groups;
    }

    /**
     * Batch variant of self::getAllGroupPerUserSubscription() for many users at once: runs 2 queries
     * total (one for member subscriptions, one for tutorships) instead of one query per user.
     * Preserves the same matching rules as the single-user method (no course/session scoping).
     *
     * @param int[] $userIds
     *
     * @return array<int, array> Groups keyed by user id
     */
    public static function getAllGroupsPerUsersSubscription(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ([] === $userIds) {
            return [];
        }

        $groupsByUser = [];
        foreach ([CGroupRelUser::class, CGroupRelTutor::class] as $relationClass) {
            $rows = self::entityRowsQueryBuilder(CGroup::class, 'g')
                ->addSelect('IDENTITY(gu.user) AS assoc_user_id')
                ->innerJoin($relationClass, 'gu', 'WITH', 'gu.group = g')
                ->where('gu.user IN (:userIds)')
                ->setParameter('userIds', $userIds)
                ->getQuery()
                ->getArrayResult()
            ;
            foreach ($rows as $row) {
                $userId = (int) $row['assoc_user_id'];
                unset($row['assoc_user_id']);
                $row = self::toLegacyEntityRow(CGroup::class, $row);
                $groupsByUser[$userId][(int) $row['iid']] = $row;
            }
        }

        return array_map('array_values', $groupsByUser);
    }

    /**
     * @param CGroup[] $groupList
     * @param int      $category_id
     *
     * @return string
     */
    public static function processGroups($groupList, $category_id = 0)
    {
        $charset = 'UTF-8';
        $category_id = (int) $category_id;
        $totalRegistered = 0;
        $group_data = [];
        $user_info = api_get_user_info();
        $session_id = api_get_session_id();
        $user_id = $user_info['user_id'];
        $hideGroup = api_get_setting('hide_course_group_if_no_tools_available');
        $extraField = new ExtraField('survey');
        $surveyGroupExists = $extraField->get_handler_field_info_by_field_variable('group_id') ? true : false;
        $url = api_get_path(WEB_CODE_PATH).'group/';

        $confirmMessage = addslashes(
            api_htmlentities(get_lang('Please confirm your choice'), ENT_QUOTES)
        );

        foreach ($groupList as $group) {
            $groupId = $group->getIid();

            // Validation when belongs to a session
            $session_img = '';
            //$session_img = api_get_session_image($group['session_id'], $user_info['status']);

            // All the tutors of this group
            $tutors = $group->getTutors();
            $isMember = self::is_subscribed($user_id, $group);

            // Create a new table-row
            $row = [];
            // Checkbox
            if (api_is_allowed_to_edit(false, true) && count($groupList) > 1) {
                $row[] = $groupId;
            }

            if (self::userHasAccessToBrowse($user_id, $group, $session_id)) {
                // Group name
                $groupNameClass = null;
                if (0 == $group->getStatus()) {
                    $groupNameClass = 'muted';
                }

                $group_name = '<a
                    class="'.$groupNameClass.'"
                    href="group_space.php?'.api_get_cidreq(true, false).'&gid='.$groupId.'">'.
                    Security::remove_XSS($group->getTitle()).'</a> ';

                $group_name2 = '';
                if (api_get_configuration_value('extra')) {
                    $group_name2 = '<a
                        href="group_space_tracking.php?'.api_get_cidreq(true, false).'&gid='.$groupId.'">'.
                        '...'.stripslashes($group->getTitle()).'</a>';
                }

                /*
                if (!empty($user_id) && !empty($this_group['id_tutor']) && $user_id == $this_group['id_tutor']) {
                    $group_name .= Display::label(get_lang('my supervision'), 'success');
                } elseif ($isMember) {
                    $group_name .= Display::label(get_lang('my group'), 'success');
                }*/

                /*if (api_is_allowed_to_edit() && !empty($this_group['session_name'])) {
                    $group_name .= ' ('.$this_group['session_name'].')';
                }
                $group_name .= $session_img;*/

                $row[] = $group_name.$group_name2.'<br />'.stripslashes(trim($group->getDescription()));
            } else {
                if ('true' === $hideGroup) {
                    continue;
                }
                $row[] = $group->getTitle().'<br />'.stripslashes(trim($group->getDescription()));
            }

            // Tutor name
            $tutor_info = '';
            if (count($tutors) > 0) {
                foreach ($tutors as $tutorGroup) {
                    $tutor = $tutorGroup->getUser();
                    $username = api_htmlentities(
                        sprintf(get_lang('Login: %s'), $tutor->getUsername()),
                        ENT_QUOTES
                    );
                    if ('true' === api_get_setting('show_email_addresses')) {
                        $tutor_info .= Display::tag(
                            'span',
                            Display::encrypted_mailto_link(
                                $tutor->getEmail(),
                                UserManager::formatUserFullName($tutor)
                            ),
                            ['title' => $username]
                        ).', ';
                    } else {
                        if (api_is_allowed_to_edit()) {
                            $tutor_info .= Display::tag(
                            'span',
                                Display::encrypted_mailto_link(
                                    $tutor->getEmail(),
                                    UserManager::formatUserFullName($tutor)
                                ),
                                ['title' => $username]
                            ).', ';
                        } else {
                            $tutor_info .= Display::tag(
                                'span',
                                    UserManager::formatUserFullName($tutor),
                                ['title' => $username]
                            ).', ';
                        }
                    }
                }
            }

            $tutor_info = api_substr(
                $tutor_info,
                0,
                api_strlen($tutor_info) - 2
            );
            $row[] = $tutor_info;

            // Max number of members in group
            $max_members = self::MEMBER_PER_GROUP_NO_LIMIT === $group->getMaxStudent() ? ' ' : ' / '.$group->getMaxStudent();
            $registeredUsers = self::getStudentsCount($groupId);
            // Number of members in group
            $row[] = $registeredUsers.$max_members;

            // Self-registration / unregistration
            if (!api_is_allowed_to_edit(false, true)) {
                if (self::is_self_registration_allowed($user_id, $group)) {
                    $row[] = '<a
                        class = "btn btn--plain"
                        href="group.php?'.api_get_cidreq().'&category='.$category_id.'&action=self_reg&group_id='.$groupId.'"
                        onclick="javascript:if(!confirm('."'".$confirmMessage."'".')) return false;">'.get_lang('register').'</a>';
                } elseif (self::is_self_unregistration_allowed($user_id, $group)) {
                    $row[] = '<a
                        class = "btn btn--plain"
                        href="group.php?'.api_get_cidreq().'&category='.$category_id.'&action=self_unreg&group_id='.$groupId.'"
                        onclick="javascript:if(!confirm('."'".$confirmMessage."'".')) return false;">'.get_lang('unregister').'</a>';
                } else {
                    $row[] = '-';
                }
            }

            // Linked class.
            $usergroup = GroupManager::get_usergroup_link($group);
            $row[] = isset($usergroup) ? Security::remove_XSS($usergroup->getTitle()) : '-';

            // @todo fix group session access.
            $groupSessionId = null;

            // Edit-links
            if (api_is_allowed_to_edit(false, true) &&
                !(api_is_session_general_coach() && $groupSessionId != $session_id)
            ) {
                $edit_actions = '<a
                    href="'.$url.'settings.php?'.api_get_cidreq(true, false).'&gid='.$groupId.'"
                    title="'.get_lang('Edit').'">'.
                    Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Edit this group')).
                    '</a>&nbsp;';

                if (1 == $group->getStatus()) {
                    $edit_actions .= '<a
                        href="'.api_get_self().'?'.api_get_cidreq(true, false).'&category='.$category_id.'&action=set_invisible&group_id='.$groupId.'"
                        title="'.get_lang('Hide').'">'.
                        Display::getMdiIcon('eye', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Hide')).'</a>&nbsp;';
                } else {
                    $edit_actions .= '<a
                        href="'.api_get_self().'?'.api_get_cidreq(true, false).'&category='.$category_id.'&action=set_visible&group_id='.$groupId.'"
                        title="'.get_lang('Show').'">'.
                        Display::getMdiIcon('eye-closed', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Show')).'</a>&nbsp;';
                }

                $edit_actions .= '<a
                    href="'.$url.'member_settings.php?'.api_get_cidreq(true, false).'&gid='.$groupId.'"
                    title="'.get_lang('Group members').'">'.
                    Display::getMdiIcon(ToolIcon::MEMBER, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Group members')).'</a>&nbsp;';

                $edit_actions .= '<a
                    href="'.$url.'group_overview.php?action=export&type=xls&'.api_get_cidreq(true, false).'&id='.$groupId.'"
                    title="'.get_lang('Export users list').'">'.
                    Display::getMdiIcon(ActionIcon::EXPORT_SPREADSHEET, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Export')).'</a>&nbsp;';

                if ($surveyGroupExists) {
                    $edit_actions .= Display::url(
                        Display::getMdiIcon(ToolIcon::SURVEY, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Export survey results')),
                        $url.'group_overview.php?action=export_surveys&'.api_get_cidreq(true, false).'&id='.$groupId
                    ).'&nbsp;';
                }
                $edit_actions .= '<a
                    href="'.api_get_self().'?'.api_get_cidreq(true, false).'&category='.$category_id.'&action=fill_one&group_id='.$groupId.'"
                    onclick="javascript: if(!confirm('."'".$confirmMessage."'".')) return false;" title="'.get_lang('Fill the group randomly with course students').'">'.
                    Display::getMdiIcon(ActionIcon::FILL, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Fill the group randomly with course students')).'</a>&nbsp;';

                $edit_actions .= '<a
                    href="'.api_get_self().'?'.api_get_cidreq(true, false).'&category='.$category_id.'&action=delete_one&group_id='.$groupId.'"
                    onclick="javascript: if(!confirm('."'".$confirmMessage."'".')) return false;" title="'.get_lang('Delete').'">'.
                    Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Delete')).'</a>&nbsp;';

                $row[] = $edit_actions;
            }

            /*if (!empty($this_group['nbMember'])) {
                $totalRegistered = $totalRegistered + $this_group['nbMember'];
            }*/
            $group_data[] = $row;
        }

        // If no groups then don't show the table (only for students)
        if (!api_is_allowed_to_edit(true, false)) {
            if (empty($group_data)) {
                return '';
            }
        }

        $table = new SortableTableFromArrayConfig(
            $group_data,
            1,
            20,
            'group_category_'.$category_id
        );
        $table->set_additional_parameters(['category' => $category_id]);
        $column = 0;
        if (api_is_allowed_to_edit(false, true) && count($groupList) > 1) {
            $table->set_header($column++, '', false);
        }
        $table->set_header($column++, get_lang('Groups'));
        $table->set_header($column++, get_lang('Group tutor'));
        $table->set_header($column++, get_lang('Registered'), false);

        $table->set_header($column++, get_lang('Linked class'), false);

        if (!api_is_allowed_to_edit(false, true)) {
            // If self-registration allowed
            $table->set_header($column++, get_lang('Registration'), false);
        }

        if (api_is_allowed_to_edit(false, true)) {
            // Only for course administrator
            $table->set_header($column++, get_lang('Edit'), false);
            $form_actions = [];
            $form_actions['fill_selected'] = get_lang('Fill the group randomly with course students');
            $form_actions['empty_selected'] = get_lang('unsubscribe all users');
            $form_actions['delete_selected'] = get_lang('Delete');
            if (count($groupList) > 1) {
                $table->set_form_actions($form_actions, 'group');
            }
        }

        return $table->return_table();
    }

    /**
     * @param array $groupData
     * @param bool  $deleteNotInArray
     *
     * @return array
     */
    public static function importCategoriesAndGroupsFromArray($groupData, $deleteNotInArray = false)
    {
        $result = [];
        $elementsFound = [
            'categories' => [],
            'groups' => [],
        ];

        $courseCode = api_get_course_id();
        $sessionId = api_get_session_id();
        $groupCategories = self::get_categories();

        if (empty($groupCategories)) {
            $result['error'][] = get_lang('Create a category');

            return $result;
        }

        foreach ($groupData as $data) {
            $isCategory = empty($data['group']) ? true : false;
            if ($isCategory) {
                $categoryInfo = self::getCategoryByTitle($data['category']);
                $categoryId = $categoryInfo['iid'];

                if (!empty($categoryInfo)) {
                    // Update
                    self::update_category(
                        $categoryId,
                        $data['category'],
                        $data['description'],
                        $data['doc_state'],
                        $data['work_state'],
                        $data['calendar_state'],
                        $data['announcements_state'],
                        $data['forum_state'],
                        $data['wiki_state'],
                        $data['chat_state'],
                        $data['self_reg_allowed'],
                        $data['self_unreg_allowed'],
                        $data['max_student'],
                        $data['groups_per_user'],
                        $data['document_access']
                    );
                    $data['category_id'] = $categoryId;
                    $result['updated']['category'][] = $data;
                } else {
                    // Add
                    $categoryId = self::create_category(
                        $data['category'],
                        $data['description'],
                        $data['doc_state'],
                        $data['work_state'],
                        $data['calendar_state'],
                        $data['announcements_state'],
                        $data['forum_state'],
                        $data['wiki_state'],
                        $data['chat_state'],
                        $data['self_reg_allowed'],
                        $data['self_unreg_allowed'],
                        $data['max_student'],
                        $data['groups_per_user']
                    );

                    if ($categoryId) {
                        $data['category_id'] = $categoryId;
                        $result['added']['category'][] = $data;
                    }
                }
                $elementsFound['categories'][] = $categoryId;
            } else {
                $groupInfo = self::getGroupByName($data['group']);
                $categoryInfo = [];
                if (isset($data['category'])) {
                    $categoryInfo = self::getCategoryByTitle($data['category']);
                }
                $categoryId = null;
                if (!empty($categoryInfo)) {
                    $categoryId = $categoryInfo['iid'];
                } else {
                    if (!empty($groupCategories) && isset($groupCategories[0])) {
                        $defaultGroupCategory = $groupCategories[0];
                        $categoryId = $defaultGroupCategory['iid'];
                    }
                }

                if (empty($groupInfo)) {
                    // Add
                    $groupId = self::create_group(
                        $data['group'],
                        $categoryId,
                        null,
                        $data['max_student']
                    );

                    if ($groupId) {
                        self::set_group_properties(
                            $groupId,
                            $data['group'],
                            $data['description'],
                            $data['max_student'],
                            $data['doc_state'],
                            $data['work_state'],
                            $data['calendar_state'],
                            $data['announcements_state'],
                            $data['forum_state'],
                            $data['wiki_state'],
                            $data['chat_state'],
                            $data['self_reg_allowed'],
                            $data['self_unreg_allowed'],
                            $categoryId
                        );
                        $data['group_id'] = $groupId;
                        $result['added']['group'][] = $data;
                    }
                    $groupInfo = self::get_group_properties($groupId, true);
                } else {
                    // Update
                    $groupId = $groupInfo['iid'];
                    self::set_group_properties(
                        $groupId,
                        $data['group'],
                        $data['description'],
                        $data['max_student'],
                        $data['doc_state'],
                        $data['work_state'],
                        $data['calendar_state'],
                        $data['announcements_state'],
                        $data['forum_state'],
                        $data['wiki_state'],
                        $data['chat_state'],
                        $data['self_reg_allowed'],
                        $data['self_unreg_allowed'],
                        $categoryId
                    );

                    $data['group_id'] = $groupId;
                    $result['updated']['group'][] = $data;
                    $groupInfo = self::get_group_properties($groupId);
                }

                $students = isset($data['students']) ? explode(',', $data['students']) : [];
                if (!empty($students)) {
                    $studentUserIdList = [];
                    foreach ($students as $student) {
                        $userInfo = api_get_user_info_from_username($student);

                        if (!$userInfo) {
                            continue;
                        }

                        if (!CourseManager::is_user_subscribed_in_course(
                                $userInfo['user_id'],
                                $courseCode,
                                !empty($sessionId),
                                $sessionId
                            )
                        ) {
                            Display::addFlash(
                                Display::return_message(
                                    sprintf(
                                        get_lang('Student %s is no subscribed to this course'),
                                        $userInfo['complete_name']
                                    ),
                                    'warning'
                                )
                            );
                            continue;
                        }

                        $studentUserIdList[] = $userInfo['user_id'];
                    }
                    self::subscribeUsers($studentUserIdList, api_get_group_entity($groupInfo['iid']));
                }

                $tutors = isset($data['tutors']) ? explode(',', $data['tutors']) : [];
                if (!empty($tutors)) {
                    $tutorIdList = [];
                    foreach ($tutors as $tutor) {
                        $userInfo = api_get_user_info_from_username($tutor);

                        if (!$userInfo) {
                            continue;
                        }

                        if (!CourseManager::is_user_subscribed_in_course(
                                $userInfo['user_id'],
                                $courseCode,
                                !empty($sessionId),
                                $sessionId
                            )
                        ) {
                            Display::addFlash(
                                Display::return_message(
                                    sprintf(get_lang('Tutor %s is no subscribed to this course'), $userInfo['complete_name']),
                                    'warning'
                                )
                            );

                            continue;
                        }

                        $tutorIdList[] = $userInfo['user_id'];
                    }
                    self::subscribeTutors($tutorIdList, api_get_group_entity($groupInfo['iid']));
                }

                $elementsFound['groups'][] = $groupId;
            }
        }

        if ($deleteNotInArray) {
            // Check categories
            $categories = self::get_categories();
            foreach ($categories as $category) {
                if (!in_array($category['iid'], $elementsFound['categories'])) {
                    self::delete_category($category['iid']);
                    $category['category'] = $category['title'];
                    $result['deleted']['category'][] = $category;
                }
            }

            $groups = self::get_groups();
            foreach ($groups as $group) {
                if (!in_array($group->getIid(), $elementsFound['groups'])) {
                    self::deleteGroup($group);
                    $result['deleted']['group'][] = $group;
                }
            }
        }

        return $result;
    }

    /**
     * Export all categories/group from a course to an array.
     * This function works only in a context of a course.
     *
     * @param int  $groupId
     * @param bool $loadUsers
     *
     * @return array
     */
    public static function exportCategoriesAndGroupsToArray($groupId = null, $loadUsers = false)
    {
        $data = [];
        $data[] = [
            'category',
            'group',
            'description',
            'announcements_state',
            'calendar_state',
            'chat_state',
            'doc_state',
            'forum_state',
            'work_state',
            'wiki_state',
            'max_student',
            'self_reg_allowed',
            'self_unreg_allowed',
            'groups_per_user',
        ];

        $count = 1;

        if ($loadUsers) {
            $data[0][] = 'students';
            $data[0][] = 'tutors';
        }

        if (false == $loadUsers) {
            $categories = self::get_categories();

            foreach ($categories as $categoryInfo) {
                $data[$count] = [
                    $categoryInfo['title'],
                    null,
                    $categoryInfo['description'],
                    $categoryInfo['announcements_state'],
                    $categoryInfo['calendar_state'],
                    $categoryInfo['chat_state'],
                    $categoryInfo['doc_state'],
                    $categoryInfo['forum_state'],
                    $categoryInfo['work_state'],
                    $categoryInfo['wiki_state'],
                    $categoryInfo['max_student'],
                    $categoryInfo['self_reg_allowed'],
                    $categoryInfo['self_unreg_allowed'],
                    $categoryInfo['groups_per_user'],
                ];
                $count++;
            }
        }

        $groups = self::get_group_list();
        foreach ($groups as $groupInfo) {
            $groupId = $groupInfo['iid'];
            $categoryTitle = null;
            $categoryInfo = [];
            if (isset($groupInfo['category'])) {
                $categoryInfo = self::get_category($groupInfo['category']);
            }

            $groupSettings = self::get_group_properties($groupId);
            if (!empty($categoryInfo)) {
                $categoryTitle = $categoryInfo['title'];
            }

            $users = self::getStudents($groupId);
            $userList = [];
            foreach ($users as $user) {
                $user = api_get_user_info($user['user_id']);
                $userList[] = $user['username'];
            }

            $tutors = self::getTutors($groupInfo);
            $tutorList = [];
            foreach ($tutors as $user) {
                $user = api_get_user_info($user['user_id']);
                $tutorList[] = $user['username'];
            }

            $userListToString = null;
            if (!empty($userList)) {
                $userListToString = implode(',', $userList);
            }

            $tutorListToString = null;
            if (!empty($tutorList)) {
                $tutorListToString = implode(',', $tutorList);
            }

            $data[$count] = [
                $categoryTitle,
                $groupSettings['name'],
                $groupSettings['description'],
                $groupSettings['announcements_state'],
                $groupSettings['calendar_state'],
                $groupSettings['chat_state'],
                $groupSettings['doc_state'],
                $groupSettings['forum_state'],
                $groupSettings['work_state'],
                $groupSettings['wiki_state'],
                $groupSettings['maximum_number_of_students'],
                $groupSettings['self_registration_allowed'],
                $groupSettings['self_unregistration_allowed'],
                null,
            ];

            if ($loadUsers) {
                $data[$count][] = $userListToString;
                $data[$count][] = $tutorListToString;
            }

            if (!empty($groupId)) {
                if ($groupId == $groupInfo['iid']) {
                    break;
                }
            }
            $count++;
        }

        return $data;
    }

    /**
     * @param string $default
     */
    public static function getSettingBar($default)
    {
        $activeSettings = null;
        $activeTutor = null;
        $activeMember = null;

        switch ($default) {
            case 'settings':
                $activeSettings = 'active';
                break;
            case 'tutor':
                $activeTutor = 'active';
                break;
            case 'member':
                $activeMember = 'active';
                break;
        }

        $url = api_get_path(WEB_CODE_PATH).'group/%s?'.api_get_cidreq();
        $items = [
            '<a class="nav-link '.$activeSettings.'"
                id="group_settings_tab" href="'.sprintf($url, 'settings.php').'">
                '.Display::getMdiIcon(
                    ToolIcon::SETTINGS,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('Settings')
                ).'</a>'.
            '<a class="nav-link '.$activeMember.'"
                id="group_members_tab" href="'.sprintf($url, 'member_settings.php').'">
                '.Display::getMdiIcon(
                ToolIcon::MEMBER,
                'ch-tool-icon',
                null,
                ICON_SIZE_SMALL,
                get_lang('Group members')
            ).'</a>'.
            '<a class="nav-link  '.$activeTutor.'"
                id="group_tutors_tab" href="'.sprintf($url, 'tutor_settings.php').'">
                '.Display::getMdiIcon(
                'human-male-board',
                'ch-tool-icon',
                null,
                ICON_SIZE_SMALL,
                get_lang('Tutors')
            ).'</a>',
        ];

        echo Display::toolbarAction('group', $items);
    }

    public static function groupOverview($group, $url)
    {
        $groupId = $group['iid'];
        $content = '<li>';
        $content .= Display::tag(
            'h3',
            Display::url(
                Security::remove_XSS($group['title']),
                $url.'&gid='.$groupId
            )
        );
        $users = self::getTutors($group);
        if (!empty($users)) {
            $content .= '<ul>';
            $content .= "<li>".Display::tag('h4', get_lang('Tutors'))."</li><ul>";
            foreach ($users as $user) {
                $userInfo = api_get_user_info($user['user_id']);
                $content .= '<li title="'.$userInfo['username'].'">'.
                    $userInfo['complete_name_with_username'].
                    '</li>';
            }
            $content .= '</ul>';
            $content .= '</ul>';
        }

        $users = self::getStudents($group['iid']);
        if (!empty($users)) {
            $content .= '<ul>';
            $content .= "<li>".Display::tag('h4', get_lang('Learners'))."</li><ul>";
            foreach ($users as $user) {
                $userInfo = api_get_user_info($user['user_id']);
                $content .= '<li title="'.$userInfo['username'].'">'.
                    $userInfo['complete_name_with_username'].
                    '</li>';
            }
            $content .= '</ul>';
            $content .= '</ul>';
        }
        $content .= '</li>';

        return $content;
    }

    public static function getOverview(Course $course, string $keyword = ''): string
    {
        $content = '';
        $categories = self::get_categories();
        $url = api_get_path(WEB_CODE_PATH).'group/group_space.php?'.api_get_cidreq(true, false);
        if (!empty($categories)) {
            foreach ($categories as $category) {
                if ('true' === api_get_setting('allow_group_categories')) {
                    $content .= '<h2>'.$category['title'].'</h2>';
                }
                $groups = self::get_group_list($category['iid'], $course, null, 0, false, $keyword);
                $content .= '<ul>';
                if (!empty($groups)) {
                    foreach ($groups as $group) {
                        $content .= self::groupOverview($group, $url);
                    }
                }
                $content .= '</ul>';
            }
        }

        // Check groups with no categories.
        $groups = self::get_group_list(null, $course, null, api_get_session_id(), false, true);
        if (!empty($groups)) {
            $content .= '<h2>'.get_lang('No category selected').'</h2>';
            $content .= '<ul>';
            foreach ($groups as $group) {
                if (!empty($group['category_id'])) {
                    continue;
                }
                $content .= self::groupOverview($group, $url);
            }
            $content .= '</ul>';
        }

        return $content;
    }

    public static function getSearchForm(): string
    {
        $url = api_get_path(WEB_CODE_PATH).'group/group.php?'.api_get_cidreq();
        $keyword = isset($_GET['keyword']) ? Security::remove_XSS($_GET['keyword']) : '';

        return '
        <form method="get" action="'.$url.'" class="m-0 flex items-center gap-3">
            <input
                type="text"
                name="keyword"
                value="'.htmlspecialchars($keyword, ENT_QUOTES, 'UTF-8').'"
                class="h-10 w-56 rounded-md border border-gray-25 bg-white px-3 text-sm text-gray-90 shadow-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"
            />
            <input type="hidden" name="cid" value="'.api_get_course_int_id().'" />
            <input type="hidden" name="sid" value="'.api_get_session_id().'" />
            <input type="hidden" name="gid" value="'.api_get_group_id().'" />
            <button
                type="submit"
                class="inline-flex h-10 items-center justify-center gap-2 rounded-md bg-primary px-4 text-sm font-medium text-white shadow-sm transition hover:opacity-90"
            >
                '.Display::getMdiIcon("magnify", "ch-tool-icon text-white", null, ICON_SIZE_SMALL, get_lang("Search")).'
                <span>'.get_lang('Search').'</span>
            </button>
        </form>
    ';
    }

    public static function setStatus(CGroup $group, $status)
    {
        $group->setStatus($status);
        $em = Database::getManager();
        $em->persist($group);
        $em->flush();
    }

    public static function setVisible(CGroup $group)
    {
        self::setStatus($group, true);
    }

    public static function setInvisible(CGroup $group)
    {
        self::setStatus($group, false);
    }

    /**
     * @param int   $userId
     * @param int   $courseId
     * @param array $documentInfoToBeCheck
     * @param bool  $blockPage
     *
     * @return bool
     */
    public static function allowUploadEditDocument(
        $userId,
        $courseId,
        CGroup $group,
        $documentInfoToBeCheck = null,
        $blockPage = false
    ) {
        // Admin and teachers can make any change no matter what
        if (api_is_platform_admin() || api_is_allowed_to_edit(false, true)) {
            return true;
        }

        if (empty($group)) {
            if ($blockPage) {
                api_not_allowed(true);
            }

            return false;
        }

        // Tutor can also make any change
        $isTutor = self::isTutorOfGroup($userId, $group);

        if ($isTutor) {
            return true;
        }

        // Just in case also check if document in group is available
        if (0 == $group->getDocState()) {
            if ($blockPage) {
                api_not_allowed(true);
            }

            return false;
        }

        // Default behaviour
        $documentAccess = self::DOCUMENT_MODE_SHARE;

        // Check category document access
        /*$allowCategoryGroupDocumentAccess = api_get_configuration_value('group_category_document_access');
        if ($allowCategoryGroupDocumentAccess) {
            $category = GroupManager::get_category_from_group($groupInfo['iid']);
            if (!empty($category) && isset($category['document_access'])) {
                $documentAccess = (int) $category['document_access'];
            }
        }*/

        // Check group document access
        $allow = ('true' === api_get_setting('document.group_document_access'));
        if ($allow) {
            $documentAccess = $group->getDocumentAccess();
        }

        // Check access for students
        $result = false;
        switch ($documentAccess) {
            case self::DOCUMENT_MODE_SHARE:
                // Default chamilo behaviour
                // Student can upload his own content, cannot modify another content.
                $isMember = self::is_subscribed($userId, $group);
                if ($isMember) {
                    // No document to check, allow access to document feature.
                    if (empty($documentInfoToBeCheck)) {
                        $result = true;
                    } else {
                        // Member can only edit his own document
                        $authorId = isset($documentInfoToBeCheck['insert_user_id']) ? $documentInfoToBeCheck['insert_user_id'] : 0;
                        // If "insert_user_id" is not set, check the author id from c_item_property
                        if (empty($authorId) && isset($documentInfoToBeCheck['id'])) {
                            // @todo use resources
                            /*$documentInfo = api_get_item_property_info(
                                $courseId,
                                'document',
                                $documentInfoToBeCheck['id'],
                                0
                            );
                            // Try to find this document in the session
                            if (!empty($sessionId)) {
                                $documentInfo = api_get_item_property_info(
                                    $courseId,
                                    'document',
                                    $documentInfoToBeCheck['id'],
                                    api_get_session_id()
                                );
                            }

                            if (!empty($documentInfo) && isset($documentInfo['insert_user_id'])) {
                                $authorId = $documentInfo['insert_user_id'];
                            }*/
                        }

                        if ($authorId == $userId) {
                            $result = true;
                        }
                    }
                }
                break;
            case self::DOCUMENT_MODE_READ_ONLY:
                // Student cannot upload content, cannot modify another content.
                $result = false;
                break;
            case self::DOCUMENT_MODE_COLLABORATION:
                // Student can upload content, can modify another content.
                $isMember = self::is_subscribed($userId, $group);
                if ($isMember) {
                    $result = true;
                }
                break;
        }

        if ($blockPage && false == $result) {
            api_not_allowed(true);
        }

        return $result;
    }

    /**
     * Render tabs for group pages (space/settings/members/tutors)
     *
     * @param string $active One of: space|settings|member|tutor
     */
    public static function renderGroupTabs(string $active = 'space'): string
    {
        $urlBase = api_get_path(WEB_CODE_PATH).'group/%s?'.api_get_cidreq();

        $groupId = api_get_group_id();
        $userId = api_get_user_id();
        $groupEntity = null;

        if (!empty($groupId)) {
            $groupEntity = api_get_group_entity($groupId);
        }

        // Only teachers/admins or group tutors can manage settings/members/coaches
        $canManageGroup = api_is_allowed_to_edit(false, true);
        if (!$canManageGroup && null !== $groupEntity) {
            $canManageGroup = GroupManager::isTutorOfGroup($userId, $groupEntity);
        }

        $tabs = [
            'space' => [
                'href' => sprintf($urlBase, 'group_space.php'),
                'label' => get_lang('Group area'),
                'icon' => Display::getMdiIcon(
                    'view-dashboard-outline',
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('Group area')
                ),
            ],
        ];

        if ($canManageGroup) {
            $tabs['settings'] = [
                'href' => sprintf($urlBase, 'settings.php'),
                'label' => get_lang('Settings'),
                'icon' => Display::getMdiIcon(
                    ToolIcon::SETTINGS,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('Settings')
                ),
            ];

            $tabs['member'] = [
                'href' => sprintf($urlBase, 'member_settings.php'),
                'label' => get_lang('Group members'),
                'icon' => Display::getMdiIcon(
                    ToolIcon::MEMBER,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('Group members')
                ),
            ];

            $tabs['tutor'] = [
                'href' => sprintf($urlBase, 'tutor_settings.php'),
                'label' => get_lang('Tutors'),
                'icon' => Display::getMdiIcon(
                    'human-male-board',
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('Tutors')
                ),
            ];
        } else {
            // If a non-manager somehow lands on a restricted page, keep UI consistent
            if (!isset($tabs[$active])) {
                $active = 'space';
            }
        }

        $html = '<div class="mb-6 border-b border-gray-50">';
        $html .= '<nav class="-mb-px flex flex-wrap gap-6" aria-label="Tabs">';

        foreach ($tabs as $key => $tab) {
            $isActive = ($key === $active);

            $class = 'inline-flex items-center gap-2 border-b-2 px-1 py-3 text-sm font-medium ';
            if ($isActive) {
                $class .= 'border-blue-600 text-blue-700';
            } else {
                $class .= 'border-transparent text-gray-600 hover:border-gray-10 hover:text-gray-800';
            }

            $html .= '<a href="'.Security::remove_XSS($tab['href']).'" class="'.$class.'">';
            $html .= $tab['icon'].'<span>'.$tab['label'].'</span>';
            $html .= '</a>';
        }

        $html .= '</nav>';
        $html .= '</div>';

        return $html;
    }

    public static function is_user_in_group($user_id, $groupInfo)
    {
        if (empty($groupInfo)) {
            return false;
        }
        $group = api_get_group_entity($groupInfo['id']);
        $member = self::is_subscribed($user_id, $group);
        if ($member) {
            return true;
        }

        $tutor = self::is_tutor_of_group($user_id, $groupInfo);
        if ($tutor) {
            return true;
        }

        return false;
    }

    public static function is_tutor_of_group($user_id, $groupInfo, $courseId = 0)
    {
        if (empty($groupInfo)) {
            return false;
        }

        $courseId = empty($courseId) ? api_get_course_int_id() : (int) $courseId;
        if (empty($courseId)) {
            return false;
        }

        $user_id = (int) $user_id;
        $group_id = (int) $groupInfo['id'];

        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(gt.iid)')
            ->from(CGroupRelTutor::class, 'gt')
            ->where('gt.cId = :courseId')
            ->andWhere('gt.user = :userId')
            ->andWhere('gt.group = :groupId')
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $user_id)
            ->setParameter('groupId', $group_id)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) $count > 0;
    }

    /**
     * Count the users subscribed to a group in a course (rows of c_group_rel_user).
     */
    public static function countGroupUsers(int $courseId, int $groupId): int
    {
        $table = Database::get_course_table(TABLE_GROUP_USER);
        $sql = "SELECT count(iid) AS number_of_users
                FROM $table
                WHERE
                    c_id = $courseId AND
                    group_id = '".$groupId."'";
        $return = Database::fetch_assoc(Database::query($sql));

        return (int) ($return['number_of_users'] ?? 0);
    }

    /**
     * Rows (numeric arrays) of the users of a group for the group space table: id, the two name columns,
     * the e-mail (unless a student cannot see it) and the active flag.
     */
    public static function getGroupUserRows(
        int $courseId,
        int $groupId,
        int $from,
        int $numberOfItems,
        int $column,
        string $direction,
        bool $showEmailSetting,
        bool $isAllowedToEdit,
        bool $westernNameOrder
    ): array {
        $table_group_user = Database::get_course_table(TABLE_GROUP_USER);
        $table_user = Database::get_main_table(TABLE_MAIN_USER);
        $tableGroup = Database::get_course_table(TABLE_GROUP);

        if ($showEmailSetting) {
            $sql = 'SELECT user.id AS col0,
                '.($westernNameOrder
                ? 'user.firstname AS col1, user.lastname AS col2,'
                : 'user.lastname AS col1, user.firstname AS col2,')."
                user.email AS col3,
                user.active AS col4
                FROM $table_user user
                INNER JOIN $table_group_user group_rel_user
                    ON (group_rel_user.user_id = user.id)
                INNER JOIN $tableGroup g
                    ON (group_rel_user.group_id = g.iid)
                WHERE
                    group_rel_user.c_id = $courseId AND
                    g.iid = '".$groupId."'
                ORDER BY col$column $direction";
        } elseif ($isAllowedToEdit) {
            $sql = 'SELECT DISTINCT
                    u.id AS col0,
                    '.($westernNameOrder
                    ? 'u.firstname AS col1, u.lastname AS col2,'
                    : 'u.lastname AS col1, u.firstname AS col2,')."
                    u.email AS col3,
                    u.active AS col4
                    FROM $table_user u
                    INNER JOIN $table_group_user gu
                        ON (gu.user_id = u.id)
                    INNER JOIN $tableGroup g
                        ON (gu.group_id = g.iid)
                    WHERE
                        g.iid = '".$groupId."' AND
                        gu.c_id = $courseId
                    ORDER BY col$column $direction";
        } else {
            $sql = 'SELECT DISTINCT
                    user.id AS col0,
                    '.($westernNameOrder
                    ? 'user.firstname AS col1, user.lastname AS col2 '
                    : 'user.lastname AS col1, user.firstname AS col2 ')."
                    , user.active AS col3
                    FROM $table_user user
                    INNER JOIN $table_group_user group_rel_user
                        ON (group_rel_user.user_id = user.id)
                    INNER JOIN $tableGroup g
                        ON (group_rel_user.group_id = g.iid)
                    WHERE
                        g.iid = '".$groupId."' AND
                        group_rel_user.c_id = $courseId
                    ORDER BY col$column $direction";
        }

        $sql = Database::addLimit($sql, $numberOfItems, $from);
        $rows = [];
        $result = Database::query($sql);
        while ($row = Database::fetch_row($result)) {
            $rows[] = $row;
        }

        return $rows;
    }
}
